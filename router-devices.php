<?php

declare(strict_types = 1);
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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

chdir('../../');

require('./include/auth.php');
require_once($config['library_path'] . '/poller.php');
require_once(__DIR__ . '/includes/functions.php');

set_default_action();

set_request_var('tab', 'devices');

switch (get_request_var('action')) {
	case 'viewdebug':
		plugin_routerconfigs_view_device_debug();

		break;
	case 'viewconfig':
		view_device_config();

		break;
	case 'actions':
	case 'save':
		// State-changing actions are only accepted over POST, where Cacti's
		// CSRF check applies.
		if (!plugin_routerconfigs_is_post()) {
			header('Location: router-devices.php?header=false');
			exit;
		}

		if (get_request_var('action') == 'actions') {
			actions_devices();
		} else {
			save_devices();
		}

		break;
	case 'edit':
		if (read_config_option('routerconfigs_presentation') == 'console') {
			top_header();
		} else {
			general_header();
		}

		display_tabs();
		edit_devices();

		bottom_footer();

		break;
	default:
		if (read_config_option('routerconfigs_presentation') == 'console') {
			top_header();
		} else {
			general_header();
		}

		display_tabs();
		show_devices();

		bottom_footer();

		break;
}

/**
 * Displays the raw, base64-decoded debug log captured for a device's
 * last connection attempt. Invoked from this file's dispatcher when the
 * request's 'action' is 'viewdebug'.
 *
 * @return void Redirects back to the list if the device isn't found;
 *              otherwise outputs the debug log HTML directly.
 */
function plugin_routerconfigs_view_device_debug() {
	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$device = [];

	if (!isempty_request_var('id')) {
		$device = db_fetch_row_prepared('SELECT *
			FROM plugin_routerconfigs_devices
			WHERE id = ?',
			[get_request_var('id')]);
	}

	if (isset($device['id'])) {
		if (read_config_option('routerconfigs_presentation') == 'console') {
			top_header();
		} else {
			general_header();
		}

		display_tabs();

		html_start_box('', '100%', false, 4, 'center', '');

		form_alternate_row();
		print '<td><h2>' . __('Debug for %s (%s)<br><br>', html_escape($device['hostname']), html_escape($device['ipaddress']), 'routerconfigs');
		print '</h2><textarea rows=36 cols=120>';
		// debug is NULL until the device's first connection attempt.
		print html_escape(base64_decode((string) ($device['debug'] ?? ''), true));
		print '</textarea></td></tr>';

		html_end_box(false);
	} else {
		header('Location: router-devices.php?header=false');
		exit;
	}
}

/**
 * Displays the most recent stored backup configuration file for a
 * device. Invoked from this file's dispatcher when the request's
 * 'action' is 'viewconfig'.
 *
 * @return void Outputs the backup file content via
 *              plugin_routerconfigs_view_device_config().
 */
function view_device_config() {
	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$device = [];
	plugin_routerconfigs_view_device_config(0, get_request_var('id'), 'router-devices.php');
}

/**
 * Builds the "No Change" sentinel value used by the bulk device-edit
 * confirmation form so that leaving a field alone is distinguishable from
 * selecting an empty value (e.g. Disabled, or the Inherit connection type).
 *
 * @return string The sentinel value.
 */
function plugin_routerconfigs_bulk_nochange(): string {
	return '__nochange__';
}

/**
 * Loads an id => name option list for a bulk-edit dropdown from a simple
 * two-column SQL query. Used for the Account and Device Type selectors.
 *
 * @param string $sql The SQL returning id and name columns.
 *
 * @return array<int|string, string> The id => name option map.
 */
function plugin_routerconfigs_bulk_options_sql(string $sql): array {
	$options = [];

	foreach (db_fetch_assoc_prepared($sql, []) as $r) {
		$options[$r['id']] = $r['name'];
	}

	return $options;
}

/**
 * Renders one row of the bulk device-edit confirmation form: a labelled
 * dropdown whose first option is "No Change" (the sentinel) followed by
 * the supplied value => label options.
 *
 * @param string $label   The field label.
 * @param string $name    The POSTed field name (bulk_*).
 * @param array  $options The value => label options to offer.
 *
 * @return void Outputs an HTML table row directly.
 */
function plugin_routerconfigs_bulk_edit_row(string $label, string $name, array $options): void {
	$nochange = plugin_routerconfigs_bulk_nochange();

	print "<tr class='even'><td class='nowrap' style='padding-left:10px;width:25%;'>" . html_escape($label) . "</td><td>";
	print "<select name='" . html_escape($name) . "' id='" . html_escape($name) . "'>";
	print "<option value='" . html_escape($nochange) . "' selected>" . __esc('No Change', 'routerconfigs') . '</option>';

	foreach ($options as $value => $text) {
		print "<option value='" . html_escape((string) $value) . "'>" . html_escape((string) $text) . '</option>';
	}

	print '</select></td></tr>';
}

