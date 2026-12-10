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
require_once('./include/auth.php');
require_once(__DIR__ . '/includes/functions.php');

set_default_action();

set_request_var('tab', 'devtypes');

switch (get_request_var('action')) {
	case 'actions':
	case 'save':
		// State-changing actions are only accepted over POST, where Cacti's
		// CSRF check applies.
		if (!plugin_routerconfigs_is_post()) {
			header('Location: router-devtypes.php?header=false');
			exit;
		}

		if (get_request_var('action') == 'actions') {
			actions_devicetypes();
		} else {
			save_devicetypes();
		}

		break;
	case 'edit':
		general_header();
		display_tabs();
		edit_devicetypes();
		bottom_footer();

		break;
	default:
		general_header();
		display_tabs();
		show_devicetypes();
		bottom_footer();

		break;
}

/**
 * Handles the bulk-actions form for the Device Types list (currently
 * only delete). On first display, renders the confirmation dialog
 * listing the selected device types; once confirmed, deletes each
 * selected device type. Invoked from this file's dispatcher when the
 * request's 'action' is 'actions'.
 *
 * @return void Either redirects back to the list after deleting, or
 *              prints the confirmation dialog and returns nothing.
 *
 * @global array $rc_devtype_actions Map of bulk-action ids to their
 *                                   display labels, used for the
 *                                   confirmation dialog title.
 * @global array $config             Cacti global configuration array
 *                                   (declared but not directly used
 *                                   here).
 */
function actions_devicetypes() {
	global $rc_devtype_actions, $config;

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == '1') {
				for ($i = 0; $i < cacti_count($selected_items); $i++) {
					db_execute_prepared('DELETE FROM plugin_routerconfigs_devicetypes
						WHERE id = ?',
						[$selected_items[$i]]);
				}
			}
		}

		header('Location: router-devtypes.php?header=false');
		exit;
	}

	// setup some variables
	$devtype_list  = '';
	$devtype_array = [];

	// loop through each of the devices selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$devtype_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM plugin_routerconfigs_devicetypes WHERE id = ?', [(int) $matches[1]])) . '</li>';
			$devtype_array[] = $matches[1];
		}
	}

	if (read_config_option('routerconfigs_presentation') == 'console') {
		top_header();
	} else {
		general_header();
	}

	form_start('router-devtypes.php');

	$drp_action = (int) get_nfilter_request_var('drp_action');

	if ($drp_action > 0 && array_key_exists($drp_action, $rc_devtype_actions)) {
		html_start_box($rc_devtype_actions[$drp_action], '60%', false, 3, 'center', '');
	} else {
		html_start_box('', '60%', false, 3, 'center', '');
	}

	if (cacti_sizeof($devtype_array)) {
		if ($drp_action == RCONFIG_DEVTYPE_DELETE) { // Delete
			print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('When you click \'Continue\', the following device(s) will be deleted.', 'routerconfigs') . "</p>
					<ul>$devtype_list</ul>
				</td>
			</tr>";
		}

		$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Delete Device(s)', 'routerconfigs') . "'>";
	} else {
		print "<tr><td class='even'><span class='textError'>You must select at least one device for this function.</span></td></tr>\n";

		$save_html = "<input class='cactiReturnTo' type='button' value='Return'>";
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($devtype_array) . "'>
		<input type='hidden' name='drp_action' value='" . html_escape(get_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Validates and saves a single router device type's configuration
 * (connection type, prompt patterns, config-file/TFTP settings, confirm/
 * force-confirm behavior, timeouts). Invoked from this file's dispatcher
 * when the request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this device type;
 *              does not return a value.
 */
function save_devicetypes() {
	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	if (isset_request_var('id')) {
		$save['id'] = get_request_var('id');
	} else {
		$save['id'] = '';
	}

	$save['name']             = get_nfilter_request_var('name');
	$save['promptuser']       = get_nfilter_request_var('promptuser');
	$save['promptpass']       = get_nfilter_request_var('promptpass');
	$save['connecttype']      = get_nfilter_request_var('connecttype');
	$save['configfile']       = get_nfilter_request_var('configfile');
	$save['copytftp']         = get_nfilter_request_var('copytftp');
	$save['capturecmd']       = trim(get_nfilter_request_var('capturecmd'));
	$save['version']          = get_nfilter_request_var('version');
	$save['promptconfirm']    = get_nfilter_request_var('promptconfirm');
	$save['confirm']          = get_nfilter_request_var('confirm');
	$save['forceconfirm']     = get_nfilter_request_var('forceconfirm');
	$save['checkendinconfig'] = get_nfilter_request_var('checkendinconfig');
	$save['timeout']          = get_nfilter_request_var('timeout');
	$save['sleep']            = get_nfilter_request_var('sleep');
	$save['anykey']           = get_nfilter_request_var('anykey');
	$save['elevated']         = get_nfilter_request_var('elevated');
	$save['loginprompts']     = get_nfilter_request_var('loginprompts');

	$invalid_prompts = plugin_routerconfigs_invalid_login_prompts($save['loginprompts']);

	if (cacti_sizeof($invalid_prompts)) {
		raise_message('rc_loginprompts_invalid', __('Post-Login Prompts contains a prompt that is not a valid regular expression: %s', html_escape(implode(', ', $invalid_prompts)), 'routerconfigs'), MESSAGE_LEVEL_ERROR);
	}

	if (!is_error_message()) {
		$id = sql_save($save, 'plugin_routerconfigs_devicetypes', 'id');

		if ($id) {
			raise_message(1);
		} else {
			raise_message(2);
		}
	}

	header('Location: router-devtypes.php?action=edit&id=' . (empty($id) ? get_request_var('id') : $id));
	exit;
}

/**
 * Renders the add/edit form for a single router device type,
 * pre-populating its fields when editing an existing device type.
 * Invoked from this file's dispatcher when the request's 'action' is
 * 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 *
 * @global array $config                  Cacti global configuration
 *                                        array (declared but not
 *                                        directly used here).
 * @global mixed $form_id                 Reserved/declared for parity
 *                                        with other functions in this
 *                                        file; not used directly here.
 * @global array $rc_devtype_edit_fields  The edit form's field
 *                                        definitions, filled in here
 *                                        with the device type's current
 *                                        values.
 */
function edit_devicetypes() {
	global $config, $form_id, $rc_devtype_edit_fields;

	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$devicetype = [];

	if (!isempty_request_var('id')) {
		$devicetype = db_fetch_row_prepared('SELECT *
			FROM plugin_routerconfigs_devicetypes
			WHERE id = ?',
			[get_request_var('id')]);

		$devicetype = is_array($devicetype) ? $devicetype : [];

		if (!isset($devicetype['id'])) {
			header('Location: router-devtypes.php?header=false');
			exit;
		}

		$header_label = __esc('Query [edit: %s]', $devicetype['name'], 'routerconfigs');
	} else {
		$header_label = __('Query [new]', 'routerconfigs');
	}

	form_start('router-devtypes.php', 'chk');

	html_start_box($header_label, '100%', false, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($rc_devtype_edit_fields, $devicetype)
		]
	);

	html_end_box();

	form_save_button('router-devtypes.php');
}

