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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

describe('integration: routerconfigs full-stack pipeline', function () {
	it('validates target, masks secrets before diffing, checks baseline, renders pill, and plans retention', function () {
		// 1. Validate and normalize target
		$target = routerconfigs_normalize_device_target('Core-RTR-01.example.net', 22, 'SSH');
		expect($target['valid'])->toBeTrue();
		expect($target['address'])->toBe('core-rtr-01.example.net');

		// 2. Check core compatibility and sql_save contract
		expect(routerconfigs_core_supports('db_prepared'))->toBeTrue();
		expect(routerconfigs_sql_save_ok(101))->toBeTrue();

		// 3. Execute a safe command via core_compat wrapper
		$cmd_out  = null;
		$cmd_code = null;
		$cmd_ok   = routerconfigs_process_command(PHP_BINARY, ['-r', 'echo "backup-ok";'], $cmd_out, $cmd_code);
		expect($cmd_ok)->toBeTrue();
		expect($cmd_code)->toBe(0);
		expect($cmd_out)->toBe(['backup-ok']);

		// 4. Mask secrets before diffing two config revisions
		$prev_raw = implode("\n", [
			'hostname core-rtr-01',
			'enable secret 5 $1$oldHashValue',
			'snmp-server community OldSecretComm RO',
			'ip ssh version 2',
			'service timestamps log datetime msec',
		]);

		$curr_raw = implode("\n", [
			'hostname core-rtr-01',
			'enable secret 5 $1$newHashValue',
			'snmp-server community NewSecretComm RO',
			'ip ssh version 2',
			'service timestamps log datetime msec',
			'ip http server',
		]);

		[$prev_masked, $curr_masked] = routerconfigs_mask_comparison(explode("\n", $prev_raw), explode("\n", $curr_raw));

		$diff = plugin_routerconfigs_config_unified_diff($prev_masked, $curr_masked);

		expect($diff)->not->toContain('$1$oldHashValue');
		expect($diff)->not->toContain('$1$newHashValue');
		expect($diff)->not->toContain('OldSecretComm');
		expect($diff)->not->toContain('NewSecretComm');
		expect($diff)->toContain('+ip http server');

		// 5. Check baseline compliance on the new config and render status pill
		$baseline = routerconfigs_check_baseline(
			$curr_raw,
			['ip ssh version 2', 'service timestamps log datetime msec', 'no ip http server'],
			['^ip http server$']
		);

		expect($baseline['compliant'])->toBeFalse();
		expect($baseline['missing'])->toBe(['no ip http server']);
		expect($baseline['forbidden'])->toHaveCount(1);

		$pill = routerconfigs_status_pill($baseline['compliant'] ? 'compliant' : 'noncompliant', 'Non-Compliant');
		expect($pill)->toBe("<span class='rc-status-pill deviceDown'>Non-Compliant</span>");

		// 6. Plan backup retention across historical snapshots
		$now     = 1700000000;
		$backups = [
			['id' => 1, 'btime' => $now - (120 * 86400)],
			['id' => 2, 'btime' => $now - (95 * 86400)],
			['id' => 3, 'btime' => $now - (5 * 86400)],
			['id' => 4, 'btime' => $now],
		];

		$plan = routerconfigs_backup_retention_plan($backups, 2, 90, $now);
		expect(array_column($plan['keep'], 'id'))->toBe([4, 3]);
		expect(array_column($plan['prune'], 'id'))->toBe([2, 1]);
	});
});

it('shows a change to a masked value without printing either value', function () {
	$old = 'snmp-server community OldCommunity RO';
	$new = 'snmp-server community NewCommunity RO';
	[$before, $after] = routerconfigs_mask_comparison([$old], [$new]);
	$diff = plugin_routerconfigs_config_unified_diff($before, $after);

	expect($diff)->toContain('-snmp-server community [REDACTED]', '+snmp-server community [REDACTED]')
		->not->toContain('OldCommunity', 'NewCommunity');

	[$before, $after] = routerconfigs_mask_comparison([$old], ['hostname core', $old]);
	expect($after[1])->toBe($before[0]);
});
