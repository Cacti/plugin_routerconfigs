<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the 3.0 hardening: request-method and pagination
 * helpers, the atomic backup run lock, tab fallback, prompt patterns,
 * uptime parsing, fail-closed SSH connects, and the backup viewer.
 */

require_once __DIR__ . '/../../includes/functions.php';

beforeEach(function () {
	$GLOBALS['__stub_overrides'] = [];
	$GLOBALS['__test_db_calls']  = [];
});

if (!function_exists('top_header')) {
	function top_header() {
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer() {
	}
}

if (!function_exists('form_alternate_row')) {
	function form_alternate_row($row_id = '', $light = false, $disabled = false) {
	}
}

if (!function_exists('html_end_box')) {
	function html_end_box($trailing_br = true, $div = false) {
	}
}

if (!function_exists('html_start_box')) {
	function html_start_box($title, $width, $div, $cell_padding, $align, $add_text, $add_label = false) {
	}
}

/**
 * An SSH connection with a scripted transport, built without resolving a
 * host name.
 */
class RouterconfigsTestHardenedSsh extends PHPSsh {
	public $test_shell = true;

	public $test_connects = true;

	public $test_authenticates = true;

	public $test_log = [];

	function __construct(array $deviceType, string $ip) {
		$this->deviceType = $deviceType;
		$this->device     = ['id' => 1, 'hostname' => 'router', 'lastchange' => null];
		$this->ip         = $ip;
		$this->server     = $ip;
	}

	protected function sshAvailable() {
		return true;
	}

	protected function sshConnect() {
		return $this->test_connects ? (object) ['connected' => true] : false;
	}

	protected function sshAuthPassword() {
		return $this->test_authenticates;
	}

	protected function sshHostKey() {
		return ['type' => 'ssh-ed25519', 'fingerprint' => 'AA:BB:CC'];
	}

	protected function sshShell() {
		return $this->test_shell ? fopen('php://memory', 'r+') : false;
	}

	function Sleep() {
	}

	function Log($message) {
		$this->test_log[] = $message;
	}

	function setStream($stream) {
		$this->stream = $stream;
	}
}

it('recognises a POST request', function () {
	$saved = $_SERVER['REQUEST_METHOD'] ?? null;

	$_SERVER['REQUEST_METHOD'] = 'POST';
	expect(plugin_routerconfigs_is_post())->toBeTrue();

	$_SERVER['REQUEST_METHOD'] = 'GET';
	expect(plugin_routerconfigs_is_post())->toBeFalse();

	unset($_SERVER['REQUEST_METHOD']);
	expect(plugin_routerconfigs_is_post())->toBeFalse();

	if ($saved !== null) {
		$_SERVER['REQUEST_METHOD'] = $saved;
	}
});

it('keeps list pagination within a positive page size and page', function () {
	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'num_rows_table' ? '50' : '';

	expect(plugin_routerconfigs_page_rows('25'))->toBe(25);
	expect(plugin_routerconfigs_page_rows('-1'))->toBe(50);
	expect(plugin_routerconfigs_page_rows('0'))->toBe(50);

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => '';
	expect(plugin_routerconfigs_page_rows(''))->toBe(30);

	expect(plugin_routerconfigs_page_number('3'))->toBe(3);
	expect(plugin_routerconfigs_page_number('0'))->toBe(1);
	expect(plugin_routerconfigs_page_number('-4'))->toBe(1);
});

it('claims the backup run lock with one conditional update', function () {
	$GLOBALS['__stub_overrides']['db_affected_rows'] = fn () => 1;

	expect(plugin_routerconfigs_acquire_lock(false, 100000))->toBeTrue();

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect($sql[0])->toContain('INSERT IGNORE INTO settings');
	expect($sql[2])->toContain('CAST(value AS UNSIGNED) < ?');
	expect($GLOBALS['__test_db_calls'][2]['params'])->toBe([100000, 'plugin_routerconfigs_running', 100000 - 7200]);

	// Nothing updated: another run holds the lock.
	$GLOBALS['__stub_overrides']['db_affected_rows'] = fn () => 0;
	expect(plugin_routerconfigs_acquire_lock(false, 100000))->toBeFalse();
});

it('takes the backup run lock unconditionally for a forced run', function () {
	$GLOBALS['__stub_overrides']['db_affected_rows'] = fn () => 0;

	plugin_routerconfigs_start(true);

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'UPDATE settings')));

	expect($updates)->toHaveCount(1);
	expect($updates[0]['sql'])->not->toContain('WHERE name = ?
			AND');
});

