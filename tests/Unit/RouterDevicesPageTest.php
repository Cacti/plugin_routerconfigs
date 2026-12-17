<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Output of router-devices.php: the bulk-action confirmation form, the
 * per-device debug view, and the device list's connect links.
 */

require_once __DIR__ . '/../Support/PageHarness.php';

// Included at file scope so ->covers() can see the page's functions.
rc_page_include('router-devices.php', 'actions');

beforeEach(function () {
	$GLOBALS['__test_page_calls'] = [];
	$this->post                   = $_POST;
});

afterEach(function () {
	$_POST = $this->post;
});

describe('bulk-action confirmation form', function () {
	/**
	 * Render the confirmation form for one selected device.
	 *
	 * @param string $drp_action The submitted drp_action value.
	 * @param string $hostname   The selected device's stored hostname.
	 *
	 * @return string
	 */
	function rc_devices_confirm_form(string $drp_action, string $hostname): string {
		$_POST = ['chk_7' => 'on'];

		$GLOBALS['__stub_overrides']['get_request_var']         = fn ($name) => $name === 'drp_action' ? $drp_action : '';
		$GLOBALS['__stub_overrides']['get_nfilter_request_var'] = fn ($name) => $name === 'drp_action' ? $drp_action : '';
		$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) => $hostname;

		return rc_page_capture('actions_devices');
	}

	it('escapes the submitted action in the hidden drp_action field', function () {
		$html = rc_devices_confirm_form("2'><b>x</b>", 'core-sw1');

		expect($html)->toContainEscaped("2'><b>x</b>")
			->and($html)->toContain("name='drp_action' value='" . html_escape("2'><b>x</b>") . "'");
	})->covers('actions_devices');

	it('keeps a plain numeric action unchanged in the hidden field', function () {
		expect(rc_devices_confirm_form((string) RCONFIG_DEVICE_DELETE, 'core-sw1'))
			->toContain("name='drp_action' value='" . RCONFIG_DEVICE_DELETE . "'");
	})->covers('actions_devices');

	it('escapes the hostname of each selected device', function (int $action) {
		$html = rc_devices_confirm_form((string) $action, '<b>core-sw1</b>');

		expect($html)->toContainEscaped('<b>core-sw1</b>')
			->and($html)->toContain('<li>' . html_escape('<b>core-sw1</b>') . '</li>');
	})->with([
		'delete'         => [RCONFIG_DEVICE_DELETE],
		'enable'         => [RCONFIG_DEVICE_ENABLE],
		'disable'        => [RCONFIG_DEVICE_DISABLE],
		'clear host key' => [RCONFIG_DEVICE_CLEAR_SSH_HOSTKEY],
	])->covers('actions_devices');
});

describe('debug view', function () {
	beforeEach(function () {
		$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => '';
		$GLOBALS['__stub_overrides']['get_request_var']    = fn ($name) => $name === 'id' ? '3' : '';
	});

	it('renders an empty debug log for a device that has never connected', function () {
		$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = fn ($sql, $params) => [
			'id'        => 3,
			'hostname'  => 'core-sw1',
			'ipaddress' => '192.0.2.1',
			'debug'     => null,
		];

		$html = rc_page_capture('plugin_routerconfigs_view_device_debug');

		expect($html)->toContain('<textarea rows=36 cols=120></textarea>');
	})->covers('plugin_routerconfigs_view_device_debug');

	it('renders the decoded and escaped debug log', function () {
		$GLOBALS['__stub_overrides']['db_fetch_row_prepared'] = fn ($sql, $params) => [
			'id'        => 3,
			'hostname'  => 'core-sw1',
			'ipaddress' => '192.0.2.1',
			'debug'     => base64_encode('<b>login ok</b>'),
		];

		expect(rc_page_capture('plugin_routerconfigs_view_device_debug'))
			->toContainEscaped('<b>login ok</b>');
	})->covers('plugin_routerconfigs_view_device_debug');
});

