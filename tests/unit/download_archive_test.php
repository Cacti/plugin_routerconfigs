<?php

declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * plugin_routerconfigs_download_config() with only the SSH transport
 * replaced: what is stored in the archive, under which name, and which
 * settings the connection uses.
 */
require_once __DIR__ . '/../Support/PageHarness.php';

rc_page_include('router-devices.php', 'actions');

class ArchiveCaptureSsh extends PHPSsh {
	public static array $seen = [];

	public function __construct($devicetype, $device, $user = '', $pass = '', $enablepw = '', $buffer_debug = false, $elevated = false) {
		$this->deviceType = $devicetype;
		$this->device     = $device;
		$this->ip         = '192.0.2.1';
		$this->server     = '192.0.2.1';
	}

	protected function sshAvailable() {
		return true;
	}

	protected function sshConnect() {
		return (object) [];
	}

	protected function sshAuthPassword() {
		return true;
	}

	protected function sshHostKey() {
		return ['type' => 'ssh-ed25519', 'fingerprint' => 'AA'];
	}

	protected function sshExec($command) {
		$channel = fopen('php://temp', 'r+');
		fwrite($channel, $GLOBALS['rc_archive_config']);
		rewind($channel);

		return $channel;
	}

	protected function sshStderr($channel) {
		return fopen('php://temp', 'r+');
	}

	protected function sshExitStatus($channel) {
		return 0;
	}

	public function setTimeout($timeout) {
		self::$seen['timeout'] = $timeout;
	}

	public function setSleep($sleep) {
		self::$seen['sleep'] = $sleep;
	}

	public function Sleep() {
	}

	public function Log($message) {
	}
}

/**
 * Backs up one device whose SSH capture returns $config.
 *
 * @param int    $id     The device id.
 * @param string $config The bytes the device sends.
 *
 * @return array{result: bool, device: array, stored: array, error: mixed}
 */
function rc_archive_backup(int $id, string $config): array {
	$GLOBALS['rc_archive_config'] = $config;
	$GLOBALS['__test_db_calls']   = [];

	$device = ['id' => $id, 'hostname' => 'device' . $id, 'directory' => '', 'ipaddress' => '192.0.2.1', 'devicetype' => 1,
		'lastchange' => '', 'timeout' => '', 'sleep' => '', 'connecttype' => 'ssh', 'elevated' => ''];
	$result = plugin_routerconfigs_download_config($device, time());
	$stored = [];
	$error  = null;

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'] ?? '', 'INTO plugin_routerconfigs_backups')) {
			$stored = ['directory' => $call['params'][2], 'filename' => $call['params'][3]];

			$GLOBALS['rc_archive_rows'][] = $stored;
		} elseif (str_contains($call['sql'] ?? '', 'SET lasterror')) {
			$error = $call['params'][0];
		}
	}

	return ['result' => $result, 'device' => $device, 'stored' => $stored, 'error' => $error];
}

beforeEach(function () {
	$this->root = sys_get_temp_dir() . '/rc-archive-' . bin2hex(random_bytes(4));
	mkdir($this->root . '/incoming', 0770, true);
	mkdir($this->root . '/archive', 0770, true);

	$this->options = [
		'routerconfigs_backup_path'  => $this->root . '/incoming',
		'routerconfigs_archive_path' => $this->root . '/archive',
		'routerconfigs_retry'        => 1,
	];

	$GLOBALS['rc_archive_rows']  = [];
	$GLOBALS['__stub_overrides'] = [
		'read_config_option'     => fn ($name) => $this->options[$name] ?? '',
		'db_fetch_row_prepared'  => fn ($sql) => str_contains($sql, 'plugin_routerconfigs_accounts')
			? ['username' => 'fixture', 'password' => 'x', 'enablepw' => '']
			: ['capturecmd' => '/export', 'checkendinconfig' => '', 'timeout' => null, 'sleep' => null, 'connecttype' => 'ssh', 'elevated' => ''],
		'db_fetch_cell_prepared' => fn ($sql, $params = []) => str_contains($sql, 'plugin_routerconfigs_backups')
			? cacti_count(array_filter($GLOBALS['rc_archive_rows'], fn ($row) => [$row['directory'], $row['filename']] === array_slice($params, 0, 2)))
			: 0,
	];

	$this->types = new ReflectionProperty(PHPConnection::class, 'knownTypes');
	$this->known = $this->types->getValue();
	$this->types->setValue(null, ['ssh' => [ArchiveCaptureSsh::class]]);
	$this->body = str_repeat("interface x\n", 20);
});

afterEach(function () {
	$this->types->setValue(null, $this->known);
	$GLOBALS['__stub_overrides'] = [];

	array_map(unlink(...), glob($this->root . '/*/*') ?: []);

	rmdir($this->root . '/incoming');
	rmdir($this->root . '/archive');
	rmdir($this->root);
});