it('falls back to the Devices tab for an unknown tab name', function () {
	$GLOBALS['__stub_overrides']['get_nfilter_request_var'] = fn ($name) => 'bogus';

	ob_start();
	display_tabs();
	$html = (string) ob_get_clean();

	expect($html)->toContain("class='tab selected'")
		->and($html)->toMatch("~selected'\s+href='[^']*router-devices\.php~");
});

it('matches device prompts containing a slash and ignores invalid ones', function () {
	$ssh    = new RouterconfigsTestHardenedSsh(['promptconfirm' => 'copy to tftp/confirm', 'anykey' => '(', 'promptuser' => ''], '192.0.2.1');
	$method = new ReflectionMethod(PHPConnection::class, 'promptMatches');

	expect($method->invoke($ssh, 'promptconfirm', 'Proceed with copy to tftp/confirm?'))->toBeTrue();
	expect($method->invoke($ssh, 'promptconfirm', 'Proceed?'))->toBeFalse();
	expect($method->invoke($ssh, 'anykey', 'Press ( to continue'))->toBeFalse();
	expect($method->invoke($ssh, 'promptuser', 'Username:'))->toBeFalse();
	expect($method->invoke($ssh, 'promptpass', 'Password:'))->toBeFalse();
});

it('converts show version uptime text to seconds and skips malformed parts', function () {
	$ssh    = new RouterconfigsTestHardenedSsh([], '192.0.2.1');
	$method = new ReflectionMethod(PHPShellConnection::class, 'uptimeSeconds');

	expect($method->invoke($ssh, '1 year, 2 weeks, 1 day, 3 hours, 4 minutes, 5 seconds'))
		->toBe(31449600 + 2 * 604800 + 86400 + 3 * 3600 + 4 * 60 + 5);
	expect($method->invoke($ssh, '2 months'))->toBe(2 * 2419200);
	expect($method->invoke($ssh, 'forever, 5, x seconds, 3 fortnights'))->toBe(0);
});

it('fails an SSH connect when the host name did not resolve', function () {
	$ssh = new RouterconfigsTestHardenedSsh([], '');

	expect($ssh->Connect())->toBe(2);
});

it('returns each SCP connect failure instead of success', function (string $ip, bool $connects, bool $authenticates, string $verify, int $expected) {
	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_verify_hostkey' ? $verify : '';
	$GLOBALS['__stub_overrides']['db_column_exists']   = fn ($table, $column) => false;

	$scp = new class ($ip, $connects, $authenticates) extends PHPScp {
		function __construct(string $ip, private bool $connects, private bool $authenticates) {
			$this->device = ['id' => 1];
			$this->ip     = $ip;
			$this->server = $ip;
		}

		protected function sshAvailable() {
			return true;
		}

		protected function sshConnect() {
			return $this->connects ? (object) [] : false;
		}

		protected function sshAuthPassword() {
			return $this->authenticates;
		}

		protected function sshHostKey() {
			return ['type' => 'ssh-ed25519', 'fingerprint' => 'AA:BB:CC'];
		}

		function Log($message) {
		}
	};

	expect($scp->Connect())->toBe($expected);
})->with([
	'unresolved host'   => ['', true, true, '', 2],
	'no connection'     => ['192.0.2.1', false, true, '', 1],
	'unverified key'    => ['192.0.2.1', true, true, 'on', RCONFIG_CONNECT_HOSTKEY_FAILED],
	'login refused'     => ['192.0.2.1', true, false, '', 3],
	'logged in'         => ['192.0.2.1', true, true, '', 0],
]);

