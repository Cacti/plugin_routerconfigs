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

namespace Cacti\Plugin\Routerconfigs;

/**
 * Model an older Cacti installation or a PHP runtime without optional functions.
 * Only the toolkit namespace sees these per-test overrides.
 *
 * @param string $name Function name.
 *
 * @return bool
 */
function function_exists(string $name): bool {
	return $GLOBALS['__stub_overrides']['toolkit_features'][$name] ?? \function_exists($name);
}

/**
 * Route a delegated process through the test's Cacti adapter.
 *
 * @param string $command Executable.
 * @param array  $args    Arguments.
 * @param array  $output  Output lines.
 * @param int    $code    Process result.
 *
 * @return bool
 */
function cacti_process_command(string $command, array $args, &$output, &$code): bool {
	if (isset($GLOBALS['__stub_overrides'][__FUNCTION__])) {
		return $GLOBALS['__stub_overrides'][__FUNCTION__]($command, $args, $output, $code);
	}

	return \cacti_process_command($command, $args, $output, $code);
}

/**
 * Simulate process creation failure or start the requested local process.
 *
 * @param array $argv        Program and arguments.
 * @param array $descriptors Stream settings.
 * @param array $pipes       Opened streams.
 *
 * @return resource|false
 */
function proc_open(array $argv, array $descriptors, &$pipes) {
	if (!empty($GLOBALS['__stub_overrides']['toolkit_launch_failed'])) {
		return false;
	}

	return \proc_open($argv, $descriptors, $pipes);
}

/**
 * Model an interrupted wait on real child streams.
 *
 * @param array      $read    Readable pipes.
 * @param array|null $write   Writable pipes.
 * @param array|null $except  Exceptional pipes.
 * @param int        $timeout Timeout in seconds.
 *
 * @return int|false
 */
function stream_select(&$read, &$write, &$except, int $timeout) {
	if (!empty($GLOBALS['__stub_overrides']['toolkit_interrupted'])) {
		return false;
	}

	return \stream_select($read, $write, $except, $timeout);
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/core_compat.php';
	require_once __DIR__ . '/../../includes/routerconfigs_enhancements.php';
});

afterEach(function () {
	unset(
		$GLOBALS['__stub_overrides']['toolkit_features'],
		$GLOBALS['__stub_overrides']['toolkit_launch_failed'],
		$GLOBALS['__stub_overrides']['toolkit_interrupted'],
		$GLOBALS['__stub_overrides'][__NAMESPACE__ . '\cacti_process_command']
	);
});

it('recognizes built-in capabilities and distinguishes optional components', function () {
	expect(routerconfigs_core_supports(' '))->toBeFalse()
		->and(routerconfigs_core_supports('class:DateTime'))->toBeTrue()
		->and(routerconfigs_core_supports('extension:json'))->toBeTrue()
		->and(routerconfigs_core_supports('csp_nonce'))->toBe(class_exists('CactiSecureHeaders'))
		->and(routerconfigs_core_supports('process_command'))->toBeTrue()
		->and(routerconfigs_core_supports('html_escape'))->toBeTrue()
		->and(routerconfigs_core_supports('cacti_sizeof'))->toBeTrue()
		->and(routerconfigs_core_supports('ssh2'))->toBe(extension_loaded('ssh2'))
		->and(routerconfigs_sql_save_ok(true))->toBeTrue();

	$saved = $GLOBALS['config'];

	try {
		$GLOBALS['config']['cacti_version'] = '1.2.30';
		expect(routerconfigs_core_supports('cacti_version'))->toBeTrue();

		unset($GLOBALS['config']['cacti_version']);
		expect(routerconfigs_core_supports('cacti_version'))->toBeFalse();
	} finally {
		$GLOBALS['config'] = $saved;
	}
});

