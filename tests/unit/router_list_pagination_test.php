<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Every list page turns its 'page' request value into a LIMIT offset. A page
 * below 1 (page=0 in the URL, or a stale session value) must show the first
 * page instead of building a negative offset, which MySQL and MariaDB reject.
 *
 * router-backups.php and router-devices.php both define show_devices(), so
 * the Backups list runs in a child process.
 */

require_once __DIR__ . '/../Support/PageHarness.php';
require_once __DIR__ . '/../../includes/database.php';

// Included at file scope so ->covers() can see the pages' functions.
rc_page_include('router-accounts.php', 'actions');
rc_page_include('router-devtypes.php', 'actions');
rc_page_include('router-devices.php', 'actions');

/**
 * Stub the request and database helpers a list page calls, and record the
 * queries it runs.
 *
 * @param string $page The submitted 'page' value.
 * @param string $rows The submitted 'rows' value; -1 means the default.
 *
 * @return array<int, string> Filled with each query's SQL as the page runs.
 */
function &rc_list_stubs(string $page, string $rows = '-1'): array {
	$queries = [];

	$GLOBALS['__test_page_calls'] = [];

	$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => match ($name) {
		'page'                            => $page,
		'rows'                            => $rows,
		'account', 'devicetype', 'device' => '-1',
		default                                 => '',
	};
	$GLOBALS['__stub_overrides']['get_filter_request_var'] = fn ($name) => $name === 'page' ? $page : '';
	$GLOBALS['__stub_overrides']['isset_request_var']      = fn ($name) => $name === 'page';
	$GLOBALS['__stub_overrides']['read_config_option']     = fn ($name, $force = false) => $name === 'num_rows_table' ? '30' : '';
	$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = function ($sql, $params) use (&$queries) {
		$queries[] = $sql;

		return [];
	};
	$GLOBALS['__stub_overrides']['db_fetch_cell_prepared'] = fn ($sql, $params) => '0';

	return $queries;
}

/**
 * The page number each html_nav_bar() call was given.
 *
 * @return array<int, mixed>
 */
function rc_list_nav_pages(): array {
	$pages = [];

	foreach ($GLOBALS['__test_page_calls'] as $call) {
		if ($call['fn'] === 'html_nav_bar') {
			$pages[] = $call['args'][2];
		}
	}

	return $pages;
}

/**
 * The LIMIT clauses in the given queries, with whitespace collapsed.
 *
 * @param array<int, string> $queries Query SQL.
 *
 * @return array<int, string>
 */
function rc_list_limits(array $queries): array {
	$limits = [];

	foreach ($queries as $sql) {
		if (preg_match('/LIMIT\s+(-?\d+)\s*,\s*(-?\d+)/', $sql, $match)) {
			$limits[] = 'LIMIT ' . $match[1] . ', ' . $match[2];
		}
	}

	return $limits;
}

describe('list pages below page 1', function () {
	it('shows the first page', function (string $function, string $page) {
		$queries = &rc_list_stubs($page);

		rc_page_capture($function);

		expect(rc_list_limits($queries))->toBe(['LIMIT 0, 30'])
			->and(rc_list_nav_pages())->toEqual([1]);
	})->with([
		'Accounts'     => ['show_accounts'],
		'Device Types' => ['show_devicetypes'],
		'Devices'      => ['show_devices'],
	])->with([
		'page=0'  => ['0'],
		'page=-2' => ['-2'],
	])->covers('show_accounts', 'show_devicetypes', 'show_devices');

	it('keeps a later page', function (string $function) {
		$queries = &rc_list_stubs('3');

		rc_page_capture($function);

		expect(rc_list_limits($queries))->toBe(['LIMIT 60, 30'])
			->and(rc_list_nav_pages())->toEqual([3]);
	})->with([
		'Accounts'     => ['show_accounts'],
		'Device Types' => ['show_devicetypes'],
		'Devices'      => ['show_devices'],
	])->covers('show_accounts', 'show_devicetypes', 'show_devices');

	it('uses the default row count for a row count below 1', function (string $rows) {
		$queries = &rc_list_stubs('1', $rows);

		rc_page_capture('show_devices');

		expect(rc_list_limits($queries))->toBe(['LIMIT 0, 30']);
	})->with([
		'rows=0'  => ['0'],
		'rows=-5' => ['-5'],
	])->covers('show_devices');

	it('shows the first page of Backups', function (string $page, string $limit, int $nav, string $rows = '-1') {
		$plugin = realpath(__DIR__ . '/../..');
		$script = tempnam(sys_get_temp_dir(), 'rc-backups-');

		file_put_contents($script, '<?php
require ' . var_export($plugin . '/tests/bootstrap-unit.php', true) . ';
require ' . var_export($plugin . '/tests/Support/PageHarness.php', true) . ';

if (!function_exists("html_header_sort")) {
	function html_header_sort(...$args) {
	}
}

$page    = ' . var_export($page, true) . ';
$queries = [];

$rows    = ' . var_export($rows, true) . ';

$GLOBALS["__stub_overrides"]["get_request_var"]         = fn ($name) => match ($name) {
	"page"   => $page,
	"rows"   => $rows,
	"device" => "-1",
	default  => "",
};
$GLOBALS["__stub_overrides"]["get_filter_request_var"]  = fn ($name) => $name === "page" ? $page : "";
$GLOBALS["__stub_overrides"]["read_config_option"]      = fn ($name, $force = false) => $name === "num_rows_table" ? "30" : "";
$GLOBALS["__stub_overrides"]["db_fetch_cell_prepared"]  = fn ($sql, $params) => "0";
$GLOBALS["__stub_overrides"]["db_fetch_assoc_prepared"] = function ($sql, $params) use (&$queries) {
	$queries[] = $sql;

	return [];
};

// The dispatcher draws the list once on inclusion; only the second run counts.
rc_page_include("router-backups.php", "");

$queries                      = [];
$GLOBALS["__test_page_calls"] = [];

rc_page_capture("show_devices");

$limits = [];

foreach ($queries as $sql) {
	if (preg_match("/LIMIT\\s+(-?\\d+)\\s*,\\s*(-?\\d+)/", $sql, $match)) {
		$limits[] = "LIMIT " . $match[1] . ", " . $match[2];
	}
}

$nav = [];

foreach ($GLOBALS["__test_page_calls"] as $call) {
	if ($call["fn"] === "html_nav_bar") {
		$nav[] = $call["args"][2];
	}
}

print json_encode(["limits" => $limits, "nav" => $nav]);
');

		$output = [];

		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output);
		unlink($script);

		$result = json_decode(implode("\n", $output), true);

		expect($result)->toBeArray(implode("\n", $output))
			->and($result['limits'])->toBe([$limit])
			->and($result['nav'])->toEqual([$nav]);
	})->with([
		'page=0'  => ['0', 'LIMIT 0, 30', 1],
		'page=-2' => ['-2', 'LIMIT 0, 30', 1],
		'page=3'  => ['3', 'LIMIT 60, 30', 3],
		'rows=0'  => ['1', 'LIMIT 0, 30', 1, '0'],
		'rows=-5' => ['1', 'LIMIT 0, 30', 1, '-5'],
	]);
});