it('fails an SSH connect when the interactive shell cannot be opened', function () {
	$ssh             = new RouterconfigsTestHardenedSsh([], '192.0.2.1');
	$ssh->test_shell = false;

	expect($ssh->Connect())->toBe(1);
	expect($ssh->test_log)->toContain('ERROR: Unable to open an interactive SSH shell');

	$ssh->test_shell = true;
	expect($ssh->Connect())->toBe(0);

	$ssh->test_authenticates = false;
	expect($ssh->Connect())->toBe(3);

	$ssh->test_connects = false;
	expect($ssh->Connect())->toBe(1);
});

it('answers a plain question with the confirm response when no Confirm Prompt is set', function () {
	[$local, $device] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	fwrite($device, "Continue []? \nrouter#\n");

	$ssh = new RouterconfigsTestHardenedSsh([
		'copytftp'      => null,
		'promptconfirm' => null,
		'confirm'       => 'y',
		'version'       => '',
	], '192.0.2.1');

	$ssh->isAlwaysEnabled = true;
	$ssh->setStream($local);

	expect($ssh->Download('router.cfg', '/tmp/'))->toBeTrue();
	expect($ssh->test_log)->toContain('DEBUG: Sending confirmation: y');

	fclose($device);
});

it('copies to TFTP through question and confirm prompts and reads the uptime', function () {
	[$local, $device] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	fwrite($device, implode("\n", [
		'Address or name of remote host []? ',
		'Destination filename []? ',
		'Proceed [confirm]',
		'1234 bytes copied in 0.1 secs',
		'router#',
		'router#',
		'router#',
		'show version',
		'Cisco IOS',
		'router uptime is 1 week, 2 days',
		'router#',
	]) . "\n");

	// A device type row read from the database may hold NULL columns.
	$ssh = new RouterconfigsTestHardenedSsh([
		'copytftp'      => 'copy running-config tftp',
		'promptconfirm' => 'confirm',
		'confirm'       => null,
		'forceconfirm'  => null,
		'version'       => 'show version',
	], '192.0.2.1');

	$ssh->isAlwaysEnabled = true;
	$ssh->setStream($local);

	expect($ssh->Download('router.cfg', '/tmp/'))->toBeTrue();
	expect($ssh->lastuser)->toBe('-- Reboot --');
	expect($ssh->test_log)->toContain('DEBUG: Confirmation prompt found');

	fclose($device);
});

it('views a backup inside the archive and refuses one outside it', function () {
	$archive = sys_get_temp_dir() . '/rc-view-' . uniqid();
	mkdir($archive);
	file_put_contents($archive . '/router-1', "hostname <router>\n");

	$GLOBALS['__stub_overrides']['read_config_option']    = fn ($name, $force = false) => $name === 'routerconfigs_archive_path' ? $archive : '';
	$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = function ($sql, $params) use ($archive) {
		$GLOBALS['__rc_view_params'] = $params;

		return [
			'id'        => 5,
			'directory' => $params[0] === 5 ? $archive : '/etc',
			'filename'  => $params[0] === 5 ? 'router-1' : 'passwd',
			'hostname'  => 'router',
			'ipaddress' => '192.0.2.1',
			'btime'     => 0,
		];
	};

	$memory = ini_get('memory_limit');

	ob_start();
	plugin_routerconfigs_view_device_config(5, 0);
	$html = (string) ob_get_clean();

	expect($GLOBALS['__rc_view_params'])->toBe([5]);
	expect($html)->toContain('hostname &lt;router&gt;');

	ob_start();
	plugin_routerconfigs_view_device_config(0, 7);
	$html = (string) ob_get_clean();

	expect($GLOBALS['__rc_view_params'])->toBe([7]);
	expect($html)->toContain('File path validation failed');

	unlink($archive . '/router-1');
	rmdir($archive);
	ini_set('memory_limit', $memory);
});
