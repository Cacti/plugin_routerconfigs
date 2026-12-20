<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Code under test that calls exit ends the whole Pest process. Without a
 * guard that process ends with status 0 and no summary, so CI would pass a
 * run that skipped every later test. tests/Support/ExitGuard.php turns such
 * an exit into a failed run. This runs a small fixture suite in a child Pest
 * process and checks its status and output.
 */

/**
 * Run the exit-guard fixture in a child Pest process.
 *
 * @param string $where Where the fixture exits: 'file', 'dataset', 'test',
 *                      'before-all' or 'none'.
 *
 * @param array  $options Extra Pest command-line options.
 *
 * @return array{output: string, status: int}
 */
function rc_exit_guard_run(string $where, array $options = []): array {
	$plugin = realpath(__DIR__ . '/../..');
	$cacti  = dirname($plugin, 2);

	// Run the Pest that runs this test: CI uses a separate harness, not
	// Cacti's own vendor tree.
	$pest = realpath($_SERVER['argv'][0] ?? '');

	if ($pest === false || basename($pest) !== 'pest') {
		$pest = $cacti . '/include/vendor/bin/pest';
	}

	$command = 'cd ' . escapeshellarg($cacti) . ' && RC_EXIT_GUARD_FIXTURE=' . escapeshellarg($where) . ' '
		. escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off '
		. escapeshellarg($pest)
		. ' --colors=never --do-not-cache-result --configuration=' . escapeshellarg($plugin . '/phpunit.xml') . ' '
		. implode('', array_map(fn ($option) => escapeshellarg($option) . ' ', $options))
		. escapeshellarg($plugin . '/tests/Fixtures/ExitGuard/ExitGuardFixtureTest.php') . ' 2>&1';

	$output = [];
	$status = 0;

	exec($command, $output, $status);

	return ['output' => implode("\n", $output), 'status' => $status];
}

it('fails the run when a test calls exit', function () {
	$result = rc_exit_guard_run('test');

	expect($result['status'])->toBe(1, $result['output'])
		->and($result['output'])->toContain('the test run ended early, during')
		->toContain('calls exit')
		->not->toContain('Tests:');
});

it('fails the run when a beforeAll hook calls exit', function () {
	$result = rc_exit_guard_run('before-all');

	expect($result['status'])->toBe(1, $result['output'])
		->and($result['output'])->toContain('ended early, during the test run, outside any test');
});

it('fails the run when loading the test files calls exit', function (string $where) {
	$result = rc_exit_guard_run($where);

	expect($result['status'])->toBe(1, $result['output'])
		->and($result['output'])->toContain('ended early, during loading the test files');
})->with([
	'file scope' => ['file'],
	'dataset'    => ['dataset'],
]);

it('leaves --list-tests alone', function () {
	$result = rc_exit_guard_run('none', ['--list-tests']);

	expect($result['status'])->toBe(0, $result['output'])
		->and($result['output'])->toContain('calls_exit')
		->not->toContain('ended early');
});

// Pest's --dirty and --changed end the run normally while the test files
// load when nothing changed; that needs a Cacti git checkout to reproduce.
it('is not installed for runs that may end while loading the test files', function (array $argv, bool $skipped) {
	expect(RouterconfigsExitGuard::skipped($argv))->toBe($skipped);
})->with([
	'plain run'             => [['pest', '--configuration=phpunit.xml'], false],
	'--list-tests'          => [['pest', '--list-tests'], false],
	'--dirty'               => [['pest', '--dirty'], true],
	'--changed'             => [['pest', '--changed'], true],
	'--changed=develop'     => [['pest', '--changed=develop'], true],
	'--warm-coverage-cache' => [['pest', '--warm-coverage-cache'], true],
]);

it('leaves a run without an exit alone', function () {
	$result = rc_exit_guard_run('none');

	expect($result['status'])->toBe(0, $result['output'])
		->and($result['output'])->toContain('Tests:    3 passed')
		->not->toContain('ended early');
});
