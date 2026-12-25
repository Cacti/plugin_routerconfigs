<?php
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Plugin\Routerconfigs\RouterconfigsToolkit;

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

describe('golden record: routerconfigs_mask_secrets', function () {
	it('masks Cisco IOS, Juniper Junos, and MikroTik secrets while preserving structure', function () {
		$raw = implode("\n", [
			'hostname core-rtr-01',
			'enable secret 5 $1$mERr$hx5rVt7rPNoS4wqbXKX7m0',
			'enable password 7 0822455D0A16',
			'username netops privilege 15 secret 9 $9$abc123def456',
			'username backup password 7 121A0C041104',
			'snmp-server community s3cr3tComm RO 10',
			'tacacs-server key 7 094F471A1A0A',
			'radius-server key MyRadiusSecretKey',
			'crypto isakmp key 6 MyIkeSecret address 192.0.2.10',
			'pre-shared-key ascii-text "$9$juniperPskValue"',
			'/ip ipsec peer add name=branch pre-shared-key="MikroTikPsk99"',
			'interface GigabitEthernet0/0',
			' description Uplink to Core',
		]);

		$expected = implode("\n", [
			'hostname core-rtr-01',
			'enable secret 5 [REDACTED]',
			'enable password 7 [REDACTED]',
			'username netops privilege 15 secret 9 [REDACTED]',
			'username backup password 7 [REDACTED]',
			'snmp-server community [REDACTED] RO 10',
			'tacacs-server key 7 [REDACTED]',
			'radius-server key [REDACTED]',
			'crypto isakmp key 6 MyIkeSecret address 192.0.2.10',
			'pre-shared-key ascii-text [REDACTED]',
			'/ip ipsec peer add name=branch pre-shared-key=[REDACTED]',
			'interface GigabitEthernet0/0',
			' description Uplink to Core',
		]);

		expect(routerconfigs_mask_secrets($raw))->toBe($expected);
	});
});

describe('golden record: routerconfigs_check_baseline', function () {
	it('returns compliant=true when all required lines exist and no forbidden patterns match', function () {
		$config = implode("\n", [
			'service timestamps log datetime msec',
			'no ip http server',
			'ip ssh version 2',
			'banner motd ^Authorized access only^',
		]);

		$result = routerconfigs_check_baseline(
			$config,
			['service timestamps log datetime msec', 'ip ssh version 2'],
			['^ip http server$', '^telnet']
		);

		expect($result)->toBe([
			'compliant' => true,
			'missing'   => [],
			'forbidden' => [],
		]);
	});

	it('reports missing required lines and masks secrets in forbidden matches', function () {
		$config = implode("\n", [
			'hostname edge-01',
			'snmp-server community public RO',
			'ip http server',
		]);

		$result = routerconfigs_check_baseline(
			$config,
			['ip ssh version 2', 'service password-encryption'],
			['snmp-server community public', '^ip http server$']
		);

		expect($result['compliant'])->toBeFalse();
		expect($result['missing'])->toBe(['ip ssh version 2', 'service password-encryption']);
		expect($result['forbidden'])->toBe([
			[
				'pattern' => 'snmp-server community public',
				'line'    => 2,
				'text'    => 'snmp-server community [REDACTED] RO',
			],
			[
				'pattern' => '^ip http server$',
				'line'    => 3,
				'text'    => 'ip http server',
			],
		]);
	});
});

describe('golden record: routerconfigs_backup_retention_plan', function () {
	it('keeps at least keep_count newest backups and prunes only older-than-max-age entries', function () {
		$now     = 1700000000;
		$day     = 86400;
		$backups = [
			['id' => 1, 'btime' => $now - (120 * $day)],
			['id' => 2, 'btime' => $now - (95 * $day)],
			['id' => 3, 'btime' => $now - (45 * $day)],
			['id' => 4, 'btime' => $now - (10 * $day)],
			['id' => 5, 'btime' => $now - (1 * $day)],
		];

		$plan = routerconfigs_backup_retention_plan($backups, 2, 90, $now);

		expect(array_column($plan['keep'], 'id'))->toBe([5, 4, 3]);
		expect(array_column($plan['prune'], 'id'))->toBe([2, 1]);
	});

	it('never prunes below keep_count even when all backups exceed max_age_days', function () {
		$now     = 1700000000;
		$day     = 86400;
		$backups = [
			['id' => 10, 'btime' => $now - (200 * $day)],
			['id' => 11, 'btime' => $now - (150 * $day)],
			['id' => 12, 'btime' => $now - (100 * $day)],
		];

		$plan = routerconfigs_backup_retention_plan($backups, 2, 30, $now);

		expect(array_column($plan['keep'], 'id'))->toBe([12, 11]);
		expect(array_column($plan['prune'], 'id'))->toBe([10]);
	});
});

