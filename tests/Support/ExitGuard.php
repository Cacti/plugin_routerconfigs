<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Fail the run when code under test calls exit.
 *
 * Many plugin functions end with header() and exit. Called in the Pest
 * process, exit ends that process at once: no later test runs, no summary
 * is printed, and the status is whatever exit was given, usually 0, so CI
 * would pass. Code that exits must run in a child process instead (see
 * tests/Unit/RouterDevicesSaveAddressTest.php).
 *
 * Loaded by tests/bootstrap-unit.php, before PHPUnit seals its event
 * facade. The guard is armed from then until PHPUnit has loaded the test
 * files (its TestSuite\Loaded event), so an exit at file scope, in a
 * describe() body or in a dataset is caught, and again while the tests run
 * (between ExecutionStarted and ExecutionFinished). Commands that exit
 * after loading the tests without running them, such as --list-tests, are
 * left alone, and the guard is not installed for options that can end the
 * run normally before loading finishes (see skipped()). A shutdown
 * function that finds it armed says where the run stopped and exits with
 * status 1.
 */

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;
use PHPUnit\TextUI\Application;

/**
 * The state the shutdown check reads.
 */
final class RouterconfigsExitGuard {
	/** Where the run is while armed ('' when disarmed). */
	public static string $phase = '';

	/** The test being run, or '' between tests. */
	public static string $test = '';

	/**
	 * Whether the command line asks for a run that may end normally before
	 * the test files finish loading: --warm-coverage-cache exits before
	 * loading them, and Pest's --dirty and --changed stop loading them when
	 * no test file has changed.
	 *
	 * @param array<int, string> $argv The command-line arguments.
	 *
	 * @return bool
	 */
	public static function skipped(array $argv): bool {
		foreach ($argv as $arg) {
			if ($arg === '--warm-coverage-cache' || $arg === '--dirty' || str_starts_with($arg, '--changed')) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register the event subscribers and the shutdown check.
	 *
	 * @return void
	 */
	public static function install(): void {
		self::$phase = 'loading the test files';

		Facade::instance()->registerSubscribers(
			new class () implements LoadedSubscriber {
				public function notify(Loaded $event): void {
					RouterconfigsExitGuard::$phase = '';
				}
			},
			new class () implements ExecutionStartedSubscriber {
				public function notify(ExecutionStarted $event): void {
					RouterconfigsExitGuard::$phase = 'the test run, outside any test (a beforeAll or afterAll hook)';
				}
			},
			new class () implements ExecutionFinishedSubscriber {
				public function notify(ExecutionFinished $event): void {
					RouterconfigsExitGuard::$phase = '';
				}
			},
			new class () implements PreparationStartedSubscriber {
				public function notify(PreparationStarted $event): void {
					$test = $event->test();

					RouterconfigsExitGuard::$test = $test instanceof TestMethod
						? $test->testDox()->prettifiedClassName() . ' > ' . $test->testDox()->prettifiedMethodName()
						: $test->id();
				}
			},
			new class () implements FinishedSubscriber {
				public function notify(Finished $event): void {
					RouterconfigsExitGuard::$test = '';
				}
			},
		);

		register_shutdown_function([self::class, 'check']);
	}

	/**
	 * Shutdown function: exit with status 1 if the run ended early.
	 *
	 * @return void
	 */
	public static function check(): void {
		if (self::$phase === '') {
			return;
		}

		$where = self::$test !== '' ? self::$test : self::$phase;

		fwrite(STDERR, PHP_EOL . 'FAILED: the test run ended early, during ' . $where . PHP_EOL
			. 'Something called exit (or the run crashed) there, and no later test ran. Run code that exits in a child process.' . PHP_EOL);

		// exit() in a shutdown function replaces the status the script exited with.
		exit(1);
	}
}

/*
 * Only the PHPUnit process is guarded. Child processes that load the
 * bootstrap (see tests/Unit/RouterDownloadCliTest.php) have the event facade
 * loaded by the autoloader but are not a test run, and their exit status is
 * what their tests assert on.
 */
if (class_exists(Application::class, false) && !RouterconfigsExitGuard::skipped($_SERVER['argv'] ?? [])) {
	RouterconfigsExitGuard::install();
}
