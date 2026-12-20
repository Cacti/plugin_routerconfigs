<?php
/*
 * plugin_routerconfigs_download_config() reads the change time from device
 * output. Only a parsed timestamp may be compared with, or stored as, the
 * device's last change; unparsed text falls back to the connection's value.
 */
require_once __DIR__ . '/../Support/PageHarness.php';

rc_page_include('router-devices.php', 'actions');

beforeEach(function () {
	$GLOBALS['__stub_overrides'] = [];
	$GLOBALS['__test_db_calls']  = [];
	$this->post                  = $_POST;
});

afterEach(function () {
	$_POST = $this->post;
});

class LastChangeCaptureSsh extends PHPSsh {
	public $test_channel = false;
	function __construct(array $deviceType, $device = [], $u = '', $p = '', $e = '', $b = false, $el = false) {
		$this->deviceType = $deviceType;
		$this->device     = ['id' => 1, 'hostname' => 'edge1'];
		$this->ip         = '192.0.2.1';
		$this->server     = '192.0.2.1';
	}
	protected function sshAvailable() { return true; }
	protected function sshConnect() { return (object) ['connected' => true]; }
	protected function sshAuthPassword() { return true; }
	protected function sshHostKey() { return ['type' => 'ssh-ed25519', 'fingerprint' => 'AA']; }
	protected function sshShell() { return fopen('php://memory', 'r+'); }
	protected function sshExec($command) {
		[$channel, $device] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		fwrite($device, $GLOBALS['lastchange_config']);
		fclose($device);
		return $channel;
	}
	protected function sshStderr($channel) {
		[$c, $d] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		fclose($d);
		return $c;
	}
	protected function sshExitStatus($channel) { return 0; }
	function Sleep() {}
	function Log($message) {}
}

function lastchange_run_download(string $config_text, $stored_lastchange): array {
	$dir = sys_get_temp_dir() . '/lastchange-' . bin2hex(random_bytes(4)) . '/';
	mkdir($dir . 'incoming', 0770, true);
	mkdir($dir . 'archive', 0770, true);
	$GLOBALS['lastchange_config'] = $config_text;
	$types    = new ReflectionProperty(PHPConnection::class, 'knownTypes');
	$original = $types->getValue();
	$types->setValue(null, [RCONFIG_CONNECT_SSH => [LastChangeCaptureSsh::class]]);
	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name) => [
		'routerconfigs_backup_path'  => $dir . 'incoming',
		'routerconfigs_archive_path' => $dir . 'archive',
		'routerconfigs_retry'        => 1,
	][$name] ?? '';
	$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = fn ($sql) => str_contains($sql, 'plugin_routerconfigs_accounts') ? ['username' => 'fixture', 'password' => 'x', 'enablepw' => ''] : [
		'capturecmd' => '/export', 'checkendinconfig' => '', 'timeout' => 1, 'sleep' => 1, 'connecttype' => RCONFIG_CONNECT_SSH, 'elevated' => '',
	];
	$device = ['id' => 1, 'hostname' => 'edge1', 'directory' => '', 'ipaddress' => '192.0.2.1', 'devicetype' => 1, 'lastchange' => $stored_lastchange,
		'timeout' => 1, 'sleep' => 1, 'connecttype' => RCONFIG_CONNECT_SSH, 'elevated' => '', 'debug' => ''];

	try {
		$result = plugin_routerconfigs_download_config($device, time());
	} finally {
		$types->setValue(null, $original);
		foreach (glob($dir . 'archive/*') ?: [] as $f) { @unlink($f); }
		foreach (glob($dir . 'incoming/{*,.rc-stage-*}', GLOB_BRACE) ?: [] as $f) { is_dir($f) ? @rmdir($f) : @unlink($f); }
		@rmdir($dir . 'incoming'); @rmdir($dir . 'archive'); @rmdir($dir);
	}

	$calls = [];
	foreach ($GLOBALS['__test_db_calls'] as $c) {
		if (str_contains($c['sql'] ?? '', 'SET lastchange') || str_contains($c['sql'] ?? '', 'INTO plugin_routerconfigs_backups')) {
			$calls[] = $c;
		}
	}
	return [$result, $calls];
}

