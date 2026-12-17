<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * plugin_routerconfigs_view_device_config() looks up the backup to show
 * from the ids it is given, not from whatever 'id' the request carries.
 */

require_once __DIR__ . '/../Support/PageHarness.php';

describe('plugin_routerconfigs_view_device_config()', function () {
	beforeEach(function () {
		$this->lookups = [];

		$lookups = &$this->lookups;

		// The request's own id differs from every id passed in below.
		$GLOBALS['__stub_overrides']['get_request_var']       = fn ($name) => $name === 'id' ? '99' : '';
		$GLOBALS['__stub_overrides']['get_nfilter_request_var'] = fn ($name) => $name === 'tab' ? 'backups' : '';
		$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = function ($sql, $params) use (&$lookups) {
			$lookups[] = ['sql' => $sql, 'params' => $params];

			return [
				'id'        => 1,
				'hostname'  => 'core-sw1',
				'ipaddress' => '192.0.2.1',
				'directory' => sys_get_temp_dir(),
				'filename'  => 'routerconfigs-missing-' . uniqid() . '.cfg',
				'btime'     => 0,
			];
		};
	});

	it('looks the backup up by the id it is given', function (int $backup_id, int $device_id, string $where) {
		rc_page_capture(fn () => plugin_routerconfigs_view_device_config($backup_id, $device_id, 'router-backups.php'));

		expect($this->lookups)->toHaveCount(1)
			->and($this->lookups[0]['sql'])->toContain($where)
			->and($this->lookups[0]['params'])->toBe([$backup_id ?: $device_id]);
	})->with([
		'backup id'               => [5, 0, 'WHERE prb.id=?'],
		'backup id wins'          => [5, 7, 'WHERE prb.id=?'],
		'latest backup of device' => [0, 7, 'WHERE prd.id=?'],
	])->covers('plugin_routerconfigs_view_device_config');

	it('looks nothing up when given no id', function () {
		$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => '';

		rc_page_capture(fn () => plugin_routerconfigs_view_device_config(0, 0));

		expect($this->lookups)->toBe([]);
	})->covers('plugin_routerconfigs_view_device_config');
});
