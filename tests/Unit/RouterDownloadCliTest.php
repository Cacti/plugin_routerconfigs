<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * router-download.php reports bad command-line arguments through
 * routerconfigs_fail(), which prints nothing when -q/--quiet came first on
 * the command line. The script runs in a child process from a throwaway
 * Cacti root whose include/global.php loads only this suite's stubs, so it
 * exits before any device or database is touched.
 */

/**
 * Run a copy of router-download.php with the given arguments.
 *
 * @param array<int, string> $args Command-line arguments.
 *
 * @return array{output: string, status: int}
 */
function rc_download_cli(array $args): array {
	$plugin  = realpath(__DIR__ . '/../..');
	$sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'routerconfigs-download-sandbox-' . getmypid();
	$copy    = $sandbox . '/plugins/routerconfigs';

	if (!is_dir($copy)) {
		mkdir($copy, 0777, true);
		mkdir($sandbox . '/include', 0777, true);
		symlink($plugin . '/includes', $copy . '/includes');
		symlink($plugin . '/classes', $copy . '/classes');
	}

	file_put_contents($sandbox . '/include/global.php', '<?php require ' . var_export($plugin . '/tests/bootstrap-unit.php', true) . ";\n");
	copy($plugin . '/router-download.php', $copy . '/router-download.php');

	$command = escapeshellarg(PHP_BINARY) . ' -d error_reporting=-1 -d display_errors=stdout '
		. escapeshellarg($copy . '/router-download.php') . ' '
		. implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';

	$output = [];
	$status = 0;

	exec($command, $output, $status);

	return ['output' => trim(implode("\n", $output)), 'status' => $status];
}

afterAll(function () {
	$sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'routerconfigs-download-sandbox-' . getmypid();

	foreach (['plugins/routerconfigs/includes', 'plugins/routerconfigs/classes', 'plugins/routerconfigs/router-download.php', 'include/global.php'] as $file) {
		@unlink($sandbox . '/' . $file);
	}

	foreach (['plugins/routerconfigs', 'plugins', 'include', ''] as $dir) {
		@rmdir($sandbox . '/' . $dir);
	}
});

describe('router-download.php argument errors', function () {
	it('prints the error and exits with its code, without a diagnostic for $quiet', function (array $args, string $message, int $status) {
		$result = rc_download_cli($args);

		expect($result['output'])->toBe($message)
			->not->toContain('Warning')
			->not->toContain('quiet')
			->and($result['status'])->toBe($status);
	})->with([
		'unknown argument'   => [['bogus'], 'ERROR: Invalid Argument (bogus)', 1],
		'non-numeric device' => [['--devices=abc'], 'ERROR: Argument is not numeric (abc)', 2],
	]);
});

describe('router-download.php --quiet', function () {
	it('exits with the error code without printing the message', function (array $args, int $status) {
		$result = rc_download_cli($args);

		expect($result['output'])->toBe('')
			->and($result['status'])->toBe($status);
	})->with([
		'long option'  => [['--quiet', '--devices=abc'], 2],
		'short option' => [['-q', 'bogus'], 1],
	]);
});
