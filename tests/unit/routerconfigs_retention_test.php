<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the "keep inactive device backups" retention filter in
 * plugin_routerconfigs_retention() (issue #116).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	$GLOBALS['__stub_overrides'] = array();
	$GLOBALS['__test_db_calls']  = array();
});

/**
 * Drive plugin_routerconfigs_retention() with a given keep-inactive setting
 * and return the SELECT SQL it issued plus the DELETE calls it recorded.
 *
 * @param string $keep_inactive The 'routerconfigs_retention_keep_inactive' value.
 *
 * @return array
 */
function rc_retention_capture($keep_inactive) {
	$dir  = sys_get_temp_dir();
	$file = 'routerconfigs-retention-' . uniqid() . '.cfg';
	touch($dir . '/' . $file);

	$captured = '';

	$GLOBALS['__stub_overrides']['read_config_option'] = function ($name, $force = false) use ($dir, $keep_inactive) {
		if ($name === 'routerconfigs_backup_path' || $name === 'routerconfigs_archive_path') {
			return $dir;
		}

		if ($name === 'routerconfigs_retention') {
			return 30;
		}

		if ($name === 'routerconfigs_retention_keep_inactive') {
			return $keep_inactive;
		}

		return '';
	};

	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = function ($sql, $params) use (&$captured, $dir, $file) {
		if (str_contains($sql, 'GROUP BY')) {
			return [];
		}

		$captured = $sql;

		return [['id' => 7, 'directory' => $dir, 'filename' => $file]];
	};

	plugin_routerconfigs_retention();

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared'
			&& stripos($call['sql'], 'DELETE FROM plugin_routerconfigs_backups') !== false;
	}));

	return ['select' => $captured, 'deletes' => $deletes];
}

it('scopes the retention query to enabled devices when keep-inactive is on', function () {
	$result = rc_retention_capture('on');

	expect($result['select'])->toContain('device IN');
	expect($result['deletes'])->toHaveCount(1);
	expect($result['deletes'][0]['sql'])->toContain('WHERE id IN');
	expect($result['deletes'][0]['params'])->toBe([7]);
});

it('purges all aged-out backups when keep-inactive is off', function () {
	$result = rc_retention_capture('');

	expect($result['select'])->not->toContain('device IN');
	expect($result['deletes'])->toHaveCount(1);
	expect($result['deletes'][0]['params'])->toBe([7]);
});

it('keeps a file outside the archive directory but still drops its row', function () {
	$archive = sys_get_temp_dir() . '/rc-retention-archive-' . uniqid();
	$outside = sys_get_temp_dir() . '/rc-retention-outside-' . uniqid();
	mkdir($archive);
	mkdir($outside);
	touch($outside . '/victim.cfg');

	$GLOBALS['__stub_overrides']['read_config_option'] = function ($name, $force = false) use ($archive) {
		return match ($name) {
			'routerconfigs_backup_path', 'routerconfigs_archive_path' => $archive,
			'routerconfigs_retention' => 30,
			default => '',
		};
	};

	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => str_contains($sql, 'GROUP BY') ? [] : [
		['id' => 9, 'directory' => $outside, 'filename' => 'victim.cfg'],
	];

	plugin_routerconfigs_retention();

	expect(file_exists($outside . '/victim.cfg'))->toBeTrue();

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared'
		&& stripos($call['sql'], 'DELETE FROM plugin_routerconfigs_backups') !== false));

	expect($deletes[0]['params'])->toBe([9]);

	unlink($outside . '/victim.cfg');
	rmdir($outside);
	rmdir($archive);
});

it('removes a file that several backups share with the last of them only', function ($repeated, bool $first, bool $last) {
	$archive = sys_get_temp_dir() . '/rc-retention-shared-' . uniqid();
	mkdir($archive);
	touch($archive . '/Switch');

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => match ($name) {
		'routerconfigs_backup_path', 'routerconfigs_archive_path' => $archive,
		'routerconfigs_retention' => 30,
		default => '',
	};

	$expired = [['id' => 1, 'directory' => $archive, 'filename' => 'Switch']];

	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = function ($sql, $params) use (&$expired, $repeated, $archive) {
		if (!str_contains($sql, 'GROUP BY')) {
			return $expired;
		}

		return $repeated === false ? false : [['directory' => $archive, 'filename' => 'Switch', 'total' => $repeated]];
	};

	plugin_routerconfigs_retention();
	clearstatcache();
	expect(file_exists($archive . '/Switch'))->toBe($first);

	$expired[] = ['id' => 2, 'directory' => $archive, 'filename' => 'Switch'];

	plugin_routerconfigs_retention();
	clearstatcache();
	expect(file_exists($archive . '/Switch'))->toBe($last);

	array_map(unlink(...), glob($archive . '/*') ?: []);
	rmdir($archive);
})->with([
	'two rows share it'       => [2, true, false],
	'a third row is kept'     => [3, true, true],
	'the count is unreadable' => [false, true, true],
]);

it('returns without touching backups when the backup or archive path is unusable', function (string $backup, string $archive) {
	$GLOBALS['__stub_overrides']['read_config_option'] = function ($name, $force = false) use ($backup, $archive) {
		return match ($name) {
			'routerconfigs_backup_path'  => $backup,
			'routerconfigs_archive_path' => $archive,
			default => '',
		};
	};

	// Returning, rather than exiting, lets the caller release the run lock.
	plugin_routerconfigs_retention();

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['fn'], 'db_')))->toBeEmpty();
})->with([
	'no backup path'     => ['', '/tmp'],
	'relative archive'   => ['/tmp', 'archive'],
	'missing archive'    => ['/tmp', '/nonexistent-routerconfigs-archive'],
]);