describe('golden record: routerconfigs_normalize_device_target', function () {
	it('normalizes valid IPv4, IPv6, and hostnames', function () {
		expect(routerconfigs_normalize_device_target('192.0.2.10', 22, 'SSH'))->toBe([
			'valid'    => true,
			'address'  => '192.0.2.10',
			'port'     => 22,
			'protocol' => 'ssh',
			'type'     => 'ipv4',
			'error'    => '',
		]);

		expect(routerconfigs_normalize_device_target('2001:DB8::1', 23, 'telnet'))->toBe([
			'valid'    => true,
			'address'  => '2001:db8::1',
			'port'     => 23,
			'protocol' => 'telnet',
			'type'     => 'ipv6',
			'error'    => '',
		]);

		expect(routerconfigs_normalize_device_target(' Core-SW01.Example.NET ', 69, 'tftp'))->toBe([
			'valid'    => true,
			'address'  => 'core-sw01.example.net',
			'port'     => 69,
			'protocol' => 'tftp',
			'type'     => 'hostname',
			'error'    => '',
		]);
	});

	it('rejects invalid port, protocol, or address', function () {
		$bad_port = routerconfigs_normalize_device_target('192.0.2.1', 0, 'ssh');
		expect($bad_port['valid'])->toBeFalse();

		$bad_proto = routerconfigs_normalize_device_target('192.0.2.1', 22, 'ftp');
		expect($bad_proto['valid'])->toBeFalse();

		$bad_addr = routerconfigs_normalize_device_target('bad host!', 22, 'scp');
		expect($bad_addr['valid'])->toBeFalse();
	});
});

describe('golden record: core_compat wrappers', function () {
	it('checks core capabilities, sql_save results, and status pills deterministically', function () {
		expect(routerconfigs_core_supports('sql_save'))->toBeTrue();
		expect(routerconfigs_core_supports('db_prepared'))->toBeTrue();
		expect(routerconfigs_core_supports('function:routerconfigs_mask_secrets'))->toBeTrue();
		expect(routerconfigs_core_supports('nonexistent_capability'))->toBeFalse();

		expect(routerconfigs_sql_save_ok(42))->toBeTrue();
		expect(routerconfigs_sql_save_ok('42'))->toBeTrue();
		expect(routerconfigs_sql_save_ok(false))->toBeFalse();
		expect(routerconfigs_sql_save_ok(0))->toBeFalse();
		expect(routerconfigs_sql_save_ok(null))->toBeFalse();

		expect(routerconfigs_status_pill('up', 'Compliant'))->toBe("<span class='rc-status-pill deviceUp'>Compliant</span>");
		expect(routerconfigs_status_pill('down', 'Failed <1>'))->toBe("<span class='rc-status-pill deviceDown'>Failed &lt;1&gt;</span>");
		expect(routerconfigs_status_pill('warning', 'Drifted'))->toBe("<span class='rc-status-pill deviceRecovering'>Drifted</span>");
	});
});

