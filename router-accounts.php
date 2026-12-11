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
require_once(__DIR__ . '/includes/functions.php');

set_default_action();

if (isset_request_var('password')) {
	$password = get_nfilter_request_var('password');
} else {
	$password = '';
}

if (isset_request_var('username')) {
	$username = get_nfilter_request_var('username');
} else {
	$username = '';
}

switch (get_request_var('action')) {
	case 'actions':
	case 'save':
		// State-changing actions are only accepted over POST, where Cacti's
		// CSRF check applies.
		if (!plugin_routerconfigs_is_post()) {
			header('Location: router-accounts.php?header=false');
			exit;
		}

		if (get_request_var('action') == 'actions') {
			actions_accounts();
		} else {
			save_accounts();
		}

		break;
	case 'edit':
		if (read_config_option('routerconfigs_presentation') == 'console') {
			top_header();
		} else {
			general_header();
		}

		display_tabs();
		edit_accounts();

		bottom_footer();

		break;
	default:
		if (read_config_option('routerconfigs_presentation') == 'console') {
			top_header();
		} else {
			general_header();
		}

		display_tabs();
		show_accounts();

		bottom_footer();

		break;
}

/**
 * Handles the bulk-actions form for the Accounts list (currently only
 * delete). On first display, renders the confirmation dialog listing
 * the selected accounts; once confirmed, deletes each selected account.
 * Invoked from this file's dispatcher when the request's 'action' is
 * 'actions'.
 *
 * @return void Either redirects back to the list after deleting, or
 *              prints the confirmation dialog and returns nothing.
 *
 * @global array $rc_account_actions Map of bulk-action ids to their
 *                                   display labels, used for the
 *                                   confirmation dialog title.
 * @global array $config             Cacti global configuration array
 *                                   (declared but not directly used
 *                                   here).
 */
function actions_accounts() {
	global $rc_account_actions, $config;

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == RCONFIG_ACCOUNT_DELETE) {
				for ($i = 0; $i < cacti_count($selected_items); $i++) {
					db_execute_prepared('DELETE FROM plugin_routerconfigs_accounts WHERE id = ?', [(int) $selected_items[$i]]);
				}
			}
		}

		header('Location: router-accounts.php?header=false');
		exit;
	}

	// setup some variables
	$account_list  = '';
	$account_array = [];

	// loop through each of the accounts selected on the previous page and get more info about them
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1]);
			// ====================================================

			$account_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM plugin_routerconfigs_accounts WHERE id = ?', [(int) $matches[1]])) . '</li>';
			$account_array[] = $matches[1];
		}
	}

	if (read_config_option('routerconfigs_presentation') == 'console') {
		top_header();
	} else {
		general_header();
	}

	form_start('router-accounts.php');

	$drp_action = (int) get_nfilter_request_var('drp_action');

	if ($drp_action > 0 && array_key_exists($drp_action, $rc_account_actions)) {
		html_start_box($rc_account_actions[$drp_action], '60%', false, 3, 'center', '');
	} else {
		html_start_box('', '60%', false, 3, 'center', '');
	}

	if (cacti_sizeof($account_array)) {
		if ($drp_action == RCONFIG_ACCOUNT_DELETE) { // Delete
			print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to delete the following account(s).', 'routerconfigs') . "</p>
					<p><ul>$account_list</ul></p>
				</td>
			</tr>";
		}

		$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel', 'routerconfigs') . "'>&nbsp;<input type='submit' value='" . __esc('Continue', 'routerconfigs') . "' title='" . __esc('Delete Device(s)', 'routerconfigs') . "'>";
	} else {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least one device.', 'routerconfigs') . "</span></td></tr>\n";
		$save_html = "<input class='cactiReturnTo' type='button' value='" . __esc('Return', 'routerconfigs') . "'>";
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($account_array) . "'>
		<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Validates and saves a single router account's credentials (username,
 * password, enable/elevated password), encoding the password fields
 * before storing them. Invoked from this file's dispatcher when the
 * request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this account (or the
 *              list, on success); does not return a value.
 */