/**
 * Reads the bulk device-edit confirmation form and returns the validated
 * column => value map of the fields the operator actually changed (fields
 * left on the "No Change" sentinel are omitted). Values are checked by
 * plugin_routerconfigs_bulk_edit_validate(); when any is invalid, an error
 * is raised for each and null is returned so nothing is applied. Invoked
 * from actions_devices().
 *
 * @return array<string, int|string>|null The column => value map to apply,
 *                                        or null when a value is invalid.
 */
function plugin_routerconfigs_bulk_edit_set(): ?array {
	$nochange = plugin_routerconfigs_bulk_nochange();
	$input    = [];

	foreach (['enabled', 'sched_type', 'recur_every', 'connecttype', 'account', 'devicetype'] as $column) {
		if (isset_request_var('bulk_' . $column) && get_nfilter_request_var('bulk_' . $column) !== $nochange) {
			$input[$column] = get_nfilter_request_var('bulk_' . $column);
		}
	}

	$result = plugin_routerconfigs_bulk_edit_validate($input);

	if (cacti_sizeof($result['errors'])) {
		foreach ($result['errors'] as $index => $error) {
			raise_message('bulk_edit_invalid_' . $index, $error, MESSAGE_LEVEL_ERROR);
		}

		return null;
	}

	return $result['set'];
}

/**
 * Handles the bulk-actions form for the Devices list (delete/enable/
 * disable/clear SSH host key/manual backup). Manual backup launches a
 * background router-download.php process immediately without a
 * confirmation step; the other actions render a confirmation dialog on
 * first display and apply the chosen action to each selected device once
 * confirmed. Invoked from this file's dispatcher when the request's
 * 'action' is 'actions'.
 *
 * @return void Either redirects back to the list after applying the
 *              action, or prints the confirmation dialog and returns
 *              nothing.
 *
 * @global array $rc_device_actions Map of bulk-action ids to their
 *                                 display labels, used for the
 *                                 confirmation dialog title.
 * @global array $config            Cacti global configuration array;
 *                                 used to resolve the PHP binary and
 *                                 router-download.php path for the
 *                                 manual backup action.
 */