it('respects the exit status passed back by a core process adapter', function () {
	$GLOBALS['__stub_overrides']['toolkit_features']                       = ['cacti_process_command' => true];
	$GLOBALS['__stub_overrides'][__NAMESPACE__ . '\cacti_process_command'] = static function ($command, $args, &$output, &$code) {
		$output = [$command, ...$args];
		$code   = 2;

		return true;
	};

	expect(routerconfigs_process_command('report', ['daily'], $output, $code))->toBeFalse()
		->and($output)->toBe(['report', 'daily'])
		->and($code)->toBe(2);
});

it('reports unavailable execution and retains arguments on an exec-only runtime', function () {
	$GLOBALS['__stub_overrides']['toolkit_features'] = ['cacti_process_command' => false, 'proc_open' => false, 'exec' => false];

	expect(routerconfigs_core_supports('process_command'))->toBeFalse()
		->and(routerconfigs_process_command(PHP_BINARY, [], $output, $code))->toBeFalse()
		->and($output)->toBe([])
		->and($code)->toBe(1);

	unset($GLOBALS['__stub_overrides']['toolkit_features']['exec']);

	expect(routerconfigs_process_command(PHP_BINARY, ['-r', 'echo $argv[1];', 'daily report'], $output, $code))->toBeTrue()
		->and($output)->toBe(['daily report'])
		->and($code)->toBe(0);
});

it('distinguishes a launch failure from a nonzero exit after an interrupted read', function () {
	$GLOBALS['__stub_overrides']['toolkit_features']      = ['cacti_process_command' => false];
	$GLOBALS['__stub_overrides']['toolkit_launch_failed'] = true;

	expect(routerconfigs_process_command(PHP_BINARY, [], $output, $code))->toBeFalse()
		->and($output)->toBe([])
		->and($code)->toBe(1);

	unset($GLOBALS['__stub_overrides']['toolkit_launch_failed']);
	$GLOBALS['__stub_overrides']['toolkit_interrupted'] = true;

	expect(routerconfigs_process_command(PHP_BINARY, ['-r', 'exit(3);'], $output, $code))->toBeFalse()
		->and($code)->toBe(3);
});

it('uses standalone display and pattern helpers when optional helpers are unavailable', function () {
	$GLOBALS['__stub_overrides']['toolkit_features'] = ['html_escape' => false, 'plugin_routerconfigs_regex' => false];

	expect(routerconfigs_status_pill('up', 'A & B'))->toContain('A &amp; B')
		->and(routerconfigs_compile_safe_regex('trailing\\'))->toBeNull();

	$report = RouterconfigsToolkit::checkBaseline("hostname test\ninterface LAN~1", [], ['^interface lan~1$']);

	expect($report['compliant'])->toBeFalse()
		->and($report['forbidden'][0]['line'])->toBe(2);
});

it('rejects an incomplete character class from a baseline rule', function () {
	$warning = '';
	set_error_handler(static function (int $level, string $message) use (&$warning): bool {
		$warning = $message;

		return str_starts_with($message, 'preg_match(): Compilation failed');
	}, E_WARNING);

	try {
		$pattern = routerconfigs_compile_safe_regex('[');
	} finally {
		restore_error_handler();
	}

	expect($pattern)->toBeNull()
		->and($warning)->toContain('Compilation failed');
});

it('reports a pattern compilation failure when the regex engine exhausts its budget', function () {
	$limit = ini_get('pcre.backtrack_limit');

	try {
		ini_set('pcre.backtrack_limit', '0');
		$result = routerconfigs_compile_safe_regex('~');
		$error  = preg_last_error();
	} finally {
		ini_set('pcre.backtrack_limit', $limit);
	}

	expect($result)->toBeNull()
		->and($error)->toBe(PREG_BACKTRACK_LIMIT_ERROR);
});

it('keeps equal-time backups in input order across timestamp formats', function () {
	$first  = ['id' => 3, 'timestamp' => 100, 'name' => 'first'];
	$second = ['id' => 3, 'time' => 100, 'name' => 'second'];
	$latest = ['id' => 4, 'btime' => 200];

	expect(routerconfigs_backup_retention_plan([$first, null, $latest, $second], 2, 1, 100000))
		->toBe(['keep' => [$latest, $first], 'prune' => [$second]]);
});