function save_accounts() {
	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$save['id']       = get_request_var('id');
	$save['name']     = get_nfilter_request_var('name');
	$save['username'] = get_nfilter_request_var('username');
	$save['elevated'] = get_nfilter_request_var('elevated');

	if (get_nfilter_request_var('password') == get_nfilter_request_var('password_confirm')) {
		if (!isempty_request_var('password')) {
			$save['password'] = plugin_routerconfigs_encode(get_nfilter_request_var('password'));
		} elseif ($save['id'] < 1) {
			raise_message(4);
		}
	} else {
		raise_message(4);
	}

	if (get_nfilter_request_var('enablepw') == get_nfilter_request_var('enablepw_confirm')) {
		if (!isempty_request_var('enablepw')) {
			$save['enablepw'] = plugin_routerconfigs_encode(get_nfilter_request_var('enablepw'));
		} elseif ($save['id'] < 1 || isset_request_var('clear_enablepw')) {
			$save['enablepw'] = '';
		}
	} else {
		raise_message(4);
	}

	if (($save['password'] ?? null) === false || ($save['enablepw'] ?? null) === false) {
		raise_message('rc_encrypt_err', __('The credentials were not saved: $routerconfigs_secret_key is set in include/config.php, but it is shorter than 16 characters or the PHP sodium extension is not available.', 'routerconfigs'), MESSAGE_LEVEL_ERROR);
	}

	if (is_error_message()) {
		header('Location: router-accounts.php?header=false&action=edit&id=' . get_request_var('id'));
		exit;
	}

	$id = sql_save($save, 'plugin_routerconfigs_accounts', 'id');

	if (empty($id)) {
		raise_message(2);

		header('Location: router-accounts.php?header=false&action=edit&id=' . get_request_var('id'));
		exit;
	}

	header('Location: router-accounts.php?header=false');
	exit;
}

/**
 * Renders the add/edit form for a single router account, pre-populating
 * its fields (except password, which is always blanked) when editing an
 * existing account. Invoked from this file's dispatcher when the
 * request's 'action' is 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 *
 * @global array $rc_account_edit_fields The edit form's field
 *                                       definitions, filled in here
 *                                       with the account's current
 *                                       values.
 */
function edit_accounts() {
	global $rc_account_edit_fields;

	// ================= input validation =================
	get_filter_request_var('id');
	// ====================================================

	$account = [];

	if (!isempty_request_var('id')) {
		$account = db_fetch_row_prepared('SELECT * FROM plugin_routerconfigs_accounts WHERE id = ?', [(int) get_request_var('id')]);
		$account = is_array($account) ? $account : [];

		if (!isset($account['id'])) {
			header('Location: router-accounts.php?header=false');
			exit;
		}

		// Never send stored secrets back to the browser; a blank field keeps
		// the saved value.
		$account['password'] = '';
		$account['enablepw'] = '';
		$header_label        = __esc('Account: [edit: %s]', $account['name'], 'routerconfigs');
	} else {
		$header_label = __('Account: [new]', 'routerconfigs');
	}

	form_start('router-accounts.php', 'chk');

	html_start_box($header_label, '100%', false, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($rc_account_edit_fields, $account)
		]
	);

	html_end_box();

	form_save_button('router-accounts.php');
}

/**
 * Renders the main Accounts list page: a paginated table of configured
 * router accounts with their username and the count of devices using
 * each one. Invoked from this file's dispatcher for the default (no
 * 'action') request.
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
 * @global array $rc_account_actions  Map of bulk-action ids to their
 *                                   display labels, used to populate
 *                                   the actions dropdown.
 */
function show_accounts() {
	global $host, $username, $password, $command;
	global $config, $rc_account_actions;

	get_filter_request_var('page');
	load_current_session_value('page', 'sess_wmi_accounts_current_page', '1');
	$num_rows = 30;
	$page     = plugin_routerconfigs_page_number(get_request_var('page'));

	$result = db_fetch_assoc_prepared('SELECT *
		FROM plugin_routerconfigs_accounts
		LIMIT ' . ($num_rows * ($page - 1)) . ', ' . $num_rows,
		[]);

	$total_rows = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_routerconfigs_accounts', []);

	$nav = html_nav_bar('router-accounts.php', MAX_DISPLAY_PAGES, $page, $num_rows, $total_rows, 5, __('Accounts', 'routerconfigs'), 'page', 'main');

	form_start('router-accounts.php', 'chk');

	html_start_box(__('Account Management', 'routerconfigs'), '100%', false, 4, 'center', 'router-accounts.php?action=edit');

	print $nav;

	html_header_checkbox([__('Description', 'routerconfigs'), __('Username', 'routerconfigs'), __('Devices', 'routerconfigs')]);

	$c = 0;

	if (cacti_sizeof($result)) {
		foreach ($result as $row) {
$count = db_fetch_cell_prepared('SELECT count(account) FROM plugin_routerconfigs_devices WHERE account = ?', [$row['id']]);

			form_alternate_row('line' . $row['id'], false);
			form_selectable_cell('<a class="linkEditMain" href="router-accounts.php?&action=edit&id=' . $row['id'] . '">' . html_escape($row['name']) . '</a>', $row['id']);
			form_selectable_cell(html_escape($row['username']), $row['id']);
			form_selectable_cell('<a class="hyperLink" href="router-devices.php?account=' . $row['id'] . '">' . $count . '</a>', $row['id']);
			form_checkbox_cell($row['name'], $row['id']);
			form_end_row();
		}
	} else {
		form_alternate_row();
		print '<td colspan="10"><em>' . __('No Router Accounts Found', 'routerconfigs') . '</em></td>';
		form_end_row();
	}

	html_end_box(false);

	draw_actions_dropdown($rc_account_actions);

	form_end();
}
