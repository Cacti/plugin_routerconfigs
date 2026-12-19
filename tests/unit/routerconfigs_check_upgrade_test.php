<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for routerconfigs_check_upgrade() and
 * routerconfigs_ensure_hostkey_schema() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	// Define routerconfigs_upgrade_tables()/*_table_data() from the real
	// checkout so check_upgrade() runs while base_path is sandboxed below.
	require_once __DIR__ . '/../../includes/database.php';
});

beforeEach(function () {
	$GLOBALS['__stub_overrides'] = array();
	$GLOBALS['__test_db_calls']  = array();

	// Sandbox base_path so the upgrade-path tests run
	// routerconfigs_prune_files() against a throwaway tree with no
	// manifest.json (prune no-ops), never the real checkout. The temp tree
	// carries a copy of the real INFO (so plugin_routerconfigs_version()
	// still matches) and an empty includes/database.php the top-level
	// require_once in check_upgrade() can load harmlessly.
	$GLOBALS['__rc_base_restore'] = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/routerconfigs-test-' . uniqid();
	mkdir($base . '/plugins/routerconfigs/includes', 0777, true);
	copy(__DIR__ . '/../../INFO', $base . '/plugins/routerconfigs/INFO');
	file_put_contents($base . '/plugins/routerconfigs/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;
});

afterEach(function () {
	if (isset($GLOBALS['__rc_base_restore'])) {
		$GLOBALS['config']['base_path'] = $GLOBALS['__rc_base_restore'];
	}
});

it('does nothing on a page that does not need the version check', function () {
	$GLOBALS['__stub_overrides']['get_current_page'] = fn () => 'graphs.php';

	routerconfigs_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('skips the upgrade when the INFO file has no version', function () {
	file_put_contents($GLOBALS['config']['base_path'] . '/plugins/routerconfigs/INFO', "[info]\nname = routerconfigs\n");

	$GLOBALS['__stub_overrides']['get_current_page']      = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared'] = fn ($sql, $params) => '2.0';

	routerconfigs_check_upgrade();

	$writes = array_filter($GLOBALS['__test_db_calls'], fn ($call) => in_array($call['fn'], ['db_execute', 'db_execute_prepared'], true));

	expect($writes)->toBeEmpty();
});

it('does nothing further when the stored version already matches', function () {
	$info = plugin_routerconfigs_version();

	$GLOBALS['__stub_overrides']['get_current_page']       = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? $info['version'] : '';
	// Already-provisioned SSH host-key columns, so
	// routerconfigs_ensure_hostkey_schema()'s unconditional pre-check
	// doesn't itself issue any ALTER TABLE writes in this scenario.
	$GLOBALS['__stub_overrides']['db_column_exists']       = fn ($table, $column) => true;

	routerconfigs_check_upgrade();

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return in_array($call['fn'], ['db_execute', 'db_execute_prepared'], true);
	});

	expect($writes)->toBeEmpty();
});

it('runs every migration step and updates plugin_config when upgrading from a very old version', function () {
	$info = plugin_routerconfigs_version();

	$GLOBALS['__stub_overrides']['get_current_page']      = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared'] = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '0.1' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => in_array($column, ['ssh_fingerprint', 'ssh_hostkey_type', 'host_id'], true);
	// host_id column present with its unique index, so the upgrade's index
	// reconciliation reports success and the stored version can advance.
	$GLOBALS['__stub_overrides']['db_index_exists']         = fn ($table, $index) => true;

	routerconfigs_check_upgrade();

	$deviceTypeInserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INSERT INTO plugin_routerconfigs_devicetypes') !== false;
	});

	expect($deviceTypeInserts)->toHaveCount(16);

	// An upgrade from before 3.0 keeps the earlier transport defaults for
	// settings the install never saved.
	$pinned = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared'
		&& str_starts_with($call['sql'], 'INSERT IGNORE INTO settings')));

	expect(array_column($pinned, 'params'))->toBe([
		['routerconfigs_connecttype', 'both'],
		['routerconfigs_verify_hostkey', ''],
		['routerconfigs_telnet_fallback', 'on'],
	]);

	$finalUpdate = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($finalUpdate)->toHaveCount(1);
	expect($finalUpdate[0]['params'])->toBe([$info['version'], $info['longname'], $info['author'], $info['homepage'], 'routerconfigs']);
});