it('keeps one file for each backup when devices report the same host name in the same minute', function () {
	$configs = [
		2 => "hostname Switch\n! device two\n" . $this->body,
		3 => "hostname Switch\n! device three\n" . $this->body,
	];
	$stored = [];

	foreach ($configs as $id => $config) {
		$backup = rc_archive_backup($id, $config);

		expect($backup['result'])->toBeTrue();
		$stored[$id] = $backup['stored'];
	}

	// A second backup of the same device must not replace the first either.
	$again = rc_archive_backup(3, $configs[3] . "! later\n");

	expect($again['device']['lastfile'])->toEndWith('/' . $again['stored']['filename'])
		->and(plugin_routerconfigs_read_backup_file($stored[2]))->toBe($configs[2])
		->and(plugin_routerconfigs_read_backup_file($stored[3]))->toBe($configs[3])
		->and(plugin_routerconfigs_read_backup_file($again['stored']))->toBe($configs[3] . "! later\n")
		->and($stored[2]['filename'])->toMatch('/^Switch-\d{4}-\d\d-\d\d-\d{4}$/')
		->and($stored[3]['filename'])->toMatch('/^Switch-\d{4}-\d\d-\d\d-\d{4}(-3)?$/');
});

it('does not give a new backup the name of a stored one whose file is gone', function () {
	$first = rc_archive_backup(2, "hostname Switch\n! device two\n" . $this->body);
	unlink($first['device']['lastfile']);

	$second = rc_archive_backup(3, "hostname Switch\n! device three\n" . $this->body);

	expect($second['result'])->toBeTrue()
		->and($second['stored']['filename'])->not->toBe($first['stored']['filename'])
		->and(plugin_routerconfigs_read_backup_file($first['stored']))->toBeFalse();
});

it('never replaces a file or link that is already in the archive directory', function () {
	file_put_contents($this->root . '/archive/Switch', 'kept');
	symlink($this->root . '/nowhere', $this->root . '/archive/Switch-9');

	expect(plugin_routerconfigs_archive_reserve($this->root . '/archive/', 'Switch', 9))->toBe($this->root . '/archive/Switch-9-2')
		->and(file_get_contents($this->root . '/archive/Switch'))->toBe('kept')
		->and(file_exists($this->root . '/nowhere'))->toBeFalse();
});

it('gives up when no archive name can be reserved', function () {
	expect(plugin_routerconfigs_archive_reserve($this->root . '/missing/', 'Switch', 1))->toBeFalse();

	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared'] = fn () => 1;

	expect(plugin_routerconfigs_archive_reserve($this->root . '/archive/', 'Switch', 1))->toBeFalse()
		->and(glob($this->root . '/archive/*'))->toBe([]);
});

it('stores the bytes the device sent', function (string $config) {
	$backup = rc_archive_backup(4, $config);

	expect($backup['result'])->toBeTrue()
		->and(plugin_routerconfigs_read_backup_file($backup['stored']) === $config)->toBeTrue();
})->with([
	'LF'     => [str_repeat("interface x\n", 20)],
	'CRLF'   => [str_repeat("interface x\r\n", 20)],
	'binary' => ["\x1f\x8b\x08\0" . str_repeat("\0\n\r\n\r\xff", 60)],
]);

it('shows only real changes against a backup archived with added carriage returns', function (string $old, string $new) {
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [
		['directory' => $this->root . '/archive', 'filename' => 'new'],
		['directory' => $this->root . '/archive', 'filename' => 'old'],
	];

	file_put_contents($this->root . '/archive/old', $old);
	file_put_contents($this->root . '/archive/new', $new);

	expect(plugin_routerconfigs_device_config_diff(5, [], 3))->toBe('');

	file_put_contents($this->root . '/archive/new', str_replace('10.0.0.1', '10.0.0.2', $new));

	$changed = preg_grep('/^[+-][^+-]/', explode("\n", plugin_routerconfigs_device_config_diff(5, [], 3)));

	expect($changed)->toHaveCount(2);
})->with([
	'the device sends LF'   => ["hostname r1\r\nip address 10.0.0.1\r\n", "hostname r1\nip address 10.0.0.1\n"],
	'the device sends CRLF' => ["hostname r1\r\r\nip address 10.0.0.1\r\r\n", "hostname r1\r\nip address 10.0.0.1\r\n"],
]);

it('reads the host name whatever the line endings are', function (string $newline) {
	$backup = rc_archive_backup(5, str_replace("\n", $newline, "! first\nhostname core1\n" . $this->body));

	expect($backup['stored']['filename'])->toStartWith('core1-');
})->with(['LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"]]);

it('reports a reply that is too short to be a configuration as a failure', function () {
	$backup = rc_archive_backup(6, "% Authorization failed.\n");

	expect($backup['result'])->toBeFalse()
		->and($backup['stored'])->toBe([])
		->and($backup['error'])->toContain('too short')
		->and(glob($this->root . '/archive/*'))->toBe([]);
});