$pad = str_repeat("! padding line to exceed one hundred bytes of configuration\n", 3) . "hostname edge1\nend\n";

function lastchange_calls(array $calls, string $needle): array {
	return array_values(array_filter($calls, fn ($c) => str_contains($c['sql'], $needle)));
}

describe('the change time read from device output', function () use ($pad) {
	it('stores a parsed change time as an integer', function () use ($pad) {
		[$result, $calls] = lastchange_run_download("Last configuration change at 12:00:00 UTC Mon Jan 4 2021 by admin\n" . $pad, '0');

		expect($result)->not->toBeFalse();
		$update = lastchange_calls($calls, 'SET lastchange');
		expect($update)->toHaveCount(1)
			->and($update[0]['params'][0])->toBe(strtotime('Jan 4 2021 12:00:00 UTC'));
	});

	it('skips the update when the stored change time is the same', function () use ($pad) {
		$ts = strtotime('Jan 4 2021 12:00:00 UTC');
		[, $calls] = lastchange_run_download("Last configuration change at 12:00:00 UTC Mon Jan 4 2021 by admin\n" . $pad, (string) $ts);

		expect(lastchange_calls($calls, 'SET lastchange'))->toBeEmpty();
	});

	it('never stores text it could not parse as the change time', function (string $text) use ($pad) {
		[, $calls] = lastchange_run_download("Last configuration change at $text by admin\n" . $pad, '5');

		expect(lastchange_calls($calls, 'SET lastchange'))->toBeEmpty();
		$insert = lastchange_calls($calls, 'INTO plugin_routerconfigs_backups');
		expect($insert)->toHaveCount(1)
			->and($insert[0]['params'][4])->toBeInt();
	})->with([
		'plain text'        => ['garbage'],
		'numeric-looking'   => ['0e1'],
		'too few fields'    => ['12:00:00 UTC Mon'],
	]);
});

describe('values the device list passes to the backup command', function () {
	it('passes only numeric device ids', function () {
		$seen = null;
		$GLOBALS['__stub_overrides']['exec_background'] = function ($cmd, $args = '') use (&$seen) {
			$seen = [$cmd, $args];
			throw new RuntimeException('stop before exit');
		};
		$GLOBALS['__stub_overrides']['get_nfilter_request_var'] = fn ($n) => $n === 'drp_action' ? (string) RCONFIG_DEVICE_BACKUP : '';
		$GLOBALS['__stub_overrides']['get_request_var']         = fn ($n) => $n === 'drp_action' ? (string) RCONFIG_DEVICE_BACKUP : '';
		$GLOBALS['__stub_overrides']['isset_request_var']       = fn ($n) => false;
		$GLOBALS['__stub_overrides']['read_config_option']      = fn ($n) => $n === 'path_php_binary' ? '/usr/bin/php' : '';
		$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn () => 'h';
		$_POST = ['chk_1' => 'on', 'chk_2;x' => 'on', "chk_3\n" => 'on', 'chk_4$(x)' => 'on', 'chk_`x`' => 'on', 'x;chk_5' => 'on', 'chk_7' => '1;x'];

		try {
			rc_page_capture('actions_devices');
		} catch (RuntimeException) {
		}

		expect($seen)->not->toBeNull()
			->and($seen[1])->toMatch('/^ -q \S+\/plugins\/routerconfigs\/router-download\.php --devices=1,3,7$/');
	});
});

describe('stored account credentials', function () {
	it('round-trips an encoded password', function () {
		expect(plugin_routerconfigs_decode(plugin_routerconfigs_encode('s3cret')))->toBe('s3cret');
	});

	it('does not create objects while decoding', function () {
		$encoded = base64_encode(serialize(['password' => new ArrayObject([1])]));

		$out = plugin_routerconfigs_decode($encoded);

		expect(is_object($out) && $out instanceof ArrayObject)->toBeFalse()
			->and(is_array($out) ? ($out['password'] ?? null) : null)->not->toBeInstanceOf(ArrayObject::class);
	});
});