it('adds the capturecmd column before seeding the MikroTik device type on upgrade', function () {
	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '2.0' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => $column !== 'capturecmd';
	$GLOBALS['__stub_overrides']['db_index_exists']         = fn ($table, $index) => true;

	routerconfigs_check_upgrade();

	$calls = array_values($GLOBALS['__test_db_calls']);

	$alter = array_keys(array_filter($calls, fn ($call) => $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD COLUMN `capturecmd`') !== false));
	$seed  = array_keys(array_filter($calls, fn ($call) => $call['fn'] === 'db_execute_prepared' && ($call['params'][0] ?? '') === 'MikroTik RouterOS'));

	expect($alter)->toHaveCount(1);
	expect($seed)->toHaveCount(1);
	expect($alter[0])->toBeLessThan($seed[0]);
});

it('leaves an existing capturecmd column alone on upgrade', function () {
	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '2.0' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;
	$GLOBALS['__stub_overrides']['db_index_exists']         = fn ($table, $index) => true;

	routerconfigs_check_upgrade();

	$alter = array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute' && stripos($call['sql'], 'capturecmd') !== false);

	expect($alter)->toBeEmpty();
});

it('re-registers the upgrade-path hooks with a boolean enable flag, never an int', function () {
	$registered = array();

	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '0.1' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;
	$GLOBALS['__stub_overrides']['db_table_exists']         = fn ($table) => true;
	$GLOBALS['__stub_overrides']['db_index_exists']         = fn ($table, $index) => true;
	$GLOBALS['__stub_overrides']['db_update_table']         = fn ($table, $data) => true;

	// Capture the 5th argument of each re-registration. With setup.php's
	// declare(strict_types=1) and the bool-typed stub, a regressed integer
	// argument would TypeError before reaching this recorder; toBe(true) then
	// pins the value as a strict boolean as well.
	$GLOBALS['__stub_overrides']['api_plugin_register_hook'] =
		function ($plugin, $hook, $function, $file, $enable = true) use (&$registered) {
			$registered[] = array('hook' => $hook, 'enable' => $enable);

			return true;
		};

	routerconfigs_check_upgrade();

	expect(array_column($registered, 'hook'))->toBe([
		'top_header_tabs',
		'top_graph_header_tabs',
		'device_action_array',
		'device_action_prepare',
		'device_action_execute',
	]);

	foreach ($registered as $entry) {
		expect($entry['enable'])->toBe(true);
	}
});

it('migrates legacy realm users when upgrading from before version 0.2', function () {
	$GLOBALS['__stub_overrides']['get_current_page']       = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = function ($sql, $params) {
		if (stripos($sql, 'plugin_config') !== false) {
			return '0.1';
		}

		if (stripos($sql, 'plugin_realms') !== false) {
			return 5;
		}

		return '0';
	};
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = function ($sql, $params) {
		return stripos($sql, 'user_auth_realm') !== false
			? [['user_id' => 1], ['user_id' => 2]]
			: [];
	};
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;

	routerconfigs_check_upgrade();

	$realmInserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INSERT INTO user_auth_realm') !== false;
	});

	expect($realmInserts)->toHaveCount(2);
});

it('refreshes already-present tables in place via db_update_table on upgrade', function () {
	$updated = array();

	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '0.1' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	// Every table already exists, so routerconfigs_create_missing_tables()
	// skips creation and routerconfigs_upgrade_tables() takes the
	// db_update_table() refresh branch for each one.
	$GLOBALS['__stub_overrides']['db_table_exists']         = fn ($table) => true;
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;
	$GLOBALS['__stub_overrides']['db_update_table']         = function ($table, $data) use (&$updated) {
		$updated[] = $table;

		return true;
	};

	routerconfigs_check_upgrade();

	expect($updated)->toHaveCount(4);
});

