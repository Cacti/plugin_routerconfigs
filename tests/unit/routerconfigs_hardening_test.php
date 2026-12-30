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

it('retries a device that was never backed up, and renews the run lock for each device', function () {
	$now = time();
	$db  = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE plugin_routerconfigs_devices (id INT, enabled TEXT, hostname TEXT, ipaddress TEXT, sched_type INT, lastbackup INT, nextattempt INT)');

	// 1 is due and was never backed up, 2 is due, 3 is not due yet, 4 was backed up since.
	$insert = $db->prepare("INSERT INTO plugin_routerconfigs_devices VALUES (?, 'on', ?, '', 2, ?, ?)");

	foreach ([
		[1, 'a', null, $now - 60],
		[2, 'b', 5, $now - 60],
		[3, 'c', null, $now + 60],
		[4, 'd', $now - 30, $now - 60],
		[5, 'e', null, null],
	] as $device) {
		$insert->execute($device);
	}

	$GLOBALS['__stub_overrides'] = [
		'read_config_option'      => fn ($name, $force = false) => match ($name) {
			'routerconfigs_backup_path' => sys_get_temp_dir(),
			'routerconfigs_retry'       => '1',
			default                     => '',
		},
		'db_affected_rows'        => fn () => 1,
		'db_fetch_assoc_prepared' => function ($sql, $params) use ($db) {
			$query = $db->prepare($sql);
			$query->execute($params);

			return $query->fetchAll(PDO::FETCH_ASSOC);
		},
		// The run ends with exit, so leave it after the last device.
		'db_fetch_cell_prepared'  => fn ($sql, $params = []) => str_contains($sql, 'COUNT(*)') ? throw new RuntimeException('after the devices') : '',
	];

	expect(fn () => plugin_routerconfigs_download(true))->toThrow(RuntimeException::class, 'after the devices');

	$calls = array_map(fn ($call) => match (true) {
		str_starts_with($call['sql'], 'UPDATE settings') => 'lock',
		str_contains($call['sql'], 'SET lastattempt') => $call['params'][2],
		default                                       => null,
	}, array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared'));

	// The first two take the lock.
	expect(array_values(array_filter($calls)))->toBe(['lock', 'lock', 'lock', 1, 'lock', 2]);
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

it('refuses backup and archive directories inside the Cacti directory', function () {
	$inside  = $GLOBALS['config']['base_path'];
	$outside = sys_get_temp_dir();

	expect(plugin_routerconfigs_in_webroot($inside))->toBeTrue();
	expect(plugin_routerconfigs_in_webroot($inside . '/plugins'))->toBeTrue();
	expect(plugin_routerconfigs_in_webroot($outside))->toBeFalse();
	expect(plugin_routerconfigs_in_webroot('/nonexistent-routerconfigs'))->toBeFalse();

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_archive_path' ? $inside . '/plugins' : '';
	expect(plugin_routerconfigs_archive_root())->toBeFalse();
});

it('accepts only host names and IP addresses as device and TFTP addresses', function () {
	foreach (['192.0.2.1', 'router-1.example.net', 'fe80::1', 'core_sw', '::1', '::ffff:192.0.2.9'] as $good) {
		expect(plugin_routerconfigs_valid_address($good))->toBeTrue();
	}

	foreach (['', ' 192.0.2.1', "192.0.2.1\nreload", '192.0.2.1;id', '-oProxy', str_repeat('a', 129), null] as $bad) {
		expect(plugin_routerconfigs_valid_address($bad))->toBeFalse();
	}
});

it('does not connect a device with a blank address to this host', function () {
	$blank = new PHPSsh([], ['id' => 1, 'ipaddress' => ''], 'user', 'pass', '');
	$ip    = new PHPSsh([], ['id' => 1, 'ipaddress' => '192.0.2.5'], 'user', 'pass', '');

	expect($blank->ip())->toBe('');
	expect($ip->ip())->toBe('192.0.2.5');

	// A name resolves to its address; one that does not resolve stays blank.
	expect((new PHPSsh([], ['id' => 1, 'ipaddress' => 'localhost'], 'user', 'pass', ''))->ip())->toMatch('/^127\./');
	expect((new PHPSsh([], ['id' => 1, 'ipaddress' => 'routerconfigs-test.invalid'], 'user', 'pass', ''))->ip())->toBe('');
});

it('refuses to type a TFTP server holding a newline into the device', function () {
	$ssh                  = new RouterconfigsTestHardenedSsh(['copytftp' => 'copy run tftp://%SERVER%/%FILE%'], '192.0.2.1');
	$ssh->device          = ['id' => 1, 'tftpserver' => "192.0.2.9\nreload"];
	$ssh->isAlwaysEnabled = true;

	expect($ssh->Download('router.cfg', '/tmp/'))->toBeFalse();
	expect($ssh->error())->toBe(5);
});

it('receives an internal SCP download through a private staging directory', function () {
	$dir = sys_get_temp_dir() . '/rc-scp-' . uniqid();
	mkdir($dir);
	symlink('/etc/hostname', $dir . '/router.cfg');

	$scp = new class (['configfile' => 'startup-config'], ['id' => 1, 'ipaddress' => '192.0.2.1'], 'user', 'pass', '') extends PHPScp {
		public $test_ok = true;

		protected function sshScpRecv($source, $destination) {
			return $this->test_ok && file_put_contents($destination, "hostname r1\n") !== false;
		}

		function Log($message) {
		}
	};

	// A link planted at the destination is replaced, not written through.
	expect($scp->Download('router.cfg', $dir . '/'))->toBeTrue();
	expect(is_link($dir . '/router.cfg'))->toBeFalse();
	expect(file_get_contents($dir . '/router.cfg'))->toBe("hostname r1\n");

	// Only the poller can read the published configuration.
	expect(fileperms($dir . '/router.cfg') & 0777)->toBe(0600);
	expect(plugin_routerconfigs_staging_publish($dir . '/not-there', $dir . '/target'))->toBeFalse();

	$scp->test_ok = false;
	expect($scp->Download('other.cfg', $dir . '/'))->toBeFalse();
	expect(glob($dir . '/.rc-stage-*'))->toBe([]);

	// No writable destination directory.
	expect($scp->Download('router.cfg', $dir . '/missing/'))->toBeFalse();

	unlink($dir . '/router.cfg');
	rmdir($dir);
});

it('encrypts stored credentials once a key is configured and still reads legacy values', function () {
	$legacy = plugin_routerconfigs_encode('s3cret');

	expect(plugin_routerconfigs_decode($legacy))->toBe('s3cret');

	$GLOBALS['routerconfigs_secret_key'] = 'an administrator chosen secret';

	try {
		$stored = plugin_routerconfigs_encode('s3cret');

		expect($stored)->toStartWith(RCONFIG_SECRET_PREFIX);
		expect($stored)->not->toContain(base64_encode('s3cret'));
		expect(plugin_routerconfigs_decode($stored))->toBe('s3cret');
		expect(plugin_routerconfigs_decode($legacy))->toBe('s3cret');

		// Tampered, truncated, or keyed with another secret: nothing is returned.
		expect(plugin_routerconfigs_decode(RCONFIG_SECRET_PREFIX . 'AAAA'))->toBe('');
		expect(plugin_routerconfigs_decode(substr($stored, 0, -4) . 'AAAA'))->toBe('');

		$GLOBALS['routerconfigs_secret_key'] = 'a different administrator secret';
		expect(plugin_routerconfigs_decode($stored))->toBe('');
	} finally {
		unset($GLOBALS['routerconfigs_secret_key']);
	}

})->skip(!function_exists('sodium_crypto_secretbox'), 'needs the sodium extension');

it('re-stores legacy account credentials encrypted when they are next used', function () {
	$legacy = plugin_routerconfigs_encode('pw');

	$GLOBALS['routerconfigs_secret_key'] = 'an administrator chosen secret';

	try {
		$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = fn ($sql, $params) => [
			'id' => 4, 'username' => 'admin', 'password' => $legacy, 'enablepw' => '',
		];

		$info = plugin_routerconfigs_retrieve_account(9);

		expect($info['password'])->toBe('pw');
		expect($info['enablepw'])->toBe('');

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared'));

		expect($updates)->toHaveCount(1);
		expect($updates[0]['sql'])->toContain('SET password = ? WHERE id = ? AND password = ?');
		expect($updates[0]['params'][0])->toStartWith(RCONFIG_SECRET_PREFIX);
		expect($updates[0]['params'][1])->toBe(4);

		// Only the value that was read is replaced, so a concurrent edit wins.
		expect($updates[0]['params'][2])->toBe($legacy);
	} finally {
		unset($GLOBALS['routerconfigs_secret_key']);
	}
})->skip(!function_exists('sodium_crypto_secretbox'), 'needs the sodium extension');

it('finds a prompt that contains the password and keeps it out of the transcript', function () {
	[$local, $device] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	fwrite($device, "lab-router#\n");

	$ssh = new RouterconfigsTestHardenedSsh([], '192.0.2.1');
	$ssh->setStream($local);

	$response = '';

	expect($ssh->GetResponse($response, 'router#'))->toBe(0);
	expect($ssh->prompt())->toBe(LinePrompt::Enabled);
	expect($ssh->getDebug())->toBe("lab-__password__\n");
	// The caller gets the raw reply, for example to match a post-login prompt.
	expect($response)->toBe("lab-router#\n");

	fclose($device);
});

it('refuses to store a credential when a configured key cannot be used', function () {
	expect(plugin_routerconfigs_secret_key())->toBeFalse();

	// Too short to be a key: report it as unusable, never fall back.
	$GLOBALS['routerconfigs_secret_key'] = 'short';

	try {
		expect(plugin_routerconfigs_secret_key())->toBeNull();
		expect(plugin_routerconfigs_encode('pw'))->toBeFalse();
		expect(plugin_routerconfigs_decode(RCONFIG_SECRET_PREFIX . 'AAAA'))->toBe('');
	} finally {
		unset($GLOBALS['routerconfigs_secret_key']);
	}
});

it('reads a backup through its canonical path and removes a link itself', function () {
	$archive = sys_get_temp_dir() . '/rc-canon-' . uniqid();
	mkdir($archive);
	file_put_contents($archive . '/router-1', "hostname r1\n");
	symlink($archive . '/router-1', $archive . '/router-link');

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_archive_path' ? $archive : '';

	$row  = ['directory' => $archive, 'filename' => 'router-link'];
	$root = realpath($archive);

	expect(plugin_routerconfigs_backup_path($row))->toBe($root . '/router-1');
	expect(plugin_routerconfigs_backup_path($row, false))->toBe($root . '/router-link');

	// A missing file cannot be read but can still be removed by retention.
	$gone = ['directory' => $archive, 'filename' => 'router-gone'];
	expect(plugin_routerconfigs_backup_path($gone))->toBeFalse();
	expect(plugin_routerconfigs_backup_path($gone, false))->toBe($root . '/router-gone');

	unlink($archive . '/router-link');
	unlink($archive . '/router-1');
	rmdir($archive);
});

it('connects to an IP literal without resolving it, bracketing IPv6 for sockets', function () {
	$ssh    = new PHPSsh([], ['id' => 1, 'ipaddress' => '::1'], 'user', 'pass', '');
	$method = new ReflectionMethod(PHPConnection::class, 'socketHost');

	expect($ssh->ip())->toBe('::1');
	expect($method->invoke($ssh, '::1'))->toBe('[::1]');
	expect($method->invoke($ssh, '192.0.2.1'))->toBe('192.0.2.1');
	expect($method->invoke($ssh, 'router.example.net'))->toBe('router.example.net');
});
it('skips a device whose SSH port cannot be reached within the timeout', function () {
	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_connect_timeout' ? '1' : '';

	// TEST-NET-1 is never routed, so the probe fails before ssh2 is used.
	$ssh    = new PHPSsh([], ['id' => 1, 'ipaddress' => '192.0.2.1'], 'user', 'pass', '');
	$method = new ReflectionMethod(PHPConnection::class, 'sshConnect');

	// The probe's connect failure is suppressed in production; keep PHPUnit
	// from recording it here.
	set_error_handler(fn () => true);

	try {
		expect($method->invoke($ssh))->toBeFalse();
	} finally {
		restore_error_handler();
	}
});

it('creates private staging directories and removes them with their contents', function () {
	$parent = sys_get_temp_dir() . '/rc-stage-parent-' . uniqid();
	mkdir($parent);

	$dir = plugin_routerconfigs_staging_dir($parent);

	expect($dir)->toStartWith($parent . DIRECTORY_SEPARATOR . '.rc-stage-');
	expect(fileperms($dir) & 0777)->toBe(0700);

	file_put_contents($dir . '/incoming', 'x');
	symlink('/etc/hostname', $dir . '/link');

	plugin_routerconfigs_staging_remove($dir);

	expect(is_dir($dir))->toBeFalse();
	expect(file_exists('/etc/hostname') || !is_link('/etc/hostname'))->toBeTrue();

	// A missing parent cannot hold one; removing nothing or a link is a no-op.
	expect(plugin_routerconfigs_staging_dir($parent . '/missing'))->toBeFalse();
	plugin_routerconfigs_staging_remove(false);

	symlink(sys_get_temp_dir(), $parent . '/.rc-stage-link');
	plugin_routerconfigs_staging_remove($parent . '/.rc-stage-link');
	expect(is_link($parent . '/.rc-stage-link'))->toBeTrue();

	unlink($parent . '/.rc-stage-link');
	rmdir($parent);
});
it('keeps dated and per-device archive folders inside the archive and out of the Cacti directory', function () {
	$archive = sys_get_temp_dir() . '/rc-dest-' . uniqid();
	$outside = sys_get_temp_dir() . '/rc-dest-out-' . uniqid();
	mkdir($archive);
	mkdir($outside);
	symlink($outside, $archive . '/escape');

	$root = realpath($archive) . DIRECTORY_SEPARATOR;

	expect(plugin_routerconfigs_archive_dir_contained($archive . '/2026-12-10/router1/', $root))->toBeTrue();
	expect(plugin_routerconfigs_archive_dir_contained($archive . '/escape/router1/', $root))->toBeFalse();
	expect(plugin_routerconfigs_archive_dir_contained($outside . '/router1/', $root))->toBeFalse();

	// An archive root above Cacti must not reach into the Cacti directory.
	$base  = realpath($GLOBALS['config']['base_path']);
	$above = dirname($base) . DIRECTORY_SEPARATOR;

	expect(plugin_routerconfigs_archive_dir_contained($base . '/plugins/router1/', $above))->toBeFalse();
	expect(plugin_routerconfigs_archive_dir_contained(dirname($base) . '/rc-missing-' . uniqid() . '/router1', $above))->toBeTrue();

	unlink($archive . '/escape');
	rmdir($archive);
	rmdir($outside);
});
it('publishes an SFTP download through a private staging directory', function () {
	$dir = sys_get_temp_dir() . '/rc-sftp-' . uniqid();
	mkdir($dir);
	symlink('/etc/hostname', $dir . '/router.cfg');

	$sftp = new class (['configfile' => '/cfg/startup'], ['id' => 1, 'ipaddress' => '192.0.2.1'], 'user', 'pass', '') extends PHPSftp {
		public $test_contents = "hostname r1\n";

		protected function sftpRead($source) {
			return $this->test_contents;
		}

		function Log($message) {
		}
	};

	// A link planted at the destination is replaced, and only the poller can read the file.
	expect($sftp->Download('router.cfg', $dir . '/'))->toBeTrue();
	expect(is_link($dir . '/router.cfg'))->toBeFalse();
	expect(file_get_contents($dir . '/router.cfg'))->toBe("hostname r1\n");
	expect(fileperms($dir . '/router.cfg') & 0777)->toBe(0600);

	// Nothing read, or nowhere to write: fail without leaving staging behind.
	$sftp->test_contents = '';
	expect($sftp->Download('empty.cfg', $dir . '/'))->toBeFalse();

	$sftp->test_contents = false;
	expect($sftp->Download('failed.cfg', $dir . '/'))->toBeFalse();

	$sftp->test_contents = "hostname r1\n";
	expect($sftp->Download('router.cfg', $dir . '/missing/'))->toBeFalse();

	expect(glob($dir . '/.rc-stage-*'))->toBe([]);
	expect(file_exists($dir . '/empty.cfg') || file_exists($dir . '/failed.cfg'))->toBeFalse();

	unlink($dir . '/router.cfg');
	rmdir($dir);
});

it('refuses stored backups inside the Cacti directory when the archive is above it', function () {
	$base  = realpath($GLOBALS['config']['base_path']);
	$above = dirname($base);

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_archive_path' ? $above : '';

	// The Cacti INFO-like files under the plugin are inside Cacti: never read or removed.
	expect(plugin_routerconfigs_backup_path(['directory' => $base . '/plugins/routerconfigs', 'filename' => 'INFO']))->toBeFalse();
	expect(plugin_routerconfigs_backup_path(['directory' => $base . '/plugins/routerconfigs', 'filename' => 'INFO'], false))->toBeFalse();

	// A link beside Cacti that points into it is refused as well.
	$link = $above . '/rc-into-cacti-' . uniqid();

	if (!@symlink($base . '/plugins/routerconfigs/INFO', $link)) {
		$this->markTestSkipped('Cannot create a link beside the Cacti directory');
	}

	try {
		expect(plugin_routerconfigs_backup_path(['directory' => $above, 'filename' => basename($link)]))->toBeFalse();
	} finally {
		unlink($link);
	}
});
it('publishes an archive file over a planted link while keeping its umask mode', function () {
	$dir = sys_get_temp_dir() . '/rc-archive-publish-' . uniqid();
	mkdir($dir);
	symlink('/etc/hostname', $dir . '/router-2026-12-10-0100');

	$staging = plugin_routerconfigs_staging_dir($dir);
	file_put_contents($staging . '/archive', "hostname r1\n");
	chmod($staging . '/archive', 0640);

	expect(plugin_routerconfigs_staging_publish($staging . '/archive', $dir . '/router-2026-12-10-0100', null))->toBeTrue();
	expect(is_link($dir . '/router-2026-12-10-0100'))->toBeFalse();
	expect(fileperms($dir . '/router-2026-12-10-0100') & 0777)->toBe(0640);

	plugin_routerconfigs_staging_remove($staging);
	unlink($dir . '/router-2026-12-10-0100');
	rmdir($dir);
});
it('keeps logging but stops printing for a quiet command-line run', function () {
	$printed = [];

	$GLOBALS['__stub_overrides']['cacti_log'] = function ($message, $also_print = false, $log_type = '', $level = 0) use (&$printed) {
		$printed[] = $also_print;
	};

	plugin_routerconfigs_log('NOTICE: shown on the console');

	$GLOBALS['routerconfigs_quiet'] = true;

	try {
		plugin_routerconfigs_log('NOTICE: logged only');
		plugin_routerconfigs_acquire_lock(true, 100000);
	} finally {
		unset($GLOBALS['routerconfigs_quiet']);
	}

	$GLOBALS['config']['is_web'] = true;

	try {
		expect(plugin_routerconfigs_log_output())->toBeFalse();
	} finally {
		$GLOBALS['config']['is_web'] = false;
	}

	expect($printed)->toBe([true, false, false]);
});