function actions_devices() {
	global $rc_device_actions, $rc_connection_types, $rc_schedules_recur, $config;

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			switch(get_nfilter_request_var('drp_action')) {
				case RCONFIG_DEVICE_DELETE:
					for ($i = 0; $i < cacti_count($selected_items); $i++) {
						db_execute_prepared('DELETE FROM plugin_routerconfigs_devices
						WHERE id = ?',
							[$selected_items[$i]]);
					}

					break;
				case RCONFIG_DEVICE_ENABLE:
					for ($i = 0; $i < cacti_count($selected_items); $i++) {
						db_execute_prepared('UPDATE plugin_routerconfigs_devices
						SET enabled="on"
						WHERE id = ?',
							[$selected_items[$i]]);
					}

					break;
				case RCONFIG_DEVICE_DISABLE:
					for ($i = 0; $i < cacti_count($selected_items); $i++) {
						db_execute_prepared('UPDATE plugin_routerconfigs_devices
							SET enabled=""
						WHERE id = ?',
							[$selected_items[$i]]);
					}

					break;
				case RCONFIG_DEVICE_CLEAR_SSH_HOSTKEY:
					for ($i = 0; $i < cacti_count($selected_items); $i++) {
						plugin_routerconfigs_clear_ssh_hostkey($selected_items[$i], 'device action by user ' . ($_SESSION['sess_user_id'] ?? 'unknown'));
					}

					break;
				case RCONFIG_DEVICE_EDIT:
					$set = plugin_routerconfigs_bulk_edit_set();

					if ($set === null) {
						break;
					}

					if (cacti_sizeof($set)) {
						$result = plugin_routerconfigs_bulk_edit_apply($selected_items, $set, time());

						if (cacti_sizeof($result['invalid'])) {
							raise_message('bulk_edit_invalid_schedule', __('No devices were changed: the new schedule cannot run on device id(s) %s, because their Months, Days of Month, Weeks of Month or Days of Week are missing or never occur. Set the schedule on those devices individually.', implode(', ', $result['invalid']), 'routerconfigs'), MESSAGE_LEVEL_ERROR);
						} else {
							raise_message('bulk_edit_done', __('Updated settings on %d device(s).', $result['updated'], 'routerconfigs'), MESSAGE_LEVEL_INFO);
						}
					} else {
						raise_message('bulk_edit_none', __('No settings were changed; every field was left on "No Change".', 'routerconfigs'), MESSAGE_LEVEL_WARN);
					}

					break;
			}
		}

		header('Location: router-devices.php?header=false');
		exit;
	}

	// setup some variables
	$device_list  = '';
	$device_array = [];

	// loop through each of the devices selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$device_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT hostname
				FROM plugin_routerconfigs_devices
				WHERE id = ?',
				[$matches[1]])) . '</li>';

			$device_array[] = $matches[1];
		}
	}

	if (cacti_sizeof($device_array)) {
		if (get_nfilter_request_var('drp_action') == RCONFIG_DEVICE_BACKUP) { // Backup
			$command_string = trim(read_config_option('path_php_binary'));

			if (trim($command_string) == '') {
				$command_string = 'php';
			}

			$extra_args = ' -q ' . $config['base_path'] . '/plugins/routerconfigs/router-download.php' .
				' --devices=' . implode(',',$device_array);

			plugin_routerconfigs_log(__("DEBUG: Executing manual backup using '%s' with arguments '%s'",$command_string,$extra_args,'routerconfigs'));
			exec_background($command_string, $extra_args);

			raise_message('backup_started', __('Router Backup started.  Check the Date Backup column or the Cacti Log for completion status and timing', 'routerconfigs'), MESSAGE_LEVEL_INFO);

			header('Location: router-devices.php?header=false');
			exit;
		}
	}

	if (read_config_option('routerconfigs_presentation') == 'console') {
		top_header();
	} else {
		general_header();
	}

	form_start('router-devices.php');

	$drp_action = (int) get_nfilter_request_var('drp_action');

	if ($drp_action > 0 && array_key_exists($drp_action, $rc_device_actions)) {
		html_start_box($rc_device_actions[$drp_action], '60%', false, 3, 'center', '');
	} else {
		html_start_box('', '60%', false, 3, 'center', '');
	}

	if (cacti_sizeof($device_array)) {
		switch ($drp_action) {
			case RCONFIG_DEVICE_DELETE:
				print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to Delete the following device(s).', 'routerconfigs') . "</p>
					<p><ul>$device_list</ul></p>
				</td>
			</tr>";
				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Delete Device(s)', 'routerconfigs') . "'>";

				break;
			case RCONFIG_DEVICE_ENABLE:
				print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to Enable the following device(s).', 'routerconfigs') . "</p>
					<p><ul>$device_list</ul></p>
				</td>
			</tr>";
				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Enable Device(s)', 'routerconfigs') . "'>";

				break;
			case RCONFIG_DEVICE_DISABLE:
				print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to Disable the following device(s).', 'routerconfigs') . "</p>
					<p><ul>$device_list</ul></p>
				</td>
			</tr>";
				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Disable Device(s)', 'routerconfigs') . "'>";

				break;
			case RCONFIG_DEVICE_CLEAR_SSH_HOSTKEY:
				print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to clear the stored SSH host key for the following device(s). The next SSH connection will trust and record the key it receives.', 'routerconfigs') . "</p>
					<p><ul>$device_list</ul></p>
				</td>
			</tr>";
				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Clear SSH Host Key(s)', 'routerconfigs') . "'>";

				break;
			case RCONFIG_DEVICE_EDIT:
				print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Set one or more of the following settings on the selected device(s). Fields left on \'No Change\' are not modified.', 'routerconfigs') . "</p>
					<p><ul>$device_list</ul></p>
				</td>
			</tr>";

				plugin_routerconfigs_bulk_edit_row(__('Enabled', 'routerconfigs'), 'bulk_enabled', [
					'on' => __('Enabled', 'routerconfigs'),
					''   => __('Disabled', 'routerconfigs'),
				]);
				plugin_routerconfigs_bulk_edit_row(__('Schedule Type', 'routerconfigs'), 'bulk_sched_type', plugin_routerconfigs_sched_bulk_types());
				plugin_routerconfigs_bulk_edit_row(__('Rerun Every', 'routerconfigs'), 'bulk_recur_every', $rc_schedules_recur);
				plugin_routerconfigs_bulk_edit_row(__('Connection Type', 'routerconfigs'), 'bulk_connecttype', $rc_connection_types);
				plugin_routerconfigs_bulk_edit_row(__('Authentication Account', 'routerconfigs'), 'bulk_account', plugin_routerconfigs_bulk_options_sql('SELECT id, name FROM plugin_routerconfigs_accounts ORDER BY name'));
				plugin_routerconfigs_bulk_edit_row(__('Device Type', 'routerconfigs'), 'bulk_devicetype', plugin_routerconfigs_bulk_options_sql('SELECT id, name FROM plugin_routerconfigs_devicetypes ORDER BY name'));

				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Apply settings to Device(s)', 'routerconfigs') . "'>";

				break;
			default:
				$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Return', 'routerconfigs') . "'>";

				break;
		}
	} else {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least Router Device.', 'routerconfigs') . "</span></td></tr>\n";

		$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Return', 'routerconfigs') . "'>";
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($device_array) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape_request_var('drp_action') . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Validates and saves a single router device's configuration (hostname/
 * IP, account/device type, connection settings, schedule), clearing the
 * recorded SSH host key when the device's IP address has changed so the
 * next connection re-trusts the new endpoint's key. Invoked from this
 * file's dispatcher when the request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this device (or the
 *              list, on success); does not return a value.
 */