it('does not advance the stored version when a required schema step fails', function () {
	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '0.1' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;
	$GLOBALS['__stub_overrides']['db_table_exists']         = fn ($table) => true;
	// A failed ALTER: db_update_table() reports false, so the stored version
	// must not advance (the upgrade is retried on the next request).
	$GLOBALS['__stub_overrides']['db_update_table']         = fn ($table, $data) => false;

	routerconfigs_check_upgrade();

	$finalUpdate = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($finalUpdate)->toBeEmpty();
});

it('adds the SSH host-key columns when they are missing and reports readiness', function () {
	$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => false;

	// db_column_exists is stubbed to always report "missing", so
	// routerconfigs_ensure_hostkey_schema() takes the ALTER branch for both
	// columns, then its own final readiness check also reports false.
	expect(routerconfigs_ensure_hostkey_schema())->toBeFalse();

	$alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD COLUMN') !== false;
	});

	expect($alters)->toHaveCount(2);
});

it('reports readiness without altering anything when the columns already exist', function () {
	$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => true;

	expect(routerconfigs_ensure_hostkey_schema())->toBeTrue();

	$alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD COLUMN') !== false;
	});

	expect($alters)->toBeEmpty();
});

describe('routerconfigs_ensure_host_id_index', function () {
	it('returns false and alters nothing when the host_id column is missing', function () {
		$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => false;

		expect(routerconfigs_ensure_host_id_index())->toBeFalse();

		$alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD UNIQUE KEY') !== false;
		});

		expect($alters)->toBeEmpty();
	});

	it('returns true without altering anything when the index already exists', function () {
		$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => true;
		$GLOBALS['__stub_overrides']['db_index_exists']  = fn ($table, $index) => true;

		expect(routerconfigs_ensure_host_id_index())->toBeTrue();

		$alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD UNIQUE KEY') !== false;
		});

		expect($alters)->toBeEmpty();
	});

	it('adds the unique index when the column exists but the index does not', function () {
		$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => true;

		// Missing on the pre-check, present on the post-ALTER verification.
		$calls = 0;
		$GLOBALS['__stub_overrides']['db_index_exists'] = function ($table, $index) use (&$calls) {
			$calls++;

			return $calls > 1;
		};

		expect(routerconfigs_ensure_host_id_index())->toBeTrue();

		$alters = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute' && stripos($call['sql'], 'ADD UNIQUE KEY') !== false;
		});

		expect($alters)->toHaveCount(1);
	});

	it('returns false when the index still does not exist after the ALTER', function () {
		$GLOBALS['__stub_overrides']['db_column_exists'] = fn ($table, $column) => true;
		$GLOBALS['__stub_overrides']['db_index_exists']  = fn ($table, $index) => false;

		expect(routerconfigs_ensure_host_id_index())->toBeFalse();
	});
});

it('does not advance the stored version when the host_id unique index cannot be enforced', function () {
	$GLOBALS['__stub_overrides']['get_current_page']        = fn () => 'plugins.php';
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) =>
		stripos($sql, 'plugin_config') !== false ? '0.1' : '0';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => [];
	$GLOBALS['__stub_overrides']['db_column_exists']        = fn ($table, $column) => true;
	$GLOBALS['__stub_overrides']['db_table_exists']         = fn ($table) => true;
	$GLOBALS['__stub_overrides']['db_update_table']         = fn ($table, $data) => true;
	// The unique index never materialises, so routerconfigs_upgrade_tables()
	// reports failure and the stored version must not advance.
	$GLOBALS['__stub_overrides']['db_index_exists']         = fn ($table, $index) => false;

	routerconfigs_check_upgrade();

	$finalUpdate = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	});

	expect($finalUpdate)->toBeEmpty();
});
