<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Output of router-devtypes.php's Device Types list.
 */

require_once __DIR__ . '/../Support/PageHarness.php';
require_once __DIR__ . '/../../includes/database.php';

// Included at file scope so ->covers() can see the page's functions.
rc_page_include('router-devtypes.php', 'actions');

describe('device types list', function () {
	beforeEach(function () {
		$GLOBALS['__test_page_calls'] = [];
		$this->queries                = [];

		$queries = &$this->queries;

		$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => match ($name) {
			'page'    => '1',
			'account' => '3',
			default   => '',
		};
		$GLOBALS['__stub_overrides']['isset_request_var']       = fn ($name) => $name === 'account';
		$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = function ($sql, $params) use (&$queries) {
			$queries[] = $sql;

			return [];
		};
		$GLOBALS['__stub_overrides']['db_fetch_cell_prepared'] = function ($sql, $params) use (&$queries) {
			$queries[] = $sql;

			return '0';
		};
	});

	it('counts device types without filtering on a column the table lacks', function () {
		rc_page_capture('show_devicetypes');

		$columns = array_column(routerconfigs_devicetypes_table_data()['columns'], 'name');

		expect($columns)->not->toContain('account')
			->and($this->queries)->not->toBeEmpty()
			->and($this->queries)->each->not->toMatch('/\baccount\b/');
	})->covers('show_devicetypes');

	it('closes the list form it opens', function () {
		$html = rc_page_capture('show_devicetypes');

		expect(rc_page_called())->toContain('form_start', 'form_end')
			->and($html)->toEndWith('</form>');
	})->covers('show_devicetypes');
});