function save_devices() {
	// ================= input validation =================
	get_filter_request_var('id');
	get_filter_request_var('devicetype');
	get_filter_request_var('sched_type');
	get_filter_request_var('recur_every');
	// ====================================================

	$previous_endpoint = false;

	if (isset_request_var('id')) {
		$save['id'] = get_request_var('id');

		if ($save['id'] !== '') {
			$previous_endpoint = db_fetch_row_prepared('SELECT ipaddress, nextbackup, ' . implode(', ', plugin_routerconfigs_schedule_fields()) . '
				FROM plugin_routerconfigs_devices
				WHERE id = ?',
				[$save['id']]);
		}
	} else {
		$save['id'] = '';
	}

	if (isset_request_var('enabled')) {
		$save['enabled'] = 'on';
	} else {
		$save['enabled'] = '';
	}

	$ipaddress  = get_nfilter_request_var('ipaddress');
	$tftpserver = get_nfilter_request_var('tftpserver');

	$save['hostname']    = get_nfilter_request_var('hostname');
	$save['ipaddress']   = is_string($ipaddress) ? trim($ipaddress) : '';
	$save['tftpserver']  = is_string($tftpserver) ? trim($tftpserver) : '';
	$save['directory']   = get_nfilter_request_var('directory');
	$save['account']     = get_nfilter_request_var('account');
	$save['devicetype']  = get_nfilter_request_var('devicetype');
	$save['sched_type']  = get_nfilter_request_var('sched_type');
	$save['recur_every'] = get_nfilter_request_var('recur_every');
	$save['connecttype'] = get_nfilter_request_var('connecttype');
	$save['timeout']     = get_nfilter_request_var('timeout');
	$save['sleep']       = get_nfilter_request_var('sleep');
	$save['elevated']    = get_nfilter_request_var('elevated');

	if (!plugin_routerconfigs_valid_hostname($save['hostname'])) {
		raise_message('rc_hostname_err', __('The Hostname is not valid. Use only letters, digits, spaces and the characters . - _ : and do not use path separators or "..".', 'routerconfigs'), MESSAGE_LEVEL_ERROR);

		header('Location: router-devices.php?header=false&action=edit&id=' . (isset_request_var('id') ? get_request_var('id') : 0));
		exit;
	}

	if (!plugin_routerconfigs_valid_address($save['ipaddress']) || ($save['tftpserver'] !== '' && !plugin_routerconfigs_valid_address($save['tftpserver']))) {
		raise_message('rc_address_err', __('The IP Address is required, and it and the TFTP Server must be a host name or IP address without spaces.', 'routerconfigs'), MESSAGE_LEVEL_ERROR);

		header('Location: router-devices.php?header=false&action=edit&id=' . (isset_request_var('id') ? get_request_var('id') : 0));
		exit;
	}

	if (!plugin_routerconfigs_schedule_valid_type($save['sched_type']) || !plugin_routerconfigs_schedule_valid_recur($save['recur_every'])) {
		raise_message('rc_sched_err', __('The selected Schedule Type or Rerun Every is not valid.', 'routerconfigs'), MESSAGE_LEVEL_ERROR);

		header('Location: router-devices.php?header=false&action=edit&id=' . (isset_request_var('id') ? get_request_var('id') : 0));
		exit;
	}

	$sched_post = [];

	foreach (['day_of_week', 'month', 'day_of_month', 'monthly_week', 'monthly_day'] as $sched_field) {
		$sched_post[$sched_field] = isset_request_var($sched_field) ? get_nfilter_request_var($sched_field) : [];
	}

	$sched_error = plugin_routerconfigs_schedule_fields_valid($sched_post);

	if ($sched_error === '') {
		$save = plugin_routerconfigs_schedule_augment_save($save, $sched_post);

		$sched_error = plugin_routerconfigs_schedule_validate($save);
	}

	if ($sched_error !== '') {
		raise_message('rc_sched_err', $sched_error, MESSAGE_LEVEL_ERROR);

		header('Location: router-devices.php?header=false&action=edit&id=' . (isset_request_var('id') ? get_request_var('id') : 0));
		exit;
	}

	$save = plugin_routerconfigs_schedule_prepare_save(is_array($previous_endpoint) ? $previous_endpoint : [], $save, time());

	$id = sql_save($save, 'plugin_routerconfigs_devices', 'id');

	if ($id && is_array($previous_endpoint) &&
		plugin_routerconfigs_connection_target_changed($previous_endpoint, $save)) {
		plugin_routerconfigs_clear_ssh_hostkey($id, 'connection target changed');
	}

	if (is_error_message()) {
		header('Location: router-devices.php?header=false&action=edit&id=' . (empty($id) ? get_request_var('id') : $id));
		exit;
	}

	header('Location: router-devices.php?header=false');
	exit;
}

/**
 * Renders the add/edit form for a single router device, pre-populating
 * its fields (except password, which is always blanked) and a display-
 * only SSH host key fingerprint when editing an existing device.
 * Invoked from this file's dispatcher when the request's 'action' is
 * 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 *
 * @global array $rc_device_edit_fields The edit form's field
 *                                     definitions, filled in here with
 *                                     the device's current values.
 */