/**
 * Renders the main Device Types list page: a paginated table of
 * configured router device types with their connection/prompt settings.
 * Invoked from this file's dispatcher for the default (no 'action')
 * request.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global mixed $host               Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global mixed $username            Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global mixed $password            Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global mixed $command             Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global array $config              Cacti global configuration array
 *                                   (declared but not directly used
 *                                   here).
 * @global array $rc_devtype_actions  Map of bulk-action ids to their
 *                                   display labels, used to populate
 *                                   the actions dropdown.
 * @global mixed $acc                 Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global mixed $form_id             Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 */
function show_devicetypes() {
	global $host, $username, $password, $command;
	global $config, $rc_devtype_actions, $acc, $form_id;

	// ================= input validation =================
	get_filter_request_var('page');
	// ====================================================

	load_current_session_value('page', 'sess_routerconfigs_devtypes_current_page', '1');
	$num_rows = 30;
	$page     = plugin_routerconfigs_page_number(get_request_var('page'));

	$result = db_fetch_assoc_prepared('SELECT *
		FROM plugin_routerconfigs_devicetypes
		ORDER BY id
		LIMIT ' . ($num_rows * ($page - 1)) . ', ' . $num_rows,
		[]);

	// Device types are not tied to an account, so the count matches the list.
	$total_rows = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_routerconfigs_devicetypes', []);

	$nav = html_nav_bar('router-devtypes.php', MAX_DISPLAY_PAGES, $page, $num_rows, $total_rows, 11, __('Device Types', 'routerconfigs'), 'page', 'main');

	form_start('router-devtypes.php', 'chk');

	html_start_box(__('View Router Device Types', 'routerconfigs'), '100%', false, 4, 'center', 'router-devtypes.php?action=edit');

	print $nav;

	html_header_checkbox(
		[
			__('ID', 'routerconfigs'),
			__('Name', 'routerconfigs'),
			__('Type', 'routerconfigs'),
			__('User Prompt', 'routerconfigs'),
			__('Pass Prompt', 'routerconfigs'),
			__('Copy TFTP', 'routerconfigs'),
			__('Version', 'routerconfigs'),
			__('Confirm', 'routerconfigs'),
			__('Force Confirm', 'routerconfigs'),
			__('Confirm Prompt', 'routerconfigs'),
			__('Check End In Config', 'routerconfigs')
		]
	);

	if (cacti_sizeof($result)) {
		foreach ($result as $row) {
			form_alternate_row('line' . $row['id'], false);

			form_selectable_cell($row['id'], $row['id']);
			form_selectable_cell('<a class="linkEditMain" href="' . html_escape('router-devtypes.php?&action=edit&id=' . $row['id']) . '">' . html_escape($row['name']) . '</a>', $row['id']);
			form_selectable_cell(html_escape($row['connecttype']), $row['id']);
			form_selectable_cell(html_escape($row['promptuser']), $row['id']);
			form_selectable_cell(html_escape($row['promptpass']), $row['id']);
			form_selectable_cell(html_escape($row['copytftp']), $row['id']);
			form_selectable_cell(html_escape($row['version']), $row['id']);
			form_selectable_cell(($row['confirm'] == 'y' ? '<span class="deviceUp">' . __('Yes', 'routerconfigs') . '</span>' : '<span class="deviceDown">' . __('No', 'routerconfigs') . '</span>'), $row['id']);
			form_selectable_cell(($row['forceconfirm'] == 'on' ? '<span class="deviceUp">' . __('Yes', 'routerconfigs') . '</span>' : '<span class="deviceDown">' . __('No', 'routerconfigs') . '</span>'), $row['id']);
			form_selectable_cell(html_escape($row['promptconfirm']), $row['id']);
			form_selectable_cell(($row['checkendinconfig'] == 'on' ? '<span class="deviceUp">' . __('Yes', 'routerconfigs') . '</span>' : '<span class="deviceDown">' . __('No', 'routerconfigs') . '</span>'), $row['id']);
			form_checkbox_cell($row['name'], $row['id']);

			form_end_row();
		}
	} else {
		print "<tr class='even'><td colspan='11'>" . __('No Router Device Types Found', 'routerconfigs') . "</td></tr>\n";
	}

	html_end_box(false);

	draw_actions_dropdown($rc_devtype_actions);

	form_end();
}
