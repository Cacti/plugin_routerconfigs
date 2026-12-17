<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Loads one of the plugin's web pages (router-*.php) into the test process
 * so its functions can be called directly.
 *
 * A page chdir()s two levels up and requires ./include/auth.php before its
 * dispatcher runs. rc_page_include() runs that from a throwaway directory
 * whose include/auth.php is empty, so no Cacti session or database is
 * touched, and sends the dispatcher down a branch that only prints.
 *
 * The Cacti HTML helpers a page calls are stubbed below. Each one records
 * its call in $GLOBALS['__test_page_calls'] and prints a minimal stand-in,
 * so a test can assert both what was printed and which helpers ran.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../setup.php';

if (!defined('MAX_DISPLAY_PAGES')) {
	define('MAX_DISPLAY_PAGES', 21);
}

$GLOBALS['__test_page_calls'] = [];

/**
 * Record a call to a stubbed Cacti HTML helper.
 *
 * @param string $name The helper's name.
 * @param array  $args The arguments it was called with.
 *
 * @return void
 */
function rc_page_record(string $name, array $args): void {
	$GLOBALS['__test_page_calls'][] = ['fn' => $name, 'args' => $args];
}

/**
 * Names of the stubbed helpers called since the last reset, in order.
 *
 * @return array<int, string>
 */
function rc_page_called(): array {
	return array_column($GLOBALS['__test_page_calls'], 'fn');
}

/**
 * Include a plugin page once, discarding what its dispatcher prints.
 *
 * @param string $page   The page's file name, e.g. 'router-devices.php'.
 * @param string $action The dispatcher action to take on inclusion; pick one
 *                       that prints and returns rather than redirecting.
 *
 * @return void
 */
function rc_page_include(string $page, string $action): void {
	global $config;

	static $loaded = [];

	if (isset($loaded[$page])) {
		return;
	}

	$loaded[$page] = true;

	$sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'routerconfigs-page-sandbox';

	if (!is_dir($sandbox . '/plugins/routerconfigs')) {
		mkdir($sandbox . '/plugins/routerconfigs', 0777, true);
	}

	if (!is_dir($sandbox . '/include')) {
		mkdir($sandbox . '/include', 0777, true);
	}

	file_put_contents($sandbox . '/include/auth.php', "<?php\n");
	file_put_contents($config['library_path'] . '/poller.php', "<?php\n");

	$overrides = $GLOBALS['__stub_overrides'];
	$cwd       = getcwd();

	$request = $overrides['get_request_var'] ?? fn ($name) => '';

	// Any other request value the caller stubbed keeps its stubbed value.
	$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => $name === 'action' ? $action : $request($name);

	chdir($sandbox . '/plugins/routerconfigs');

	// The pages redirect and exit on a state-changing action unless it is a
	// POST, so include them as one.
	$method                    = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';

	ob_start();

	try {
		require_once __DIR__ . '/../../' . $page;
	} finally {
		ob_end_clean();
		chdir($cwd);

		if ($method === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}

		$GLOBALS['__stub_overrides'] = $overrides;
		$GLOBALS['__test_page_calls'] = [];
	}
}

/**
 * Run a callable and return everything it printed.
 *
 * @param callable $fn The code to run.
 *
 * @return string
 */
function rc_page_capture(callable $fn): string {
	ob_start();

	try {
		$fn();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

/*
 * "Is escaped": the raw marker never reaches the page, and its
 * html_escape()d form does.
 */
// Child processes that load this file to run a page have no Pest.
if (function_exists('expect')) {
	expect()->extend('toContainEscaped', function (string $marker) {
		expect($this->value)
			->not->toContain($marker)
			->toContain(html_escape($marker));

		return $this;
	});
}

// Helpers whose output no test inspects: record the call only.
if (!function_exists('set_default_action')) {
	function set_default_action(...$args) {
		rc_page_record('set_default_action', $args);
	}
}

if (!function_exists('set_request_var')) {
	function set_request_var(...$args) {
		rc_page_record('set_request_var', $args);
	}
}

if (!function_exists('input_validate_input_number')) {
	function input_validate_input_number(...$args) {
		rc_page_record('input_validate_input_number', $args);
	}
}

if (!function_exists('top_header')) {
	function top_header(...$args) {
		rc_page_record('top_header', $args);
	}
}

if (!function_exists('general_header')) {
	function general_header(...$args) {
		rc_page_record('general_header', $args);
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer(...$args) {
		rc_page_record('bottom_footer', $args);
	}
}

if (!function_exists('html_start_box')) {
	function html_start_box(...$args) {
		rc_page_record('html_start_box', $args);
	}
}

if (!function_exists('html_end_box')) {
	function html_end_box(...$args) {
		rc_page_record('html_end_box', $args);
	}
}

if (!function_exists('html_header_checkbox')) {
	function html_header_checkbox(...$args) {
		rc_page_record('html_header_checkbox', $args);
	}
}

if (!function_exists('html_header_sort_checkbox')) {
	function html_header_sort_checkbox(...$args) {
		rc_page_record('html_header_sort_checkbox', $args);
	}
}

if (!function_exists('form_alternate_row')) {
	function form_alternate_row(...$args) {
		rc_page_record('form_alternate_row', $args);
	}
}

if (!function_exists('form_end_row')) {
	function form_end_row(...$args) {
		rc_page_record('form_end_row', $args);
	}
}

if (!function_exists('form_checkbox_cell')) {
	function form_checkbox_cell(...$args) {
		rc_page_record('form_checkbox_cell', $args);
	}
}

if (!function_exists('draw_actions_dropdown')) {
	function draw_actions_dropdown(...$args) {
		rc_page_record('draw_actions_dropdown', $args);
	}
}

if (!function_exists('validate_store_request_vars')) {
	function validate_store_request_vars(...$args) {
		rc_page_record('validate_store_request_vars', $args);
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return (bool) routerconfigs_test_stub('isset_request_var', [$name], false);
	}
}

if (!function_exists('form_start')) {
	function form_start($action, $id = '') {
		rc_page_record('form_start', func_get_args());

		print "<form action='" . html_escape($action) . "'>";
	}
}

if (!function_exists('form_end')) {
	function form_end($ajax = true) {
		rc_page_record('form_end', func_get_args());

		print '</form>';
	}
}

if (!function_exists('form_selectable_cell')) {
	function form_selectable_cell($contents, $id, $width = '', $style_or_class = '', $title = '') {
		rc_page_record('form_selectable_cell', func_get_args());

		print '<td>' . $contents . '</td>';
	}
}

if (!function_exists('html_nav_bar')) {
	function html_nav_bar(...$args) {
		rc_page_record('html_nav_bar', $args);

		return '';
	}
}

if (!function_exists('get_order_string')) {
	function get_order_string() {
		return 'ORDER BY hostname ASC';
	}
}

if (!function_exists('filter_value')) {
	function filter_value($value, $filter, $href = '', $title = '', $post = false) {
		return html_escape((string) $value);
	}
}

if (!function_exists('html_escape_request_var')) {
	function html_escape_request_var($name) {
		return html_escape((string) get_request_var($name));
	}
}

if (!function_exists('isempty_request_var')) {
	function isempty_request_var($name) {
		return empty(get_request_var($name));
	}
}
