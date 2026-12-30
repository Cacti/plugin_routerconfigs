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
require_once(__DIR__ . '/includes/routerconfigs_enhancements.php');

if (cacti_version_compare(CACTI_VERSION, '1.2.23', '<')) {
	print get_md5_include_css('plugins/routerconfigs/css/diff.css');
}

if (read_config_option('routerconfigs_presentation') == 'console') {
	top_header();
} else {
	general_header();
}

compare_validate_vars();

$device1  = get_request_var('device1');
$device2  = get_request_var('device2');
$file1    = get_request_var('file1');
$file2    = get_request_var('file2');
$diffmode = get_request_var('diffmode');

$files1   = [];
$files2   = [];

$devices = db_fetch_assoc_prepared('SELECT id, directory, hostname
	FROM plugin_routerconfigs_devices
	ORDER BY hostname', []);

if (cacti_sizeof($devices)) {
	$default = 0;

	foreach ($devices as $d) {
		$default = $d['id'];

		break;
	}

	if (!is_numeric($device1)) {
		$device1 = $default;
	}

	if (!is_numeric($device2)) {
		$device2 = $default;
	}
}

if (is_numeric($device1)) {
	$files1 = db_fetch_assoc_prepared('SELECT id, directory, filename
		FROM plugin_routerconfigs_backups
		WHERE device = ?
		ORDER BY filename DESC', [$device1]);
} else {
	$files1 = [];
}

if (is_numeric($device2)) {
	$files2 = db_fetch_assoc_prepared('SELECT id, directory, filename
		FROM plugin_routerconfigs_backups
		WHERE device = ? ORDER BY filename DESC', [$device2]);
} else {
	$files2 = [];
}

display_tabs();

html_start_box(__('Router Backup Comparison', 'routerconfigs'), '100%', false, 4, 'center', '');

?>
<tr class='even noprint'>
	<td>
	<form id='form_devices' action='router-compare.php'>
		<table class='filterTable'>
			<tr>
				<td>
					<?php print __('Diff Mode', 'routerconfigs'); ?>
				</td>
				<td>
					<select id='diffmode'>
						<option value='inline'<?php if (get_request_var('diffmode') == 'inline') {?> selected<?php }?>><?php print __('Inline','routerconfigs'); ?></option>
						<option value='sdiff'<?php if (get_request_var('diffmode') == 'sdiff') {?> selected<?php }?>><?php print __('Side by Side','routerconfigs'); ?></option>
					</select>
				</td>
				<td>
					<?php print __('Context Lines', 'routerconfigs'); ?>
				</td>
				<td>
					<select id='difflines'>
						<?php
						foreach ($rc_diff_context as $value => $text) {
							print "<option value='" . $value . "'" . (get_request_var('difflines') == $value ? ' selected' : '') . '>' . html_escape($text) . '</option>';
						}
						?>
					</select>
				</td>
			</tr>
		</table>
	</form>
	<script type='text/javascript' <?php print plugin_routerconfigs_csp_nonce(); ?>>
	$(function() {
		$('#diffmode, #difflines').change(function() {
			changeFileForm();
		});

		$('#device1').change(function() {
			changeDeviceA();
		});

		$('#device2').change(function() {
			changeDeviceB();
		});

		$('#file1, #file2').change(function() {
			changeFileForm();
		});
	});
	</script>
</tr>
<?php

html_end_box();

// show a filter form
form_start('router-compare.php', 'chk');

html_start_box('', '100%', false, 1, 'center', '');
html_header(['File', 'File']);

form_alternate_row();

print "<td width='50%'><select id='device1' name='device1'>";

foreach ($devices as $f) {
	print '<option value="' . $f['id'] . '"' . ($device1 == $f['id'] ? ' selected' : '') . '>' . html_escape($f['directory'] . '/' . $f['hostname']) . '</option>';
}
print '</select><br>';

print "<select id='file1' name='file1'><option value='0'></option>";

foreach ($files1 as $f) {
	print '<option value="' . $f['id'] . '"' . ($file1 == $f['id'] ? ' selected' : '') . '>' . html_escape($f['filename']) . '</option>';
}
print '</select></td>';

print "<td width='50%'><select id='device2' name='device2'>";

foreach ($devices as $f) {
	print '<option value="' . $f['id'] . '"' . ($device2 == $f['id'] ? ' selected' : '') . '>' . html_escape($f['directory'] . '/' . $f['hostname']) . '</option>';
}
print '</select><br>';

print "<select id='file2' name='file2'><option value='0'></option>";

foreach ($files2 as $f) {
	print '<option value="' . $f['id'] . '"' . ($file2 == $f['id'] ? ' selected' : '') . '>' . html_escape($f['filename']) . '</option>';
}
print '</select></td></tr>';

html_end_box(false);
form_end();

html_start_box(__('Compare Output', 'routerconfigs'), '100%', false, 1, 'center', '');

if (!empty($file1) && !empty($file2)) {
	$device1 = db_fetch_row_prepared('SELECT * FROM plugin_routerconfigs_backups WHERE id = ?', [$file1]);
	$device2 = db_fetch_row_prepared('SELECT * FROM plugin_routerconfigs_backups WHERE id = ?', [$file2]);

	$device1 = is_array($device1) ? $device1 : [];
	$device2 = is_array($device2) ? $device2 : [];

	[$lines1, $lines2] = routerconfigs_mask_comparison(
		compare_backup_lines($device1, $file1),
		compare_backup_lines($device2, $file2)
	);

	// Prefer the diff library bundled with Cacti core. As of Cacti 1.2.32 that
	// is jfcherng/php-diff, loaded through core's Composer autoloader. Older
	// supported releases (1.2.29 - 1.2.31) predate it, so fall back to the Horde
	// Text_Diff library shipped with this plugin.
	$use_cacti_diff = class_exists(\Jfcherng\Diff\Differ::class);

	$diffcontext = (int) get_request_var('difflines');

	if ($diffcontext < 1) {
		$diffcontext = 3;
	}

	if ($use_cacti_diff) {
		$differOptions = [
			'context'          => $diffcontext,
			'ignoreWhitespace' => true,
			'ignoreCase'       => false
		];

		$differ = new \Jfcherng\Diff\Differ($lines1, $lines2, $differOptions);

		if (get_request_var('diffmode') == 'sdiff') {
			$renderer = \Jfcherng\Diff\Factory\RendererFactory::make('SideBySide');
		} else {
			$renderer = \Jfcherng\Diff\Factory\RendererFactory::make('Inline');
		}

		$text = $renderer->render($differ);
	} else {
		require_once(__DIR__ . '/includes/HordeText.php');

		$diff = new Horde_Text_Diff('Native', [$lines1, $lines2]);

		if (get_request_var('diffmode') == 'sdiff') {
			$renderer = new Horde_Text_Diff_Renderer_table([
				'leading_context_lines'  => $diffcontext,
				'trailing_context_lines' => $diffcontext
			]);
		} else {
			$renderer = new Horde_Text_Diff_Renderer_Unified([
				'leading_context_lines'  => $diffcontext,
				'trailing_context_lines' => $diffcontext
			]);
		}

		$text = $renderer->render($diff);
	}

	if (get_request_var('diffmode') == 'sdiff') {
		$label1 = isset($device1['directory']) && isset($device1['filename']) ?
			$device1['directory'] . '/' . $device1['filename'] :
			__('Backup %s not found', $file1, 'routerconfigs');

		$label2 = isset($device2['directory']) && isset($device2['filename']) ?
			$device2['directory'] . '/' . $device2['filename'] :
			__('Backup %s not found', $file2, 'routerconfigs');

		html_header([html_escape($label1), html_escape($label2)]);

		if (!$use_cacti_diff) {
			print "<tr height='1'><td width='50%'></td><td width='50%'></td></tr>";
		}
	}

	if (trim($text) == '') {
		print '<tr><td colspan="2"><center>' . __('There are no Changes', 'routerconfigs') . '</center></td></tr>';
	} elseif ($use_cacti_diff) {
		// jfcherng renderers return a complete, already HTML-escaped <table>.
		// Print it verbatim in a single full-width cell; the legacy newline/row
		// substitutions below are for the Horde renderers and would corrupt this
		// markup, exploding large diffs into thousands of <br> tags.
		print '<tr><td colspan="2">' . $text . '</td></tr>';
	} elseif (get_request_var('diffmode') == 'sdiff') {
		// The table renderer returns escaped table rows.
		$text = str_replace("\n", '<br>', $text);
		$text = str_replace('</td></tr>', '</td></tr>' . "\n", $text);

		print $text;
	} else {
		// The unified renderer returns plain text.
		print '<tr><td colspan="2"><pre>' . html_escape($text) . '</pre></td></tr>';
	}
} else {
	print '<tr><td><h3>' . __('Error, you must have backups for each device.', 'routerconfigs') . '</h3></td></tr>';
}

html_end_box();

?>
<script type='text/javascript' <?php print plugin_routerconfigs_csp_nonce(); ?>>
	function changeDeviceA () {
		strURL  = 'router-compare.php?header=false&device1='+$('#device1').val();
		strURL += '&device2='+$('#device2').val();
		strURL += '&file1=';
		strURL += '&file2='+$('#file2').val();
		loadPageNoHeader(strURL);
	}

	function changeDeviceB () {
		strURL  = 'router-compare.php?header=false&device1='+$('#device1').val();
		strURL += '&device2='+$('#device2').val();
		strURL += '&file1='+$('#file1').val();
		strURL += '&file2=';
		loadPageNoHeader(strURL);
	}

	function changeFileForm () {
		strURL  = urlPath + 'plugins/routerconfigs/router-compare.php?header=false';
		strURL += '&diffmode=' + $('#diffmode').val();
		strURL += '&difflines=' + $('#difflines').val();
		strURL += '&device1=' + $('#device1').val();
		strURL += '&device2='+$('#device2').val();
		strURL += '&file1='+$('#file1').val();
		strURL += '&file2='+$('#file2').val();
		loadPageNoHeader(strURL);
	}
</script>
<?php

bottom_footer();

/**
 * Validates and stores the backup-comparison page's filter variables
 * (diff mode, context lines, the two devices/files being compared) in the
 * session. Called from this file's top-level flow before the two backup
 * files are looked up and diffed.
 *
 * @return void
 *
 * @global array $rc_diff_context The offered context-line choices, used to
 *                                constrain the stored 'difflines' value.
 */
function compare_validate_vars() {
	global $rc_diff_context;

	// ================= input validation and session storage =================
	$filters = [
		'diffmode' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'inline',
			'options' => ['options' => 'sanitize_search_string']
		],
		'difflines' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => read_config_option('routerconfigs_diff_context') ?: '3',
		],
		'device1' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '',
		],
		'device2' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '',
		],
		'file1' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '',
		],
		'file2' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '',
		],
	];

	validate_store_request_vars($filters, 'sess_rc_compare');

	// Constrain 'difflines' to one of the offered choices so a crafted URL or a
	// stale session value cannot desync the dropdown from the rendered context.
	$allowed = array_map(intval(...), array_keys($rc_diff_context));

	if (!in_array((int) get_request_var('difflines'), $allowed, true)) {
		set_request_var('difflines', read_config_option('routerconfigs_diff_context') ?: '3');
	}
	// ================= input validation =================
}

/**
 * Reads the lines of a stored backup for the comparison, or a one-line
 * explanation when the backup is missing, outside the archive directory,
 * or unreadable. The lines are rendered by an escaping diff renderer.
 *
 * @param array      $backup The backup row, or an empty array.
 * @param int|string $id     The requested backup id, for the messages.
 *
 * @return array<int, string> The file's lines without newlines.
 */
function compare_backup_lines(array $backup, $id) {
	if (!isset($backup['id'])) {
		return [__('Unable to find backup id %s', $id, 'routerconfigs')];
	}

	$path = plugin_routerconfigs_backup_path($backup);

	if ($path === false) {
		return [plugin_routerconfigs_backup_path($backup, false) === false ?
			__('File path validation failed for backup id %s', $id, 'routerconfigs') :
			__('File \'%s\' (%s) missing', $backup['directory'] . '/' . $backup['filename'], $id, 'routerconfigs')];
	}

	$lines = @file($path, FILE_IGNORE_NEW_LINES);

	return $lines === false ? [__('File \'%s\' (%s) failed to load', $path, $id, 'routerconfigs')] : array_map(fn ($line) => rtrim($line, "\r"), $lines);
}
