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

describe('property: routerconfigs_mask_secrets', function () {
	it('is idempotent and preserves line count across generated configs', function () {
		routerconfigs_test_seed(20260419);

		for ($i = 0; $i < 40; $i++) {
			$secret = 'SecR3t_' . routerconfigs_test_rand(10000, 99999);
			$lines  = [
				'hostname rtr-' . $i,
				'enable secret 5 ' . $secret,
				'username ops password 7 ' . $secret,
				'snmp-server community ' . $secret . ' RO',
				'tacacs-server key ' . $secret,
				'radius-server key ' . $secret,
				'pre-shared-key ascii-text "' . $secret . '"',
				'interface Loopback0',
			];
			$raw  = implode("\n", $lines);
			$once = routerconfigs_mask_secrets($raw);
			$twice = routerconfigs_mask_secrets($once);

			expect($twice)->toBe($once);
			expect(substr_count($once, "\n"))->toBe(count($lines) - 1);
			expect($once)->not->toContain($secret);
		}
	});
});

describe('property: routerconfigs_backup_retention_plan', function () {
	it('partitions backups, preserves at least keep_count newest, and is permutation-invariant', function () {
		routerconfigs_test_seed(20260420);
		$now = 1700000000;

		for ($trial = 0; $trial < 30; $trial++) {
			$total      = routerconfigs_test_rand(0, 25);
			$keep_count = routerconfigs_test_rand(0, 15);
			$max_age    = routerconfigs_test_rand(1, 120);
			$backups    = [];

			for ($i = 1; $i <= $total; $i++) {
				$backups[] = [
					'id'    => $i,
					'btime' => $now - (routerconfigs_test_rand(0, 200) * 86400),
				];
			}

			$plan1    = routerconfigs_backup_retention_plan($backups, $keep_count, $max_age, $now);
			$shuffled = $backups;
			$shuffled = routerconfigs_test_shuffle($shuffled);
			$plan2    = routerconfigs_backup_retention_plan($shuffled, $keep_count, $max_age, $now);

			expect(count($plan1['keep']) + count($plan1['prune']))->toBe($total);
			expect(count($plan1['keep']))->toBeGreaterThanOrEqual(min($keep_count, $total));
			expect(array_column($plan1['keep'], 'id'))->toBe(array_column($plan2['keep'], 'id'));
			expect(array_column($plan1['prune'], 'id'))->toBe(array_column($plan2['prune'], 'id'));

			$cutoff = $now - ($max_age * 86400);

			foreach ($plan1['prune'] as $pruned) {
				expect($pruned['btime'])->toBeLessThan($cutoff);
			}
		}
	});
});

describe('property: routerconfigs_normalize_device_target', function () {
	it('accepts all valid combinations of IPv4, protocol, and port 1..65535', function () {
		routerconfigs_test_seed(20260421);
		$protocols = ['ssh', 'telnet', 'tftp', 'scp', 'SSH', 'Telnet'];

		for ($i = 0; $i < 40; $i++) {
			$ip    = routerconfigs_test_rand(1, 223) . '.' . routerconfigs_test_rand(0, 255) . '.' . routerconfigs_test_rand(0, 255) . '.' . routerconfigs_test_rand(1, 254);
			$port  = routerconfigs_test_rand(1, 65535);
			$proto = $protocols[routerconfigs_test_rand(0, count($protocols) - 1)];

			$res = routerconfigs_normalize_device_target($ip, $port, $proto);

			expect($res['valid'])->toBeTrue();
			expect($res['type'])->toBe('ipv4');
			expect($res['port'])->toBe($port);
			expect($res['protocol'])->toBe(strtolower($proto));
			expect($res['error'])->toBe('');
		}
	});

	it('rejects out-of-range ports deterministically', function () {
		foreach ([-100, -1, 0, 65536, 100000] as $bad_port) {
			$res = routerconfigs_normalize_device_target('192.0.2.1', $bad_port, 'ssh');
			expect($res['valid'])->toBeFalse();
			expect($res['error'])->not->toBe('');
		}
	});
});

describe('property: sql_save_ok and status_pill', function () {
	it('classifies positive integer IDs as ok and falsy/non-positive values as not ok', function () {
		for ($id = 1; $id <= 20; $id++) {
			expect(routerconfigs_sql_save_ok($id))->toBeTrue();
			expect(routerconfigs_sql_save_ok((string) $id))->toBeTrue();
		}

		foreach ([false, null, '', 0, '0', -1, '-5', 'abc', []] as $bad) {
			expect(routerconfigs_sql_save_ok($bad))->toBeFalse();
		}
	});

	it('always emits a closed span with escaped label text', function () {
		foreach (['up', 'down', 'warning', 'disabled', 'custom-status'] as $status) {
			$pill = routerconfigs_status_pill($status, '<tag>&"quote"');
			expect($pill)->toStartWith("<span class='rc-status-pill ");
			expect($pill)->toEndWith('</span>');
			expect($pill)->not->toContain('<tag>');
		}
	});
});