describe('device list connect links', function () {
	/**
	 * Render the device list with one device row.
	 *
	 * @param array $row Column overrides for the row.
	 *
	 * @return string
	 */
	function rc_devices_list(array $row): string {
		$row += [
			'id'           => 9,
			'enabled'      => 'on',
			'ipaddress'    => '192.0.2.9',
			'tftpserver'   => '',
			'hostname'     => 'edge-rtr',
			'directory'    => 'edge',
			'account'      => 1,
			'lastchange'   => 0,
			'device'       => 0,
			'lastuser'     => '',
			'schedule'     => 1,
			'sched_type'   => 1,
			'recur_every'  => 1,
			'lasterror'    => '',
			'lastbackup'   => 0,
			'nextbackup'   => 0,
			'lastattempt'  => 0,
			'nextattempt'  => 0,
			'devicetype'   => '',
			'devicetypeid' => 0,
			'connecttype'  => 'both',
		];

		$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => match ($name) {
			'rows', 'account', 'devicetype' => '-1',
			'page'                          => '1',
			default                         => '',
		};
		$GLOBALS['__stub_overrides']['read_config_option']      = fn ($name, $force = false) => $name === 'num_rows_table' ? '30' : '';
		// Only the device list query returns the row; the filter dropdowns stay empty.
		$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => str_contains($sql, 'FROM plugin_routerconfigs_devices rc_d') ? [$row] : [];
		$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) => '1';

		return rc_page_capture('show_devices');
	}

	it('encodes the address in the SSH and Telnet links', function (string $address) {
		$html = rc_devices_list(['ipaddress' => $address]);

		expect($html)->not->toContain('ssh://' . html_escape($address))
			->not->toContain('telnet://' . html_escape($address)) // NOSONAR - asserts the page's own Telnet link
			->and($html)->toContain('href="' . html_escape('ssh://' . rawurlencode($address)) . '"')
			->and($html)->toContain('href="' . html_escape('telnet://' . rawurlencode($address)) . '"'); // NOSONAR - asserts the page's own Telnet link
	})->with([
		'markup'          => ['192.0.2.9"><b>x</b>'],
		'user part'       => ['admin@192.0.2.9'],
		'fragment marker' => ['192.0.2.9#x'],
	])->covers('show_devices');

	it('links a plain address unchanged', function () {
		expect(rc_devices_list([]))
			->toContain('href="ssh://192.0.2.9"')
			->toContain('href="telnet://192.0.2.9"');
	})->covers('show_devices');

	it('URL-encodes the address in the traceroute link', function (string $address, string $query) {
		global $config;

		// The link is drawn only when the traceroute plugin is installed.
		$base   = $config['base_path'];
		$plugin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'routerconfigs-traceroute-' . getmypid();

		if (!is_dir($plugin . '/plugins/traceroute')) {
			mkdir($plugin . '/plugins/traceroute', 0777, true);
		}

		touch($plugin . '/plugins/traceroute/tracenow.php');

		$config['base_path'] = $plugin;

		try {
			$html = rc_devices_list(['ipaddress' => $address]);
		} finally {
			$config['base_path'] = $base;

			unlink($plugin . '/plugins/traceroute/tracenow.php');
			rmdir($plugin . '/plugins/traceroute');
			rmdir($plugin . '/plugins');
			rmdir($plugin);
		}

		expect($html)->toContain('href="' . html_escape($config['url_path'] . 'plugins/traceroute/tracenow.php?ip=' . $query) . '"');
	})->with([
		'plain address'   => ['192.0.2.9', '192.0.2.9'],
		'query delimiter' => ['192.0.2.9&action=x#y', '192.0.2.9%26action%3Dx%23y'],
		'space'           => ['edge rtr', 'edge+rtr'],
	])->covers('show_devices');
});

describe('device list backup state', function () {
	/**
	 * Render the device list with one row per last backup time and return
	 * each row's Last Backup state cell.
	 *
	 * @param array<int, int> $lastbackups Last backup timestamps, 0 for never.
	 *
	 * @return array<int, string>
	 */
	function rc_devices_states(array $lastbackups): array {
		$rows = [];

		foreach ($lastbackups as $index => $lastbackup) {
			$rows[] = [
				'id'           => $index + 1,
				'enabled'      => 'on',
				'ipaddress'    => '192.0.2.9',
				'tftpserver'   => '',
				'hostname'     => 'edge-rtr',
				'directory'    => 'edge',
				'account'      => 1,
				'lastchange'   => 0,
				'device'       => 0,
				'lastuser'     => '',
				'schedule'     => 1,
				'sched_type'   => 1,
				'recur_every'  => 1,
				'lasterror'    => '',
				'lastbackup'   => $lastbackup,
				'nextbackup'   => 0,
				'lastattempt'  => 0,
				'nextattempt'  => 0,
				'devicetype'   => '',
				'devicetypeid' => 0,
				'connecttype'  => 'both',
			];
		}

		$GLOBALS['__stub_overrides']['get_request_var'] = fn ($name) => match ($name) {
			'rows', 'account', 'devicetype' => '-1',
			'page'                          => '1',
			default                         => '',
		};
		$GLOBALS['__stub_overrides']['read_config_option']      = fn ($name, $force = false) => $name === 'num_rows_table' ? '30' : '';
		$GLOBALS['__stub_overrides']['db_fetch_assoc_prepared'] = fn ($sql, $params) => str_contains($sql, 'FROM plugin_routerconfigs_devices rc_d') ? $rows : [];
		$GLOBALS['__stub_overrides']['db_fetch_cell_prepared']  = fn ($sql, $params) => '1';

		rc_page_capture('show_devices');

		// Per row (ended by form_end_row): actions, hostname, id, enabled, then
		// the backup state.
		$states = [];
		$cell   = 0;

		foreach ($GLOBALS['__test_page_calls'] as $call) {
			if ($call['fn'] === 'form_end_row') {
				$cell = 0;
			} elseif ($call['fn'] === 'form_selectable_cell' && $cell++ === 4) {
				$states[] = $call['args'][0];
			}
		}

		return $states;
	}

	it('labels every backup age with well-formed markup', function () {
		// One backup per day over the past 400 days reaches every age band
		// (today, yesterday, this week, this month, within a year), plus a
		// very old backup and a device that never backed up. This Month is
		// empty when the week began before the 1st, so expect 6 or 7 labels.
		$lastbackups = [mktime(0, 0, 0, 1, 1, 2001), 0];

		for ($day = 0; $day <= 400; $day++) {
			$lastbackups[] = time() - $day * 86400;
		}

		$states = array_values(array_unique(rc_devices_states($lastbackups)));

		expect(count($states))->toBeGreaterThanOrEqual(6);

		foreach ($states as $state) {
			$document = new DOMDocument();

			expect(@$document->loadXML('<td>' . $state . '</td>'))->toBeTrue("Malformed state label: $state");
		}
	})->covers('show_devices');
});