function edit_devices() {
	global $rc_device_edit_fields;

	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$account = [];

	if (!isempty_request_var('id')) {
		$account = db_fetch_row_prepared('SELECT * FROM plugin_routerconfigs_devices WHERE id = ?', [(int) get_request_var('id')]);
		$account = is_array($account) ? $account : [];

		if (!isset($account['id'])) {
			header('Location: router-devices.php?header=false');
			exit;
		}

		$account['password']            = '';
		$account['ssh_hostkey_display'] = empty($account['ssh_fingerprint']) ?
			'<em>' . __esc('Not recorded', 'routerconfigs') . '</em>' :
			'<code>' . html_escape($account['ssh_hostkey_type'] . ' ' . $account['ssh_fingerprint']) . '</code>';
		$header_label        = __('Router: [edit: %s]', html_escape($account['hostname']), 'routerconfigs');
	} else {
		$account['ssh_hostkey_display'] = '<em>' . __esc('Not recorded', 'routerconfigs') . '</em>';
		$header_label                   = __('Router: [new]', 'routerconfigs');
	}

	form_start('router-devices.php', 'chk');

	html_start_box($header_label, '100%', false, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true, 'form_name' => 'chk'],
			'fields' => inject_form_variables($rc_device_edit_fields, $account)
		]
	);

	html_end_box();

	form_save_button('router-devices.php');

	?>
	<script type='text/javascript' <?php print plugin_routerconfigs_csp_nonce(); ?>>
	function rcToggleScheduleRows() {
		var t = parseInt($('#sched_type').val(), 10);

		var weekly  = (t === <?php print SCHEDULE_WEEKLY; ?>);
		var weekday = weekly && ($('#day_of_week').val() || []).length > 0;
		// Selected weekdays run every week, so Rerun Every does not apply.
		var recur   = (t === <?php print SCHEDULE_DAILY; ?> || t === <?php print SCHEDULE_HOURLY; ?> || (weekly && !weekday));
		var monthly = (t === <?php print SCHEDULE_MONTHLY; ?>);
		var onday   = (t === <?php print SCHEDULE_MONTHLY_ON_DAY; ?>);

		$('#row_recur_every').toggle(recur);
		$('#row_day_of_week').toggle(weekly);
		$('#row_month').toggle(monthly || onday);
		$('#row_day_of_month').toggle(monthly);
		$('#row_monthly_week').toggle(onday);
		$('#row_monthly_day').toggle(onday);
	}

	$(function() {
		$('#sched_type, #day_of_week').change(rcToggleScheduleRows);
		rcToggleScheduleRows();
	});
	</script>
	<?php
}

/**
 * Validates and stores the Devices list's filter/sort/pagination
 * variables (device type, account, elevated flag, free-text search,
 * sort column/direction) in the session. Called from show_devices()
 * before rendering the list.
 *
 * @return void
 */
function devices_validate_vars() {
	// ================= input validation and session storage =================
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'hostname',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		],
		'devicetype' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'elevated' => [
			'filter'  => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'account' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
	];

	validate_store_request_vars($filters, 'sess_rc_dev');
	// ================= input validation =================
}

/**
 * Adds a date => label entry to an accumulating array only if that date
 * isn't already present, preserving the first label seen for a given
 * date. Called from show_devices() while building the last-backup date
 * summary column.
 *
 * @param array  $date_array Reference, the accumulating date => label
 *                           map.
 * @param string $date       The date key to add.
 * @param string $text       The label to associate with $date if not
 *                           already present.
 *
 * @return void
 */
function addDateToArray(&$date_array, $date, $text) {
	if (!array_key_exists($date, $date_array)) {
		$date_array[$date] = $text;
	}
}

/**
 * Renders the main Devices list page: validates the request, draws the
 * filter toolbar, and prints the paginated, sortable table of configured
 * router devices with their connection/backup status. Invoked from this
 * file's dispatcher for the default (no 'action') request.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global mixed $host              Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 * @global mixed $username           Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 * @global mixed $password           Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 * @global mixed $command            Reserved/declared for parity with
 *                                  other functions in this file; not
 *                                  used directly here.
 * @global array $config             Cacti global configuration array.
 * @global array $rc_device_actions  Map of bulk-action ids to their
 *                                  display labels, used to populate the
 *                                  actions dropdown.
 * @global array $item_rows          Rows-per-page options offered by
 *                                  Cacti core, used to populate the
 *                                  'rows' select list.
 */