describe('golden record: existing pure helpers in includes/functions.php', function () {
	it('locks down path and hostname validation helpers', function () {
		expect(plugin_routerconfigs_safe_name('router1.cfg'))->toBe('router1.cfg');
		expect(plugin_routerconfigs_safe_name('../etc/passwd'))->toBeFalse();
		expect(plugin_routerconfigs_safe_name('.hidden'))->toBeFalse();

		expect(plugin_routerconfigs_safe_subdir('/dc1\\core/'))->toBe('dc1/core/');
		expect(plugin_routerconfigs_safe_subdir('dc1/../etc'))->toBeFalse();

		expect(plugin_routerconfigs_valid_hostname('core-rtr_01.example.net'))->toBeTrue();
		expect(plugin_routerconfigs_valid_hostname('-bad-start'))->toBeFalse();

		expect(plugin_routerconfigs_backup_filename('edge01'))->toBe('edge01');
		expect(plugin_routerconfigs_backup_filename('a/b'))->toBeFalse();

		expect(plugin_routerconfigs_valid_address('192.0.2.55'))->toBeTrue();
		expect(plugin_routerconfigs_valid_address('2001:db8::1'))->toBeTrue();
		expect(plugin_routerconfigs_valid_address("bad\naddr"))->toBeFalse();
	});

	it('locks down config text, exclude pattern, and login prompt helpers', function () {
		expect(plugin_routerconfigs_is_text_config("hostname r1\nend\n"))->toBeTrue();
		expect(plugin_routerconfigs_is_text_config("bin\0ary"))->toBeFalse();

		expect(plugin_routerconfigs_parse_exclude_patterns("  ^!Time:\n\n^ntp clock-period \r\n"))->toBe([
			'^!Time:',
			'^ntp clock-period',
		]);

		expect(plugin_routerconfigs_parse_login_prompts("Press any key|<CR>\nSelect unit:|1\ninvalid_line\n"))->toBe([
			['prompt' => 'Press any key', 'response' => ''],
			['prompt' => 'Select unit:', 'response' => '1'],
		]);

		$volatile = plugin_routerconfigs_diff_volatile_patterns();
		expect($volatile)->toContain('^! (Last|No) configuration change (at|since)');
		expect(plugin_routerconfigs_diff_exclude_lines(
			['! Last configuration change at 12:00:00', 'hostname r1'],
			$volatile
		))->toBe(['hostname r1']);
	});
});

describe('golden record: Cacti\Plugin\Routerconfigs\RouterconfigsToolkit', function () {
	it('exposes all toolkit static methods with identical behavior to legacy wrappers', function () {
		expect(RouterconfigsToolkit::coreSupports('sql_save'))->toBeTrue();
		expect(RouterconfigsToolkit::coreSupports('nonexistent_capability'))->toBeFalse();

		$cmd_out  = null;
		$cmd_code = null;
		expect(RouterconfigsToolkit::processCommand(PHP_BINARY, ['-r', 'echo "ok";'], $cmd_out, $cmd_code))->toBeTrue();
		expect($cmd_code)->toBe(0);
		expect($cmd_out)->toBe(['ok']);

		expect(RouterconfigsToolkit::sqlSaveOk(42))->toBeTrue();
		expect(RouterconfigsToolkit::sqlSaveOk(false))->toBeFalse();
		expect(RouterconfigsToolkit::statusPill('up', 'Compliant'))->toBe("<span class='rc-status-pill deviceUp'>Compliant</span>");
		expect(RouterconfigsToolkit::maskSecrets('enable secret 5 $1$mERr$hx5rVt7rPNoS4wqbXKX7m0'))->toBe('enable secret 5 [REDACTED]');

		$baseline = RouterconfigsToolkit::checkBaseline(
			"hostname edge-01\nsnmp-server community public RO\n",
			['ip ssh version 2'],
			['snmp-server community public']
		);
		expect($baseline['compliant'])->toBeFalse();
		expect($baseline['missing'])->toBe(['ip ssh version 2']);
		expect($baseline['forbidden'][0]['text'])->toBe('snmp-server community [REDACTED] RO');

		$now  = 1700000000;
		$plan = RouterconfigsToolkit::backupRetentionPlan([
			['id' => 1, 'btime' => $now - (120 * 86400)],
			['id' => 2, 'btime' => $now - (1 * 86400)],
		], 1, 90, $now);
		expect(array_column($plan['keep'], 'id'))->toBe([2]);
		expect(array_column($plan['prune'], 'id'))->toBe([1]);

		expect(RouterconfigsToolkit::normalizeDeviceTarget('192.0.2.10', 22, 'SSH'))->toBe([
			'valid'    => true,
			'address'  => '192.0.2.10',
			'port'     => 22,
			'protocol' => 'ssh',
			'type'     => 'ipv4',
			'error'    => '',
		]);
	});
});
