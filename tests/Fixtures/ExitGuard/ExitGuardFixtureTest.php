<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Run only by tests/Integration/ExitGuardTest.php, in a child Pest process.
 * It lives outside the suite's directories so a normal run never loads it.
 * RC_EXIT_GUARD_FIXTURE picks where the code exits: 'file', 'dataset',
 * 'test', 'before-all', or nowhere for any other value.
 */

$where = (string) getenv('RC_EXIT_GUARD_FIXTURE');

if ($where === 'file') {
	exit(0);
}

beforeAll(function () use ($where) {
	if ($where === 'before-all') {
		exit(0);
	}
});

it('passes before the exit', function () {
	expect(true)->toBeTrue();
});

it('calls exit', function () use ($where) {
	if ($where === 'test') {
		exit(0);
	}

	expect(true)->toBeTrue();
});

it('passes after the exit', function (int $value) {
	expect($value)->toBe(1);
})->with(function () use ($where) {
	if ($where === 'dataset') {
		exit(0);
	}

	return [1];
});