function show_devices() {
	global $host, $username, $password, $command;
	global $config, $rc_device_actions, $item_rows;

	devices_validate_vars();

	$num_rows = plugin_routerconfigs_page_rows(get_request_var('rows'));
	$page     = plugin_routerconfigs_page_number(get_request_var('page'));

	$sql_where  = '';
	$sql_params = [];
	$sql_limit  = 'LIMIT ' . $num_rows * ($page - 1) . ', ' . $num_rows;
	$sql_order  = get_order_string();

	if (get_request_var('account') != '-1') {
		$sql_where .= ($sql_where == '' ? 'WHERE' : ' AND') . ' account = ?';
		$sql_params[] = get_request_var('account');
	}

	if (get_request_var('devicetype') != '-1') {
		$sql_where .= ($sql_where == '' ? 'WHERE' : ' AND') . ' devicetype = ?';
		$sql_params[] = get_request_var('devicetype');
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where == '' ? 'WHERE' : ' AND') . ' (rc_d.id LIKE ? OR rc_d.ipaddress LIKE ? OR
			rc_d.hostname LIKE ? OR rc_d.directory LIKE ? OR rc_d.account LIKE ? OR
			rc_d.device LIKE ? OR rc_d.lastuser LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_routerconfigs_devices AS rc_d
		$sql_where",
		$sql_params);

	$result = db_fetch_assoc_prepared("SELECT *
		FROM (
			SELECT
			rc_d.id, rc_d.enabled, rc_d.ipaddress, rc_d.tftpserver, rc_d.hostname, rc_d.directory,
			rc_d.account, rc_d.lastchange, rc_d.device,
			rc_d.lastuser, rc_d.schedule, rc_d.sched_type, rc_d.recur_every, rc_d.lasterror,
			rc_d.lastbackup, rc_d.nextbackup, rc_d.lastattempt,
			rc_d.nextattempt, IFNULL(rc_dt.name,'') as devicetype,
			rc_dt.id as devicetypeid,
			IF(IFNULL(rc_d.connecttype,'')='',
				IF(IFNULL(rc_dt.connecttype,'')='',
					rc_sc.value,
					rc_dt.connecttype
				),
				rc_d.connecttype
			) AS connecttype,
			IF(IFNULL(rc_d.sleep,'')='',
				IF(IFNULL(rc_dt.sleep,'')='',
					rc_ss.value,
					rc_dt.sleep
				),
				rc_d.sleep
			) AS sleep,
			IF(IFNULL(rc_d.timeout,'')='',
				IF(IFNULL(rc_dt.timeout,'')='',
					rc_st.value,
					rc_dt.timeout
				),
				rc_d.timeout
			) AS timeout,
			debug
			FROM plugin_routerconfigs_devices rc_d
			LEFT JOIN plugin_routerconfigs_devicetypes rc_dt
			ON rc_dt.id = rc_d.devicetype
			LEFT JOIN plugin_routerconfigs_accounts rc_da
			ON rc_da.id = rc_d.account
			LEFT JOIN settings rc_ss
			ON rc_ss.name = 'routerconfigs_sleep'
			LEFT JOIN settings rc_st
			ON rc_st.name = 'routerconfigs_timeout'
			LEFT JOIN settings rc_sc
			ON rc_sc.name = 'routerconfigs_connecttype'
			$sql_where
		) AS t
		$sql_order
		$sql_limit",
		$sql_params);

	?>
	<script type='text/javascript' <?php print plugin_routerconfigs_csp_nonce(); ?>>

	function applyFilter() {
		var strURL = urlPath + 'plugins/routerconfigs/router-devices.php';
		strURL    += '?header=false'
		strURL    += '&devicetype=' + $('#devicetype').val();
		strURL    += '&account=' + $('#account').val();
		strURL    += '&rows=' + $('#rows').val();
		strURL    += '&filter=' + $('#filter').val();

		loadPageNoHeader(strURL);
	}

	function clearFilter() {
		var strURL = urlPath + 'plugins/routerconfigs/router-devices.php?clear=1&header=false';

		loadPageNoHeader(strURL);
	}

	$(function() {
		$('#rows, #devicetype, #account, #filter').change(function() {
			applyFilter();
		});

		$('#refresh').click(function() {
			applyFilter();
		});

		$('#clear').click(function() {
			clearFilter();
		});

		$('#form_devices').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});
	});

	</script>
	<?php

	html_start_box(__('Router Device Management', 'routerconfigs'), '100%', false, 4, 'center', 'router-devices.php?action=edit');

	?>
	<tr class='even noprint'>
		<td>
		<form id='form_devices' action='router-devices.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Device Type','routerconfigs'); ?>
					</td>
					<td>
						<select id='devicetype'>
							<option value='-1'<?php if (get_request_var('devicetype') == '-1') {?> selected<?php }?>><?php print __('Any','routerconfigs'); ?></option>
							<?php
							$devicetypes = db_fetch_assoc_prepared('SELECT id, name FROM plugin_routerconfigs_devicetypes ORDER BY name', []);

	if (cacti_sizeof($devicetypes)) {
		foreach ($devicetypes as $devicetype) {
			print "<option value='" . $devicetype['id'] . "'";

			if (get_request_var('devicetype') == $devicetype['id']) {
				print ' selected';
			} print '>' . html_escape($devicetype['name']) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<?php print __('Account','routerconfigs'); ?>
					</td>
					<td>
						<select id='account'>
							<option value='-1'<?php if (get_request_var('account') == '-1') {?> selected<?php }?>><?php print __('Any','routerconfigs'); ?></option>
							<?php
	$accounts = db_fetch_assoc_prepared('SELECT id, name FROM plugin_routerconfigs_accounts ORDER BY name', []);

	if (cacti_sizeof($accounts)) {
		foreach ($accounts as $account) {
			print "<option value='" . $account['id'] . "'";

			if (get_request_var('account') == $account['id']) {
				print ' selected';
			} print '>' . html_escape($account['name']) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<?php print __('Search','routerconfigs'); ?>
					</td>
					<td>
						<input id='filter' type='text' size='25' value='<?php print html_escape_request_var('filter'); ?>'>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>' : '>') . __('Default', 'routerconfigs'); ?></option>
							<?php
	if (cacti_sizeof($item_rows)) {
		foreach ($item_rows as $key => $value) {
			print "<option value='" . $key . "'";

			if (get_request_var('rows') == $key) {
				print ' selected';
			} print '>' . html_escape($value) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<span>
							<input type='button' id='refresh' value='<?php print __('Go','routerconfigs'); ?>' title='<?php print __esc('Set/Refresh Filters','routerconfigs'); ?>'>
							<input type='button' id='clear' value='<?php print __('Clear','routerconfigs'); ?>' title='<?php print __esc('Clear Filters','routerconfigs'); ?>'>
						</span>
					</td>
				</tr>
			</table>
		</form>
		</td>
	</tr>
	<?php

	html_end_box();

	$display_text = [
		'nosort_actions' => [
			'display' => __('Actions', 'routerconfigs'),
		],
		'hostname' => [
			'display' => __('Hostname', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('Either an IP address, or hostname.  If a hostname, it must be resolvable by either DNS, or from your hosts file.', 'routerconfigs')
		],
		'id' => [
			'display' => __('ID','routerconfigs'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('The internal database ID for this Device.  Useful when performing automation or debugging.', 'routerconfigs')
		],
		'enabled' => [
			'display' => __('Enabled', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
		],
		'nosort_lastbackup' => [
			'display' => __('Last Backup', 'routerconfigs'),
			'align'   => 'center',
			'tip'     => __('The last Backup time of the device', 'routerconfigs')
		],
		'devicetype' => [
			'display' => __('Device Type', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The device type of the device', 'routerconfigs')
		],
		'connecttype' => [
			'display' => __('Connect Type', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The connection type for this device', 'routerconfigs')
		],
		'nosort_configs' => [
			'display' => __('Configs', 'routerconfigs'),
			'align'   => 'left',
			'tip'     => __('The number of configurations for this device', 'routerconfigs')
		],
		'ipaddress' => [
			'display' => __('IP Address', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The IP address of this device', 'routerconfigs')
		],
		'nosort_tftpserver' => [
			'display' => __('TFTP Server', 'routerconfigs'),
			'align'   => 'left',
			'tip'     => __('The per-device TFTP server, or Default when it uses the global TFTP Server setting', 'routerconfigs')
		],
		'nextbackup' => [
			'display' => __('Next Backup', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'DESC',
		],
		'lastbackup' => [
			'display' => __('Date Backup', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'DESC',
		],
		'nextattempt' => [
			'display' => __('Next Attempt', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'DESC',
		],
		'lastattempt' => [
			'display' => __('Last Attempt', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'DESC',
		],
		'lastchange' => [
			'display' => __('Date Change', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
		],
		'lastuser' => [
			'display' => __('Changed By', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
		],
		'directory' => [
			'display' => __('Directory', 'routerconfigs'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The directory of the stored device backups', 'routerconfigs')
		],
	];

	form_start('router-devices.php', 'chk');

	$nav = html_nav_bar('router-devices.php', MAX_DISPLAY_PAGES, $page, $num_rows, $total_rows, 10, 'Devices', 'page', 'main');
	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');
	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($result)) {
		$do_today     = new DateTime();
		$date_today   = $do_today->format('Y-m-d \0\0:\0\0:\0\0');
		$do_yesterday = clone $do_today;

		$do_yesterday->modify('-1 day');

		$date_yesterday = $do_yesterday->format('Y-m-d \0\0:\0\0:\0\0');
		$day_of_week    = $do_today->format('w');
		$do_week        = new DateTime();

		$do_week->modify("-$day_of_week days");

		$date_week = $do_week->format('Y-m-d \0\0:\0\0:\0\0');

		$date_month = $do_today->format('Y-m-01 \0\0:\0\0:\0\0');
		$date_year  = $do_today->modify('-1 year')->format('Y-m-d \0\0:\0\0:\0\0');

		$date_array = [];

		addDateToArray($date_array, $date_today, __('Today', 'routerconfigs'));
		addDateToArray($date_array, $date_yesterday, __('Yesterday', 'routerconfigs'));
		addDateToArray($date_array, $date_week, '<i>' . __('This Week', 'routerconfigs') . '</i>');
		addDateToArray($date_array, $date_month, '<u>' . __('This Month', 'routerconfigs') . '</u>');
		addDateToArray($date_array, $date_year, '<u><i>' . __('Within a Year', 'routerconfigs') . '</i></u>');
		addDateToArray($date_array, '2000-01-01 00:00:00', '<b><i>' . __('Long, Long Ago', 'routerconfigs') . '</i></b>');
		addDateToArray($date_array, '', '<b><u>' . __('Never', 'routerconfigs') . '</u></b>');

		foreach ($result as $row) {
			form_alternate_row('line' . $row['id'], false);

			$total = db_fetch_cell_prepared('SELECT count(device)
				FROM plugin_routerconfigs_backups
				WHERE device = ?',
				[$row['id']]);

			$state = $date_array[''];

			if ($row['lastbackup'] > 0) {
				$do_backup = new DateTime();
				$do_backup->setTimestamp($row['lastbackup']);
				$date_backup = $do_backup->format('Y-m-d H:i:s');

				foreach ($date_array as $date_value=>$date_state) {
					if ($date_backup >= $date_value) {
						$state = $date_state;

						break;
					}
				}
			}

			if (empty($row['devicetype'])) {
				$row['devicetype'] = __('Auto-Detect', 'routerconfigs');
			}

			$enabled = ($row['enabled'] == 'on' ? '<span class="deviceUp">' . __('Yes', 'routerconfigs') . '</span>' : '<span class="deviceDown">' . __('No', 'routerconfigs') . '</span>');

			$cell = '';

			// Loop through all the classes to find the interfaces used by all of them
			// using the '+=' to merge/de-dupe
			$interfaces = [];
			$classes    = PHPConnection::GetTypes($row['connecttype']);

			foreach ($classes as $className) {
				$interfaces += class_implements("$className");
			}

			// Loop through the interfaces left
			$links = [
				'ShellSsh'    => ['ssh', 'fa fa-crosshairs', __esc('Connect via SSH', 'routerconfigs')],
				'ShellTelnet' => ['telnet', 'fa fa-cloud deviceRecovering', __esc('Connect via Telnet', 'routerconfigs')],
			];

			foreach ($interfaces as $interfaceName) {
				if (isset($links[$interfaceName])) {
					[$scheme, $icon, $title] = $links[$interfaceName];

					// An IPv6 literal needs brackets in a URL authority.
					$host = filter_var($row['ipaddress'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $row['ipaddress'] . ']' : $row['ipaddress'];

					$cell .= '<a class="hyperLink" href="' . html_escape($scheme . '://' . $host) . '"><i class="' . $icon . '" title="' . $title . '"></i></a>';
				}
			}

			if (file_exists($config['base_path'] . '/plugins/traceroute/tracenow.php')) {
				$cell .= '<a class="hyperLink" href="' . html_escape($config['url_path'] . 'plugins/traceroute/tracenow.php?ip=' . urlencode((string) $row['ipaddress'])) . '"><i class="fa fa-route deviceRecovering" title="' . __esc('Trace Route', 'routerconfigs') . '"></i></a>';
			}

			$cell .= '<a class="linkEditMain" href="router-devices.php?action=viewdebug&id=' . $row['id'] . '"><i class="fa fa-bug deviceDown" title="' . __esc('Router Debug Info', 'routerconfigs') . '"></i></a>';

			form_selectable_cell($cell, $row['id'], '', 'width:1%;');

			form_selectable_cell(filter_value($row['hostname'], get_request_var('filter'), 'router-devices.php?&action=edit&id=' . $row['id']), $row['id'],'10%');
			form_selectable_cell(filter_value($row['id'], get_request_var('filter'), 'router-devices.php?&action=edit&id=' . $row['id']), $row['id'], '1%', 'text-align:right');
			form_selectable_cell($enabled, $row['id'], '5%', 'text-align:center');
			form_selectable_cell($state, $row['id'], '10%', 'text-align:center');
			form_selectable_cell(filter_value($row['devicetype'], get_request_var('filter'), 'router-devtypes.php?&action=edit&id=' . $row['devicetypeid']), $row['id'], '10%');
			form_selectable_cell(filter_value($row['connecttype'], get_request_var('filter')), $row['id'], '10%');

			form_selectable_cell(filter_value(__('Current', 'routerconfigs'), get_request_var('filter'), 'router-devices.php?action=viewconfig&id=' . $row['id']) . ' - ' . filter_value(__('Backups (%s)', $total, 'routerconfigs'), get_request_var('filter'), 'router-backups.php?device=' . $row['id']), $row['id'], '14%');

			form_selectable_cell(filter_value($row['ipaddress'], get_request_var('filter')), $row['id'], '5%');
			$effective_tftp = plugin_routerconfigs_device_tftpserver($row, '');
			form_selectable_cell(filter_value($effective_tftp != '' ? $effective_tftp : __('Default', 'routerconfigs'), get_request_var('filter')), $row['id'], '5%');
			form_selectable_cell(filter_value(plugin_routerconfigs_date_from_time_with_na($row['nextbackup']), get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value(plugin_routerconfigs_date_from_time_with_na($row['lastbackup']), get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value(plugin_routerconfigs_date_from_time_with_na($row['nextattempt']), get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value(plugin_routerconfigs_date_from_time_with_na($row['lastattempt']), get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value(plugin_routerconfigs_date_from_time_with_na($row['lastchange']), get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value($row['lastuser'], get_request_var('filter')), $row['id'], '10%');
			form_selectable_cell(filter_value($row['directory'], get_request_var('filter')), $row['id']);
			form_checkbox_cell($row['hostname'], $row['id']);

			form_end_row();
		}
	} else {
		print "<tr class='even'><td colspan='13'>" . __('No Router Devices Found', 'routerconfigs') . "</td></tr>\n";
	}

	html_end_box(false);

	draw_actions_dropdown($rc_device_actions);

	form_end();
}
