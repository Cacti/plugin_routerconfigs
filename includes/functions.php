<?php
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

require_once(__DIR__ . '/constants.php');
require_once(__DIR__ . '/scheduler.php');
require_once(__DIR__ . '/arrays.php');
require_once(__DIR__ . '/core_compat.php');
require_once(__DIR__ . '/routerconfigs_enhancements.php');
require_once(__DIR__ . '/../classes/LinePrompt.php');
require_once(__DIR__ . '/../classes/PHPConnection.php');
require_once(__DIR__ . '/../classes/PHPShellConnection.php');
require_once(__DIR__ . '/../classes/PHPScp.php');
require_once(__DIR__ . '/../classes/PHPSftp.php');
require_once(__DIR__ . '/../classes/PHPSsh.php');
require_once(__DIR__ . '/../classes/PHPTelnet.php');

/**
 * Renders this plugin's tabbed interface (Devices/Device Types/
 * Authentication/Backups/Compare), auto-detecting the current tab from
 * the calling script's filename when not explicitly set, and
 * highlighting the currently active tab. Called from each of this
 * plugin's admin pages before rendering their content.
 *
 * @return void Outputs the tab bar HTML directly.
 *
 * @global array $config Cacti global configuration array; used to build
 *                       the tab link URLs.
 */
function display_tabs() {
	global $config;

	// ================= input validation =================
	get_filter_request_var('tab', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([a-zA-Z]+)$/']]);
	// ====================================================

	$tabs = [
		'devices'  => __('Devices', 'routerconfigs'),
		'devtypes' => __('Device Types', 'routerconfigs'),
		'accounts' => __('Authentication', 'routerconfigs'),
		'backups'  => __('Backups', 'routerconfigs'),
		'compare'  => __('Compare', 'routerconfigs')
	];

	// set the default tab
	$current_tab = get_nfilter_request_var('tab');

	if (!isset($current_tab) || !strlen($current_tab)) {
		$back_trace = debug_backtrace();
		$file_info  = pathinfo($back_trace[0]['file'] ?? '');
		$file_tab   = preg_replace('~router-([a-zA-Z]+).php~','\\1',$file_info['basename']) ?? '';

		if (array_key_exists($file_tab,$tabs)) {
			$current_tab = $file_tab;
		}
	}

	if (!isset($current_tab) || !strlen($current_tab)) {
		load_current_session_value('tab', 'sess_rc_tabs', 'devices');
		$current_tab = get_nfilter_request_var('tab');
	}

	if (!array_key_exists((string) $current_tab, $tabs)) {
		$current_tab = 'devices';
	}

	$header_label = __('Technical Support [ %s ]', $tabs[$current_tab], 'routerconfigs');

	if (cacti_sizeof($tabs)) {
		// draw the tabs
		print "<div class='tabs'><nav><ul>\n";

		foreach (array_keys($tabs) as $tab_short_name) {
			print "<li class='subTab'><a class='tab" . (($tab_short_name == $current_tab) ? " selected'" : "'") .
				" href='" . htmlspecialchars($config['url_path'] .
				'plugins/routerconfigs/router-' . $tab_short_name . '.php' .
				'?tab=' . $tab_short_name) .
				"'>" . $tabs[$tab_short_name] . "</a></li>\n";
		}

		api_plugin_hook('routerconfigs_tab');

		print "</ul></nav></div>\n";
	}
}

/**
 * Produces a display-safe placeholder for a password value (its
 * character count, or '(Not Set)' when unset) for use in debug logging,
 * so the real password is never written to the log. Called from
 * PHPConnection's constructor and throughout the connection classes.
 *
 * @param string|null $pass The password value to mask.
 *
 * @return string The masked placeholder text.
 */
function plugin_routerconfigs_maskpw($pass) {
	return !isset($pass) ? __('(Not Set)','routerconfigs') : __('(%s chars)',strlen($pass),'routerconfigs');
}

/**
 * Logs the current call stack (function name, line, and file for each
 * frame beyond $skip), for diagnosing where a debug message originated.
 * Currently unused/dead code: not called from anywhere else in this
 * file.
 *
 * @param int $skip The number of innermost stack frames to skip;
 *                  defaults to 1 (skipping this function's own frame).
 *
 * @return void
 */
function plugin_routerconfigs_backtrace($skip = 1) {
	$backtrace = debug_backtrace();

	foreach ($backtrace as $trace) {
		if ($skip == 0) {
			plugin_routerconfigs_log('DEBUG: BACKTRACE: ' . $trace['function'] . '() at ' . ($trace['line'] ?? 0) . ' in ' . ($trace['file'] ?? ''));
		} else {
			$skip--;
		}
	}
}

/**
 * Runs a full backup cycle: determines the set of devices due for backup
 * (either an explicit device list for a manual run, or scheduled/retry
 * candidates from the database), downloads each device's configuration
 * via plugin_routerconfigs_download_config(), logs a summary, emails a
 * formatted HTML report of successes/failures when configured, and
 * purges old backups per the retention policy. Called from
 * router-download.php's main flow (the standalone CLI backup process)
 * and from router-devices.php's actions_devices() for a manual on-demand
 * backup.
 *
 * @param bool  $retry        Whether this is an automatic retry run
 *                            (only devices past their retry window are
 *                            selected); defaults to false.
 * @param bool  $force        Whether to force backup of every enabled
 *                            device regardless of schedule; defaults to
 *                            false.
 * @param array $devices      An explicit list of device ids to back up
 *                            (manual backup), overriding schedule-based
 *                            selection; defaults to an empty array.
 * @param bool  $buffer_debug Whether to buffer verbose per-line debug
 *                            output for each connection; defaults to
 *                            false (falls back to the
 *                            'routerconfigs_debug_buffer' setting).
 * @param bool  $simulate     Whether to simulate a scheduled run without
 *                            actually connecting to devices; defaults to
 *                            false.
 *
 * @return void
 */
function plugin_routerconfigs_download($retry = false, $force = false, $devices = [], $buffer_debug = false, $simulate = false) {
	// Backup orchestration: forks device connections and exit()s; exercised by the CI poller run, not unit tests.
	// @codeCoverageIgnoreStart
	ini_set('max_execution_time', '0');
	ini_set('memory_limit', '256M');

	if (!$buffer_debug) {
		$buffer_debug = (read_config_option('routerconfigs_debug_buffer') == 'on');
	}

	$filter_devices = [];

	if (cacti_sizeof($devices)) {
		$filter_devices = $devices;
		plugin_routerconfigs_log(__('NOTICE: Starting manual backup of %s devices',cacti_sizeof($filter_devices),'routerconfigs'));
	} else {
		if ($retry) {
			plugin_routerconfigs_log(__('NOTICE: Starting automatic retry','routerconfigs'));
		} else {
			plugin_routerconfigs_log(__('NOTICE: Starting automatic backup','routerconfigs'));
		}
		plugin_routerconfigs_start($force, $simulate);
	}

	$start   = microtime(true);
	$stime   = time();
	$passed  = [];
	$success = 0;
	$cfailed = 0;

	$backuppath = read_config_option('routerconfigs_backup_path');

	if (!is_dir($backuppath) || strlen($backuppath) < 2 || plugin_routerconfigs_in_webroot($backuppath)) {
		plugin_routerconfigs_log(__('FATAL: TFTP Backup Path is not set, is not a directory, or is inside the Cacti directory', 'routerconfigs'));
	} else {
		$sqlwhere  = '';
		$sqlparams = [];

		// If we aren't forcing all backups...
		$scheduled = false;
		$manual    = cacti_sizeof($filter_devices) > 0;

		if ($manual) {
			$filter_devices = array_map(intval(...), $filter_devices);
			$sqlwhere       = 'AND id IN (' . implode(',', array_fill(0, cacti_count($filter_devices), '?')) . ')';
			$sqlparams      = $filter_devices;
		} elseif (!$force) {
			$scheduled = true;

			if ($retry) {
				$sqlwhere  = 'AND nextattempt > IFNULL(lastbackup, 0) AND nextattempt <= ?';
				$sqlparams = [$stime];
			} else {
				$sqlwhere  = 'AND (nextbackup <= ? OR nextbackup IS NULL)';
				$sqlparams = [$stime];
			}

			// A Manual schedule is only ever backed up through the explicit
			// Backup action, never on a scheduled or retry run (its next-run
			// time resolves to 0, which would otherwise make it due on every
			// cycle).
			$sqlwhere   .= ' AND (sched_type IS NULL OR sched_type <> ?)';
			$sqlparams[] = SCHEDULE_MANUAL;
		}

		$sql = "SELECT *
			FROM plugin_routerconfigs_devices
			WHERE enabled = 'on'
			$sqlwhere";
		plugin_routerconfigs_log('DEBUG: SQL: ' . preg_replace('/[\r\n]+\s*/m',' ',$sql));
		$devices = db_fetch_assoc_prepared($sql, $sqlparams, false);

		$failed = [];
		$passed = [];

		if (cacti_sizeof($devices)) {
			foreach ($devices as $device) {
				// A long run stays the only one; a manual run holds no lock.
				if (!$manual) {
					plugin_routerconfigs_renew_lock(time());
				}

				$t = time();
				plugin_routerconfigs_log(__('DEBUG: Attempting download for %s', $device['hostname'], 'routerconfigs'));
				$found = plugin_routerconfigs_download_config($device, $stime, $buffer_debug, $scheduled);

				if ($found) {
					plugin_routerconfigs_log('NOTICE: Download successful for ' . $device['hostname']);
					$passed[] =  ['id' => $device['id'], 'hostname' => $device['hostname'], 'lastfile' => $device['lastfile']];
				} else {
					plugin_routerconfigs_log('NOTICE: Failed to download for ' . $device['hostname']);
					$fmsg = db_fetch_cell_prepared('SELECT lasterror
						FROM plugin_routerconfigs_devices
				                WHERE id = ?',
						[$device['id']]);
					$failed[] = ['hostname' => $device['hostname'], 'lasterror' => $fmsg];
				}
			}

			$success   = cacti_count($devices) - cacti_count($failed);
			$cfailed   = cacti_count($failed);
			$disabled  = db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_routerconfigs_devices WHERE enabled <> \'on\'', []);
			$totalsecs = time() - $stime;

			$notice_level = 'NOTICE:';

			if ($cfailed > 0) {
				$notice_level = 'WARNING:';
			}

			plugin_routerconfigs_log("$notice_level $success Devices Backed Up, $cfailed Devices Failed, $disabled Disabled (ignored) in $totalsecs seconds");

			if ($success != 0 || $cfailed != 0 || $retry != true) {
				// print out failures
				$message = '<html><head><style>
h3 { border-bottom: 1px solid black; padding-bottom: 5px; }
table { border-style: collapse: border: none; }
th { border-bottom: 1px solid gray; }
tr { border-bottom: 1px solid gray; }
td { margin: 5 10 5 10; }
.red { color: #821509; }
.row0 { background-color: #eee; }
.row1 { background-color: #ddd; }
</style></head><body>';
				plugin_routerconfigs_message_title($message, 'Summary');
				plugin_routerconfigs_message($message, __('%s devices backed up successfully.', $success, 'routerconfigs'));
				plugin_routerconfigs_message($message, __('%s devices failed to backup.', $cfailed, 'routerconfigs'));

				if ($disabled > 0) {
					plugin_routerconfigs_message($message, __('%s devices disabled from backup.', $disabled, 'routerconfigs'));
				}

				if (cacti_sizeof($failed)) {
					plugin_routerconfigs_message_devicetable($message, $failed, true);
				}

				if (cacti_sizeof($passed)) {
					plugin_routerconfigs_message_devicetable($message, $passed, false);
				}

				// Optional per-device config diff section (issue #109).
				if (read_config_option('routerconfigs_email_diff') == 'on' && cacti_sizeof($passed)) {
					$diff_patterns = plugin_routerconfigs_parse_exclude_patterns(read_config_option('routerconfigs_email_diff_exclude'));
					$diff_context  = (int) read_config_option('routerconfigs_diff_context');

					if ($diff_context < 1) {
						$diff_context = 3;
					}

					$changed = false;

					foreach ($passed as $pdev) {
						if (!isset($pdev['id'])) {
							continue;
						}

						$diff_text = plugin_routerconfigs_device_config_diff($pdev['id'], $diff_patterns, $diff_context, read_config_option('routerconfigs_email_diff_secrets') != 'on');

						if ($diff_text !== '') {
							if (!$changed) {
								plugin_routerconfigs_message_title($message, 'Configuration Changes');
								$changed = true;
							}

							$message .= '<h4>' . html_escape($pdev['hostname']) . '</h4>';
							$message .= '<pre style="font-family:monospace;white-space:pre-wrap;border:1px solid #ccc;padding:5px;">' . html_escape($diff_text) . '</pre>';
						}
					}

					if (!$changed) {
						plugin_routerconfigs_message($message, __('No configuration changes were detected.', 'routerconfigs'));
					}
				}

				$from_email = read_config_option('routerconfigs_from');
				$from_name  = read_config_option('routerconfigs_name');
				$recipients = plugin_routerconfigs_notification_recipients();

				if (($recipients['to'] != '' || $recipients['bcc'] != '') && $from_email != '') {
					if ($from_name == '') {
						$from_name = __('Config Backups', 'routerconfigs');
					}

					$from    = [0 => $from_email, 1 => $from_name];
					$subject = __('Configuration Backups', 'routerconfigs');

					if ($force) {
						$subject .= __(' - Forced', 'routerconfigs');
					}

					if ($manual) {
						$subject .= __(' - Manual', 'routerconfigs');
					}

					if ($simulate) {
						$subject .= __(' - Simulated', 'routerconfigs');
					}

					if ($scheduled) {
						$subject .= __(' - Scheduled', 'routerconfigs');
					}

					if ($retry) {
						$subject .= __(' - Reattempt', 'routerconfigs');
					}

					if ($cfailed && $success) {
						$subject .= __(': Partial', 'routerconfigs');
					} elseif ($cfailed) {
						$subject .= __(': FAILED', 'routerconfigs');
					}
					$message .= '</body></html>';
					// mailer() rather than send_mail(), which has no Bcc recipients
					mailer($from, $recipients['to'], '', $recipients['bcc'], '', $subject, $message, '', '', '', true);
				}
			}
		}
		// remove old backups
		plugin_routerconfigs_retention();
	}

	$end            = microtime(true);
	$download_stats = sprintf('Time:%01.2f Downloaded:%s Failed:%s', $end - $start, $success, $cfailed);

	plugin_routerconfigs_log(__('STATS: ','routerconfigs') . $download_stats);

	plugin_routerconfigs_stop(cacti_sizeof($filter_devices) == 0);
	// @codeCoverageIgnoreEnd
}

/**
 * Logs a debug line and appends a wrapped HTML paragraph to the running
 * backup-summary email body. Called from plugin_routerconfigs_download()
 * to build up its summary email message.
 *
 * @param string $message Reference, the HTML email body being built up.
 * @param string $text    The message text to log and append.
 *
 * @return void
 */
function plugin_routerconfigs_message(&$message, $text) {
	plugin_routerconfigs_log("DEBUG: $text");
	$message .= "<div>$text</div>";
}

/**
 * Appends an HTML section heading to the running backup-summary email
 * body, optionally with a CSS class (e.g. to highlight a failures
 * section in red). Called from plugin_routerconfigs_download() and
 * plugin_routerconfigs_message_devicetable() to build up the summary
 * email message.
 *
 * @param string $message Reference, the HTML email body being built up.
 * @param string $title   The heading text.
 * @param string $class   An optional CSS class to apply to the heading;
 *                        defaults to ''.
 *
 * @return void
 */
function plugin_routerconfigs_message_title(&$message, $title, $class = '') {
	if ($class > '') {
		$class = " class='$class'";
	}
	$message .= "<h3$class>$title</h3>";
}

/**
 * Appends an HTML table listing devices that succeeded or failed their
 * backup (hostname plus either the last error or last saved filename)
 * to the running backup-summary email body. Called from
 * plugin_routerconfigs_download() once for the failed devices and once
 * for the successful ones.
 *
 * @param string $message Reference, the HTML email body being built up.
 * @param array  $devices The devices to list, each with 'hostname' and
 *                        either 'lasterror' or 'lastfile'.
 * @param bool   $failed  Whether $devices represents failed backups
 *                        (true) or successful ones (false).
 *
 * @return void
 */
function plugin_routerconfigs_message_devicetable(&$message, $devices, $failed) {
	$title = 'Devices that ' . ($failed ? 'failed to backup' : 'backed up');
	plugin_routerconfigs_message_title($message, $title, ($failed ? 'red' : ''));

	if ($failed) {
		$message .= "<table><thead><th>Device</th><th>Reason</th></thead>\n";
	} else {
		$message .= "<table><thead><th>Device</th><th>Filename</th></thead>\n";
	}

	$row = 0;

	foreach ($devices as $device) {
		$message .= '<tr class=\'row' . $row . '\'><td>' . html_escape($device['hostname']) . '</td>';
		$message .= '<td>' . html_escape($failed ? $device['lasterror'] : $device['lastfile']) . '</td>';
		$message .= "</tr>\n";

		$row = ($row + 1) % 2;
	}

	$message .= '</table>';
}

/**
 * Deletes backup files (and their plugin_routerconfigs_backups rows)
 * older than the configured retention period (clamped to the plugin's
 * supported min/max range, defaulting to 30 days if out of range). The
 * newest usable backup of every device in the device list is kept.
 * Called from plugin_routerconfigs_download() after each backup cycle
 * completes.
 *
 * @return void
 *
 * @global array $rc_schedules_retention The supported retention period
 *                                       options (in days), used to
 *                                       clamp/validate the configured
 *                                       value.
 */
function plugin_routerconfigs_retention() {
	global $rc_schedules_retention;

	$backuppath = read_config_option('routerconfigs_backup_path');

	if (!is_dir($backuppath) || strlen($backuppath) < 2 || plugin_routerconfigs_in_webroot($backuppath)) {
		plugin_routerconfigs_log(__('ERROR: Backup Path is not set, is not a directory, or is inside the Cacti directory', 'routerconfigs'));

		return;
	}

	if (plugin_routerconfigs_archive_root() === false) {
		plugin_routerconfigs_log(__('ERROR: Archive Path is not set, not an absolute path, not a directory, or inside the Cacti directory; skipping retention', 'routerconfigs'));

		return;
	}

	$retention_days = array_keys($rc_schedules_retention);
	$min_days       = !empty($retention_days) ? min($retention_days) : 1;
	$max_days       = !empty($retention_days) ? max($retention_days) : 30;
	$days           = read_config_option('routerconfigs_retention');

	if ($days < $min_days || $days > $max_days) {
		plugin_routerconfigs_log(__('WARNING: Retention period \'%s\' is invalid, defaulting to 30 days', $days, 'routerconfigs'));
		$days = 30;
	}

	$time = time() - ($days * 24 * 60 * 60);

	// When enabled, keep aged-out backups that belong to disabled devices or to
	// devices that have been removed, so decommissioned/unreachable equipment
	// keeps its configurations (issue #116).
	if (read_config_option('routerconfigs_retention_keep_inactive') == 'on') {
		$device_filter = ' AND device IN (SELECT id FROM plugin_routerconfigs_devices WHERE enabled = \'on\')';
	} else {
		$device_filter = '';
	}

	// Select the rows to purge once, then delete those exact ids, so the file
	// removal and the row deletion always act on the same snapshot even if a
	// device's enabled state changes between the two statements.
	$backups = db_fetch_assoc_prepared('SELECT id, device, directory, filename
		FROM plugin_routerconfigs_backups
		WHERE btime < ?' . $device_filter,
		[$time]);

	$backups = plugin_routerconfigs_retention_expired(is_array($backups) ? $backups : []);

	if (cacti_sizeof($backups)) {
		$ids    = [];
		$shared = [];

		// Earlier releases could store one file for several backups. Such a file
		// is removed with the last of its rows, not while a kept row needs it.
		$repeated = db_fetch_assoc_prepared('SELECT MIN(directory) AS directory, MIN(filename) AS filename, COUNT(*) AS total
			FROM plugin_routerconfigs_backups
			GROUP BY BINARY directory, BINARY filename
			HAVING COUNT(*) > 1', []);

		if (!is_array($repeated)) {
			return;
		}

		foreach ($repeated as $row) {
			$shared[$row['directory'] . '/' . $row['filename']] = (int) $row['total'];
		}

		foreach ($backups as $backup) {
			$path = plugin_routerconfigs_backup_path($backup, false);
			$name = $backup['directory'] . '/' . $backup['filename'];

			$shared[$name] = ($shared[$name] ?? 1) - 1;

			if ($shared[$name] > 0) {
				plugin_routerconfigs_log('DEBUG: Backup id ' . $backup['id'] . ' shares its file with another backup; the file was not removed');
			} elseif ($path === false) {
				plugin_routerconfigs_log(__('WARNING: Backup id %s is not inside the Archive Path; its file was not removed', $backup['id'], 'routerconfigs'));
			} elseif (is_file($path) || is_link($path)) {
				@unlink($path);
			}

			$ids[] = $backup['id'];
		}

		db_execute_prepared('DELETE FROM plugin_routerconfigs_backups
			WHERE id IN (' . implode(',', array_fill(0, cacti_count($ids), '?')) . ')',
			$ids);
	}
}

/**
 * Takes the newest usable backup of each device out of a list of backups that
 * are older than the retention period. A device that cannot be reached gets no
 * new backup, so its last configuration must not expire. A backup is usable
 * when its file exists in the archive and is not empty. Backups of a device
 * that has been removed from the device list are not kept here. Called from
 * plugin_routerconfigs_retention().
 *
 * @param array<int, array<string, mixed>> $backups The backups that are old enough
 *                                                  to be removed.
 *
 * @return array<int, array<string, mixed>> The backups to remove; none of a device
 *                                          whose backups cannot be read.
 */
function plugin_routerconfigs_retention_expired(array $backups): array {
	$expired = [];

	foreach (array_unique(array_column($backups, 'device')) as $device) {
		$stored = db_fetch_assoc_prepared('SELECT b.id, b.directory, b.filename
			FROM plugin_routerconfigs_backups AS b
			INNER JOIN plugin_routerconfigs_devices AS d
			ON d.id = b.device
			WHERE b.device = ?
			ORDER BY b.btime DESC, b.id DESC',
			[$device]);

		if (!is_array($stored)) {
			continue;
		}

		$keep = 0;

		foreach ($stored as $backup) {
			$path = plugin_routerconfigs_backup_path($backup);

			if ($path !== false && is_file($path) && filesize($path) > 0) {
				$keep = $backup['id'];

				break;
			}
		}

		foreach ($backups as $backup) {
			if ($backup['device'] == $device && $backup['id'] != $keep) {
				$expired[] = $backup;
			}
		}
	}

	return $expired;
}

/**
 * Checks whether a downloaded configuration file's content ends with a
 * recognizable 'end' marker line, used to sanity-check that a backup
 * wasn't truncated. Called from
 * plugin_routerconfigs_download_config() when the device type's
 * 'checkendinconfig' option is enabled.
 *
 * @param string $data The downloaded configuration file content to
 *                     check.
 *
 * @return bool True if the content appears to end with an 'end' marker,
 *              false otherwise.
 */
function plugin_routerconfigs_check_config($data) {
	if (preg_match('/\n[^\w]*end[^\w]*$/',$data)) {
		return true;
	}

	return false;
}

/**
 * Acquires a simple database-backed lock (via the 'settings' table) to
 * prevent overlapping backup runs, treating a lock older than 2 hours as
 * stale and reclaimable. Exits immediately if another run is already in
 * progress and this run isn't forced/simulated. Called from
 * plugin_routerconfigs_download() at the start of a backup cycle.
 *
 * @param bool $force    Whether to acquire the lock even if another run
 *                       appears to be in progress; defaults to false.
 * @param bool $simulate Whether this is a simulated run, which also
 *                       bypasses the lock check; defaults to false.
 *
 * @return void This function either returns normally after acquiring
 *              the lock, or terminates script execution via exit() if
 *              another run holds it.
 *
 * @global array $config Cacti global configuration array; used to
 *                       determine whether to also print (vs. only log)
 *                       status messages.
 */
function plugin_routerconfigs_start($force = false, $simulate = false) {
	global $config;

	if (plugin_routerconfigs_acquire_lock($force || $simulate, time())) {
		return;
	}

	// Another run holds the lock; exit() cannot be exercised in-process.
	// @codeCoverageIgnoreStart
	$running  = (int) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', ['plugin_routerconfigs_running']);
	$datetime = new DateTime();
	$datetime->setTimestamp($running);
	cacti_log(__('WARN: Backup already running since %s',$datetime->format('Y-m-d H:i:s'),'routerconfigs'), plugin_routerconfigs_log_output(),'RCONFIG');
	exit();
	// @codeCoverageIgnoreEnd
}

/**
 * Claims the backup run lock held in the 'settings' table. The lock is
 * free when its timestamp is older than 2 hours; a legacy value of 1 is
 * first converted to the current time, so it still counts as running.
 * Claiming is a single conditional UPDATE, so two runs starting at the
 * same moment cannot both take the lock. Called from
 * plugin_routerconfigs_start().
 *
 * @param bool $force Whether to take the lock even if another run holds
 *                    it (a forced or simulated run).
 * @param int  $now   The current Unix time.
 *
 * @return bool True if this run now holds the lock.
 *
 * @global array $config Cacti global configuration array; used to
 *                       determine whether to also print (vs. only log)
 *                       status messages.
 */
function plugin_routerconfigs_acquire_lock($force, $now) {
	global $config;

	db_execute_prepared('INSERT IGNORE INTO settings (name, value) VALUES (?, ?)', ['plugin_routerconfigs_running', 0]);

	if ($force) {
		db_execute_prepared('UPDATE settings SET value = ? WHERE name = ?', [$now, 'plugin_routerconfigs_running']);
	} else {
		db_execute_prepared('UPDATE settings
			SET value = ?
			WHERE name = ?
			AND value = ?',
			[$now, 'plugin_routerconfigs_running', '1']);

		db_execute_prepared('UPDATE settings
			SET value = ?
			WHERE name = ?
			AND CAST(value AS UNSIGNED) < ?',
			[$now, 'plugin_routerconfigs_running', $now - 7200]);

		if (db_affected_rows() < 1) {
			return false;
		}
	}

	$datetime = new DateTime();
	$datetime->setTimestamp($now);
	cacti_log(__('STATS: Backup now running since %s',$datetime->format('Y-m-d H:i:s'),'routerconfigs'), plugin_routerconfigs_log_output(),'RCONFIG');

	return true;
}

/**
 * Renews the backup run lock, so that it does not go stale while a run with
 * many devices takes longer than the 2 hours after which another run may take
 * it. Called from plugin_routerconfigs_download() for each device.
 *
 * @param int $now The current Unix time.
 *
 * @return void
 */
function plugin_routerconfigs_renew_lock(int $now): void {
	db_execute_prepared('UPDATE settings SET value = ? WHERE name = ?', [$now, 'plugin_routerconfigs_running']);
}

/**
 * Releases the backup run lock acquired by plugin_routerconfigs_start()
 * when $force_stop is true, then terminates the script. Called from
 * plugin_routerconfigs_download() at the end of a backup cycle.
 *
 * @param bool $force_stop Whether to actually clear the run lock before
 *                         exiting.
 *
 * @return void This function always terminates script execution via
 *              exit() and therefore never returns.
 */
function plugin_routerconfigs_stop($force_stop) {
	if ($force_stop) {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['plugin_routerconfigs_running', 0]);
	}
	exit();
}

/**
 * Ensures a directory path string ends with a trailing slash. Called
 * throughout the backup flow when building file paths from a configured
 * directory.
 *
 * @param string $dir The directory path to normalize.
 *
 * @return string The path with a trailing slash appended, if it didn't
 *                already have one.
 */
function plugin_routerconfigs_dir($dir) {
	if (strlen($dir) && $dir[strlen($dir) - 1] != '/') {
		$dir .= '/';
	}

	return $dir;
}

/**
 * Reduce a value to a single, safe filename component for use under the
 * configured backup or archive directory.
 *
 * A device backup file is named from device- and device-output-controlled
 * values (the device hostname, or a name parsed from the configuration).
 * Such a value must never introduce a directory separator, a NUL byte, or a
 * parent-directory reference, or the backup read, write, or removal could
 * act on a file outside the backup root.
 *
 * @param string $name The candidate filename component.
 *
 * @return string|false The value unchanged when it is a safe single
 *                      component, or false when it must be rejected.
 */
function plugin_routerconfigs_safe_name($name) {
	$name = (string) $name;

	if ($name === '' || $name[0] === '.' || str_contains($name, '..')) {
		return false;
	}

	if (strpbrk($name, "/\\\0") !== false) {
		return false;
	}

	return $name;
}

/**
 * Contain the per-device backup subdirectory within the configured backup
 * and archive roots.
 *
 * The device 'directory' field may name nested subdirectories, but it must
 * stay relative to the root: a leading separator or any '..' component would
 * let a backup be written outside it. The value is returned normalised to
 * forward slashes with any leading separators removed.
 *
 * @param string $dir The device 'directory' field.
 *
 * @return string|false The contained relative subdirectory (possibly empty),
 *                      or false when it escapes the root.
 */
function plugin_routerconfigs_safe_subdir($dir) {
	$dir = (string) $dir;

	if (str_contains($dir, "\0")) {
		return false;
	}

	$dir = str_replace('\\', '/', $dir);
	$dir = ltrim($dir, '/');

	foreach (explode('/', $dir) as $part) {
		if ($part === '..') {
			return false;
		}
	}

	return $dir;
}

/**
 * Checks that a device name is made only of hostname/IP address characters
 * (letters, digits, '.', '-', '_', ':' and inner spaces, as produced when a
 * Cacti device description is imported), starts with a letter or digit and
 * contains no '..' sequence. The name is later used as a backup file name,
 * so path separators, NUL bytes and traversal sequences are never allowed.
 *
 * @param mixed $hostname The device hostname to check.
 *
 * @return bool True when the name is acceptable.
 */
function plugin_routerconfigs_valid_hostname($hostname) {
	if (!is_string($hostname) || strlen($hostname) > 255) {
		return false;
	}

	return preg_match('/^[A-Za-z0-9][A-Za-z0-9._: -]*$/D', $hostname) === 1 && !str_contains($hostname, '..');
}

/**
 * Returns a device name that is safe to append to a backup directory path,
 * or false when it could point outside that directory. Rows saved before
 * hostname validation existed are checked here as well, since the stored
 * value is used to build the path that is unlinked and written.
 *
 * @param mixed $hostname The stored device hostname.
 *
 * @return string|false The name unchanged when it is a single plain path
 *                      component, otherwise false.
 */
function plugin_routerconfigs_backup_filename($hostname) {
	if (!is_string($hostname) || str_contains($hostname, '..')) {
		return false;
	}

	return plugin_routerconfigs_safe_name($hostname);
}

/**
 * Returns the configured archive directory, the root every stored backup
 * lives under, or false when it is unset, relative, not an existing
 * directory, or inside the Cacti directory the web server serves. A relative or empty value would otherwise be resolved against
 * the current working directory, such as Cacti's web root.
 *
 * @return string|false The resolved archive directory with a trailing
 *                      separator, or false when it is not usable.
 */
function plugin_routerconfigs_archive_root() {
	$path = trim((string) read_config_option('routerconfigs_archive_path'));

	$resolved = strlen($path) >= 2 && preg_match('~^(/|[A-Za-z]:[\\\\/])~', $path) && is_dir($path) ? realpath($path) : false;

	// Archived configurations must never be served by the web server.
	if ($resolved === false || plugin_routerconfigs_in_webroot($resolved)) {
		return false;
	}

	return rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
}

/**
 * Whether a backup destination directory lies inside the archive root and
 * outside the Cacti directory, following symbolic links. The destination
 * may not exist yet, so its deepest existing ancestor is checked, and the
 * caller checks again once the directory has been created. This covers the
 * dated and per-device folders added below the archive root, which could
 * otherwise reach the web server's directory or follow a link out.
 *
 * @param string $path The destination directory.
 * @param string $root The archive root from plugin_routerconfigs_archive_root().
 *
 * @return bool True when the destination is contained.
 */
function plugin_routerconfigs_archive_dir_contained($path, $root) {
	$check = rtrim((string) $path, '/' . DIRECTORY_SEPARATOR);

	while (!file_exists($check) && dirname($check) !== $check) {
		$check = dirname($check);
	}

	$real = realpath($check);

	return $real !== false
		&& str_starts_with(rtrim($real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $root)
		&& !plugin_routerconfigs_in_webroot($real);
}

/**
 * Whether a directory is the Cacti installation directory or lies beneath
 * it, where the web server could serve its files without a login. The TFTP
 * backup and archive directories hold device configurations, and a TFTP
 * server that can create files there would let anyone upload a script.
 *
 * @param string $path The directory to check.
 *
 * @return bool True when the directory is inside the Cacti directory.
 */
function plugin_routerconfigs_in_webroot($path) {
	global $config;

	$base     = realpath((string) ($config['base_path'] ?? ''));
	$resolved = realpath((string) $path);

	if ($base === false || $resolved === false) {
		return false;
	}

	$base = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

	return str_starts_with(rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $base);
}

/**
 * Checks a device address or TFTP server value: an IPv4 or IPv6 literal
 * (including compressed forms such as '::1'), or a host name made only of
 * letters, digits, '.', ':', '-' and '_', at most 128
 * characters. The values are connected to and typed into device commands,
 * so whitespace and control characters such as a newline are refused.
 *
 * @param mixed $address The value to check.
 *
 * @return bool True when the value is a usable address.
 */
function plugin_routerconfigs_valid_address($address) {
	if (!is_string($address) || strlen($address) > 128) {
		return false;
	}

	// IP literals, including compressed IPv6 such as '::1', are always valid.
	if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
		return true;
	}

	return preg_match('/^[A-Za-z0-9][A-Za-z0-9.:_-]*$/D', $address) === 1;
}

/**
 * Creates a private staging directory (mode 0700, owned by the poller)
 * inside $parent. The TFTP backup directory is often writable by other
 * users, who could swap a file for a symbolic link between a check and its
 * use; inside the staging directory no one else can replace an entry.
 * mkdir() fails rather than reusing an existing path.
 *
 * @param string $parent The directory to create the staging directory in.
 *
 * @return string|false The staging directory path, or false on failure.
 */
function plugin_routerconfigs_staging_dir($parent) {
	if (!is_dir($parent) || !is_writable($parent)) {
		return false;
	}

	$dir = rtrim($parent, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.rc-stage-' . bin2hex(random_bytes(8));

	return @mkdir($dir, 0700) ? $dir : false;
}

/**
 * Reserves an unused name in an archive directory for a new backup, so that
 * no backup ever replaces another one. The name is the device name and the
 * time to the minute. When a file or a stored backup already has that name,
 * for example because two devices report the same host name, the device id
 * is added, and then a number. The empty file that reserves the name is
 * created exclusively, so a concurrent run cannot get the same one; the
 * caller renames the finished backup over it or removes it.
 *
 * @param string     $directory The archive directory, with a trailing slash.
 * @param string     $name      The device name and time.
 * @param int|string $device_id The device id.
 *
 * @return string|false The reserved path, or false when no file could be
 *                      created.
 */
function plugin_routerconfigs_archive_reserve($directory, $name, $device_id) {
	if (!is_dir($directory) || !is_writable($directory)) {
		return false;
	}

	clearstatcache();

	for ($i = 0; $i < 100; $i++) {
		$path = $directory . $name . ($i > 0 ? '-' . $device_id : '') . ($i > 1 ? '-' . $i : '');

		// A row whose file is gone keeps its name, or it would show this backup.
		// The name holds the time, so only recent rows can have it: two hours
		// cover the hour that repeats when daylight saving time ends.
		$used = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM plugin_routerconfigs_backups
			WHERE directory = ?
			AND filename = ?
			AND btime > ?',
			[dirname($path), basename($path), time() - 7200]);

		// Mode 'x' fails when another run has created the file since the check.
		$file = $used > 0 || file_exists($path) || is_link($path) ? false : @fopen($path, 'x');

		if ($file !== false) {
			fclose($file);

			return $path;
		}
	}

	return false;
}

/**
 * Moves a finished file out of a staging directory to $destination,
 * restricting it to the poller (mode 0600) first. A file created with the
 * default umask is readable by other users, and the staging directory's
 * own 0700 mode no longer protects it once it is moved.
 *
 * @param string   $file        The staged file.
 * @param string   $destination The final path.
 * @param int|null $mode        The mode to set first, or null to keep the
 *                              file's umask-based mode; defaults to 0600.
 *
 * @return bool True if the file was restricted and moved into place.
 */
function plugin_routerconfigs_staging_publish($file, $destination, ?int $mode = 0600) {
	return is_file($file) && ($mode === null || @chmod($file, $mode)) && @rename($file, $destination);
}

/**
 * Removes a staging directory created by plugin_routerconfigs_staging_dir()
 * together with the entries left in it.
 *
 * @param string|false $dir The staging directory, or false for none.
 *
 * @return void
 */
function plugin_routerconfigs_staging_remove($dir) {
	if ($dir === false || !is_dir($dir) || is_link($dir)) {
		return;
	}

	foreach (scandir($dir) ?: [] as $entry) {
		if ($entry !== '.' && $entry !== '..') {
			@unlink($dir . DIRECTORY_SEPARATOR . $entry);
		}
	}

	@rmdir($dir);
}

/**
 * Resolves a stored backup row to a file path, only when its directory is
 * the configured archive directory or one beneath it and its filename is a
 * single plain file name. The directory and filename come from the
 * plugin_routerconfigs_backups table, so they are checked again before a
 * backup is read or removed.
 *
 * For reading, the canonical path of an existing file inside the archive is
 * returned, so a link cannot be swapped between the check and the read. For
 * removal ($for_read false) the file need not exist and the row's own path
 * is returned, so retention removes a link itself rather than its target.
 *
 * @param array $backup   A backup row with 'directory' and 'filename'.
 * @param bool  $for_read Whether the path will be read; defaults to true.
 *
 * @return string|false The contained file path, or false when the row is
 *                      incomplete, points outside the archive directory,
 *                      or, for reading, the file does not exist.
 */
function plugin_routerconfigs_backup_path(array $backup, bool $for_read = true) {
	if (!isset($backup['directory']) || !isset($backup['filename'])) {
		return false;
	}

	$root     = plugin_routerconfigs_archive_root();
	$filename = plugin_routerconfigs_safe_name($backup['filename']);

	if ($root === false || $filename === false) {
		return false;
	}

	$dir = realpath((string) $backup['directory']);

	if ($dir === false || !is_dir($dir)) {
		return false;
	}

	$dir = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

	// An archive root above Cacti must still never reach into Cacti itself.
	if (!str_starts_with($dir, $root) || plugin_routerconfigs_in_webroot($dir)) {
		return false;
	}

	$path     = $dir . $filename;
	$resolved = realpath($path);

	// A symlink inside the archive must not lead back out of it.
	if ($resolved !== false && (!str_starts_with($resolved, $root) || plugin_routerconfigs_in_webroot(dirname($resolved)))) {
		return false;
	}

	if ($for_read) {
		return $resolved;
	}

	return $path;
}

/**
 * Whether the current request was sent with the POST method. Pages call
 * this before a state-changing action, since Cacti's CSRF check only covers
 * POST requests.
 *
 * @return bool True for a POST request.
 */
function plugin_routerconfigs_is_post() {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/**
 * Returns a usable rows-per-page value for a list page. A value below 1,
 * such as the -1 'Default' choice or a crafted 0, falls back to Cacti's
 * 'num_rows_table' setting, and then to 30.
 *
 * @param mixed $rows The requested rows per page.
 *
 * @return int The rows per page, at least 1.
 */
function plugin_routerconfigs_page_rows($rows) {
	$rows = (int) $rows;

	if ($rows < 1) {
		$rows = (int) read_config_option('num_rows_table');
	}

	return $rows < 1 ? 30 : $rows;
}

/**
 * Returns a usable page number for a list page, at least 1, so the
 * LIMIT offset can never be negative.
 *
 * @param mixed $page The requested page number.
 *
 * @return int The page number.
 */
function plugin_routerconfigs_page_number($page) {
	return max(1, (int) $page);
}

/**
 * Resolve the TFTP server a device should copy its configuration to,
 * preferring the device's own 'tftpserver' value and falling back to the
 * global routerconfigs_tftpserver when the device does not define one
 * (issue #133).
 *
 * @param array       $device  The device row (may contain 'tftpserver').
 * @param string|null $default The global default; read from the plugin
 *                            settings when null.
 *
 * @return string The TFTP server address to use; empty when neither the
 *               device nor the global default is set.
 */
function plugin_routerconfigs_device_tftpserver($device, $default = null) {
	if (is_array($device) && isset($device['tftpserver']) && trim($device['tftpserver']) != '') {
		return trim($device['tftpserver']);
	}

	$default ??= read_config_option('routerconfigs_tftpserver');

	return trim((string) $default);
}

/**
 * Returns a device type's capture command, the command whose output is
 * saved as the configuration instead of asking the device to copy it to a
 * TFTP server (for example '/export' on MikroTik RouterOS). Called from
 * PHPSsh and plugin_routerconfigs_download_config() to decide how a
 * device's configuration is obtained.
 *
 * @param mixed $devicetype The device type row; anything else is treated
 *                          as having no capture command.
 *
 * @return string The trimmed command, or '' when the device type has none
 *                and the configuration is copied to a TFTP server.
 */
function plugin_routerconfigs_capture_command($devicetype) {
	if (!is_array($devicetype) || !isset($devicetype['capturecmd'])) {
		return '';
	}

	return trim((string) $devicetype['capturecmd']);
}

/**
 * Whether a device would copy its configuration to a TFTP server but has
 * none to copy to. A device type with a capture command never uses TFTP, so
 * it needs no TFTP server; any other device needs its own or the global one.
 * Called from plugin_routerconfigs_download_config() so that only the
 * devices that need a TFTP server are failed when none is set.
 *
 * @param array $device     The device row (may contain 'tftpserver').
 * @param array $devicetype The device type row.
 *
 * @return bool True if the device needs a TFTP server and none is set.
 */
function plugin_routerconfigs_tftp_missing($device, $devicetype) {
	return plugin_routerconfigs_capture_command($devicetype) === '' &&
		strlen(plugin_routerconfigs_device_tftpserver($device)) < 2;
}

/**
 * Import (add) a Cacti device into RouterConfigs for backup, modelling the new
 * RouterConfigs device on the Cacti device: its description seeds the
 * RouterConfigs name and its hostname seeds the address. A device already
 * linked to the given Cacti host is rejected as a duplicate, and one whose
 * hostname fails plugin_routerconfigs_valid_address() is not added. A
 * per-device message is raised for the add, each rejection, or a
 * lookup/save failure (issue #133, closes #115).
 *
 * @param int $host_id The Cacti host id to import.
 *
 * @return int|false The new RouterConfigs device id, or false when the host
 *                  was not found, is already present, has an unusable
 *                  address, or could not be saved.
 */
function plugin_routerconfigs_import_cacti_device($host_id) {
	$host = db_fetch_row_prepared('SELECT id, description, hostname
		FROM host
		WHERE id = ?',
		[$host_id]);

	if (!cacti_sizeof($host)) {
		raise_message('rc_import_' . $host_id, __('Cacti Device id %s was not found; not added to RouterConfigs.', $host_id, 'routerconfigs'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	$name = trim((string) $host['description']) != '' ? $host['description'] : $host['hostname'];

	// hostname is later used verbatim as a backup/archive filename component
	// (plugin_routerconfigs_download_config()), so strip path separators, NUL
	// bytes and traversal sequences from the imported Cacti description/name.
	$name = str_replace(['/', '\\', "\0"], '_', (string) $name);
	$name = preg_replace('/\.{2,}/', '.', $name);
	$name = trim($name);

	if ($name === '') {
		$name = 'host_' . $host['id'];
	}

	$existing = db_fetch_cell_prepared('SELECT id
		FROM plugin_routerconfigs_devices
		WHERE host_id = ?',
		[$host['id']]);

	if (!empty($existing)) {
		raise_message('rc_import_' . $host['id'], __esc('Device \'%s\' is already in RouterConfigs; skipped.', $name, 'routerconfigs'), MESSAGE_LEVEL_WARN);

		return false;
	}

	// The same check as a device saved from the edit form: an empty Cacti
	// hostname would make the transports connect to 127.0.0.1.
	$address = trim((string) $host['hostname']);

	if (!plugin_routerconfigs_valid_address($address)) {
		raise_message('rc_import_' . $host['id'], __esc('Device \'%s\' was not added to RouterConfigs: its Cacti hostname \'%s\' is not a valid IP address or host name.', $name, $address, 'routerconfigs'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	// A direct INSERT IGNORE rather than sql_save(): Cacti's sql_save() issues
	// INSERT ... ON DUPLICATE KEY UPDATE, so an import that won the race after
	// the pre-check above would overwrite that existing device's name, address
	// and enabled flag. INSERT IGNORE instead lets the unique host_id index
	// reject the duplicate, leaving the existing row untouched. The device is
	// imported disabled: it still has no account or device type, so enabling it
	// now would make every scheduled poll fail until an operator finishes setup.
	db_execute_prepared('INSERT IGNORE INTO plugin_routerconfigs_devices
		(host_id, enabled, hostname, ipaddress, sched_type, recur_every)
		VALUES (?, ?, ?, ?, ?, ?)',
		[$host['id'], '', $name, $address, SCHEDULE_DAILY, 1]);

	if (db_affected_rows() > 0) {
		$id = db_fetch_insert_id();

		raise_message('rc_import_' . $host['id'], __esc('Device \'%s\' added to RouterConfigs (disabled until an account and device type are set).', $name, 'routerconfigs'), MESSAGE_LEVEL_INFO);

		return $id;
	}

	// INSERT IGNORE created no row. If a row for this host now exists it was
	// created by a concurrent import and rejected by the unique host_id index,
	// which is the skipped (duplicate) outcome rather than a hard failure.
	if (!empty(db_fetch_cell_prepared('SELECT id
		FROM plugin_routerconfigs_devices
		WHERE host_id = ?',
		[$host['id']]))) {
		raise_message('rc_import_' . $host['id'], __esc('Device \'%s\' is already in RouterConfigs; skipped.', $name, 'routerconfigs'), MESSAGE_LEVEL_WARN);

		return false;
	}

	raise_message('rc_import_' . $host['id'], __esc('Failed to add Device \'%s\' to RouterConfigs.', $name, 'routerconfigs'), MESSAGE_LEVEL_ERROR);

	return false;
}

/**
 * Turns an operator-supplied regular expression (written without
 * delimiters, as in the device type and settings forms) into a delimited
 * PCRE pattern, or returns null when it does not compile. An unescaped '/'
 * is escaped so it cannot end the pattern early, while an already escaped
 * '\/' is kept as it is. Compiling is checked without emitting a warning,
 * and results are cached per request so a pattern applied to every line of
 * a configuration is checked once. Shared by
 * PHPShellConnection::ProcessLoginPrompts(), save_devicetypes() and
 * plugin_routerconfigs_diff_exclude_lines().
 *
 * @param string $pattern The regular expression without delimiters.
 * @param string $flags   The pattern modifiers, e.g. 'i'.
 *
 * @return string|null The delimited pattern, or null if it is invalid.
 */
function plugin_routerconfigs_regex(string $pattern, string $flags = 'i'): ?string {
	static $cache = [];

	$key = $flags . '/' . $pattern;

	if (array_key_exists($key, $cache)) {
		return $cache[$key];
	}

	$escaped = '';
	$length  = strlen($pattern);

	for ($i = 0; $i < $length; $i++) {
		$char = $pattern[$i];

		if ($char === '\\' && $i + 1 < $length) {
			$escaped .= $char . $pattern[++$i];
		} elseif ($char === '/') {
			$escaped .= '\\/';
		} else {
			$escaped .= $char;
		}
	}

	$regex = '/' . $escaped . '/' . $flags;

	// preg_match() reports a pattern that does not compile with a warning
	// and false; swallow only that warning, for this one call.
	set_error_handler(fn() => true);

	try {
		$valid = preg_match($regex, '') !== false;
	} finally {
		restore_error_handler();
	}

	// The patterns come from a handful of settings, so this stays small; the
	// bound only guards a long-running process against unbounded growth.
	if (cacti_sizeof($cache) >= 256) {
		$cache = [];
	}

	$cache[$key] = $valid ? $regex : null;

	return $cache[$key];
}

/**
 * Lists the Post-Login Prompts whose prompt is not a valid regular
 * expression, so save_devicetypes() can reject them instead of storing a
 * prompt that would never match.
 *
 * @param string|null $text The configured prompt/response text.
 *
 * @return array<int, string> The invalid prompts, in order.
 */
function plugin_routerconfigs_invalid_login_prompts($text): array {
	$invalid = [];

	foreach (plugin_routerconfigs_parse_login_prompts($text) as $entry) {
		if (plugin_routerconfigs_regex($entry['prompt']) === null) {
			$invalid[] = $entry['prompt'];
		}
	}

	return $invalid;
}

/**
 * Parses a device type's Post-Login Prompts text (one "prompt|response"
 * pair per line) into an ordered list of ['prompt' => regex,
 * 'response' => string] entries. Blank lines and lines without a '|'
 * separator are ignored, as is any line whose prompt side is empty. A
 * response of '<CR>' (case-insensitive) or an empty response is
 * normalized to '' meaning "send only a carriage return". Called from
 * PHPShellConnection::ProcessLoginPrompts() to answer device-specific
 * prompts that appear right after login (e.g. "Press any key to
 * continue", a stacked-switch selection) before the copy-to-TFTP command.
 *
 * @param string|null $text The configured prompt/response text.
 *
 * @return array<int, array<string, string>> The parsed prompt/response
 *                                           entries.
 */
function plugin_routerconfigs_parse_login_prompts($text): array {
	$entries = [];

	foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
		$line = trim($line);

		if ($line === '' || !str_contains($line, '|')) {
			continue;
		}

		[$prompt, $response] = explode('|', $line, 2);

		$prompt   = trim($prompt);
		$response = trim($response);

		if ($prompt === '') {
			continue;
		}

		if (strcasecmp($response, '<CR>') === 0) {
			$response = '';
		}

		$entries[] = ['prompt' => $prompt, 'response' => $response];
	}

	return $entries;
}

/**
 * Determines whether a configuration payload is text (not binary) and so
 * safe to diff and embed in an Email. A NUL byte is treated as the binary
 * marker, matching how most tools distinguish text from binary content.
 *
 * @param string|null $content The configuration content.
 *
 * @return bool True when the content is text, false when it looks binary.
 */
function plugin_routerconfigs_is_text_config($content): bool {
	return !str_contains((string) $content, "\0");
}

/**
 * Splits a stored configuration into lines for a comparison, whatever its
 * line endings are. Earlier releases added a carriage return to each line
 * they archived, so a line of an older backup can end with two of them.
 *
 * @param string $content The configuration content.
 *
 * @return array<int, string> The lines without their line endings.
 */
function plugin_routerconfigs_config_lines(string $content): array {
	return explode("\n", preg_replace('/\r+\n/', "\n", $content) ?? $content);
}

/**
 * Parses the Diff Exclude Patterns setting (one regular expression per
 * line) into a list of non-empty trimmed patterns, dropping blank lines.
 *
 * @param string|null $text The configured exclude-patterns text.
 *
 * @return array<int, string> The parsed patterns.
 */
function plugin_routerconfigs_parse_exclude_patterns($text): array {
	$patterns = [];

	foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
		$line = trim($line);

		if ($line !== '') {
			$patterns[] = $line;
		}
	}

	return $patterns;
}

/**
 * Returns the volatile-line patterns that are always removed before two
 * backups are compared, because they change on every backup without a
 * configuration change. The Cisco IOS lines follow Oxidized's IOS model
 * and the NX-OS lines its NX-OS model (lib/oxidized/model/ios.rb and
 * nxos.rb).
 *
 * @return array<int, string> The patterns, without delimiters.
 */
function plugin_routerconfigs_diff_volatile_patterns(): array {
	return [
		'^! (Last|No) configuration change (at|since)',
		'^! NVRAM config last updated at',
		'^ntp clock-period ',
		'^Current configuration : ',
		'^!Time:',
		'^!Running configuration last done at:',
	];
}

/**
 * Removes configuration lines matching any of the supplied exclude
 * patterns (each a case-insensitive regular expression, matched anywhere
 * in the line unless anchored with ^ or $) before a diff is computed, so
 * volatile lines such as timestamps or serial numbers do not show up as
 * changes. Patterns are compiled by plugin_routerconfigs_regex(), and one
 * that is not a valid regular expression is ignored rather than fatal.
 *
 * @param array $lines     The configuration lines.
 * @param array $patterns  The exclude patterns.
 * @param bool  $keep_keys Whether to keep the input keys instead of
 *                         re-indexing; defaults to false.
 *
 * @return array<int, string> The filtered lines.
 */
function plugin_routerconfigs_diff_exclude_lines(array $lines, array $patterns, bool $keep_keys = false): array {
	$valid = [];

	foreach ($patterns as $pattern) {
		$regex = plugin_routerconfigs_regex((string) $pattern);

		if ($regex !== null) {
			$valid[] = $regex;
		}
	}

	if (!cacti_sizeof($valid)) {
		return $keep_keys ? $lines : array_values($lines);
	}

	$kept = [];

	foreach ($lines as $index => $line) {
		$exclude = false;

		foreach ($valid as $regex) {
			if (preg_match($regex, (string) $line) === 1) {
				$exclude = true;

				break;
			}
		}

		if (!$exclude) {
			$kept[$index] = $line;
		}
	}

	return $keep_keys ? $kept : array_values($kept);
}

/**
 * Hides secrets in a whole configuration, failing closed, and returns one
 * redacted line for each input line, with the same keys. The configuration
 * must be passed from its first line, because multi-line secrets are
 * tracked from where they open. The comparison runs on the raw lines, so
 * hiding too much never hides a change.
 *
 * - A multi-line secret is a PEM block from -----BEGIN to -----END, a
 *   'certificate [ca|self-signed] <serial>' or bare 'key-string' block up
 *   to 'quit', or a value left open by an odd number of unescaped double
 *   or single quotes up to the line that closes it. The state after each
 *   line is worked out from the whole line, so a line that closes one
 *   block and opens another stays hidden. Every line inside a block is
 *   replaced, keeping only its indentation; only a bare 'quit' or
 *   -----END line that leaves no block open is shown. A block that never
 *   ends hides the rest of the configuration, and $unclosed is set to the
 *   line number where it opened.
 * - Outside a block, a row of 8-digit hex words or a base64 run of 40 or
 *   more characters is hidden, and a line that opens a block, holds a
 *   -----BEGIN marker, or contains
 *   a secret-like word anywhere (passw, passphrase, pwd, secret, psk, key,
 *   community, md5, authentication, credential, token, private, mgmt-user,
 *   encrypted, hash, cipher or ENC), and
 *   any 'snmp-server host', 'snmp-server user' or 'snmpv3 user' line, is
 *   reduced to its indentation and leading word.
 *
 * Values are not parsed, so no value syntax can slip through. This hides
 * many harmless lines ('description key account' becomes 'description
 * <secret hidden>'), which is accepted.
 *
 * @param array<int, string> $lines    The configuration lines, in order.
 * @param int|null           $unclosed Reference, set to the 1-based line
 *                                     number of a block still open at the
 *                                     end, or 0.
 *
 * @return array<int, string> The redacted lines.
 */
function plugin_routerconfigs_redact_lines(array $lines, ?int &$unclosed = null): array {
	$hidden = '<secret hidden>';
	$state  = ['"' => false, "'" => false, 'pem' => false, 'quit' => false];
	$opened = 0;
	$number = 0;

	foreach ($lines as $index => $line) {
		$line     = (string) $line;
		$before   = $state;
		$in_block = in_array(true, $before, true);
		$number++;

		preg_match('/^(\s*)([A-Za-z][\w-]*)?(.*)$/s', $line, $match);

		// A quote preceded by an even number of backslashes is unescaped.
		foreach (['"', "'"] as $quote) {
			if (preg_match_all('/(?<!\\\\)(?:\\\\\\\\)*' . $quote . '/', $line) % 2 === 1) {
				$state[$quote] = !$state[$quote];
			}
		}

		$begin = strrpos($line, '-----BEGIN');
		$end   = strrpos($line, '-----END');

		if ($begin !== false || $end !== false) {
			$state['pem'] = $begin !== false && ($end === false || $begin > $end);
		}

		$bare_quit = (bool) preg_match('/^\s*quit\s*$/i', $line);

		if ($state['quit'] && $bare_quit) {
			$state['quit'] = false;
		}

		if (preg_match('/^\s*(?:certificate(?:\s+(?:ca|self-signed))?\s+[0-9a-f]+|key-string)\s*$/i', $line)) {
			$state['quit'] = true;
		}

		$open = in_array(true, $state, true);

		if ($open && $state !== $before) {
			$opened = $number;
		}

		if ($in_block) {
			$bare = ($before['quit'] && $bare_quit) || ($before['pem'] && preg_match('/^\s*-----END[^-]*-----\s*$/', $line));

			$lines[$index] = ($bare && !$open) ? $line : $match[1] . $hidden;
		} elseif (preg_match('/^\s*(?:[0-9a-f]{8}\s*){2,}$|^\s*[A-Za-z0-9+\/]{40,}={0,2}\s*$/i', $line)) {
			$lines[$index] = $match[1] . $hidden;
		} elseif (trim($match[3]) !== '' && ($open || $begin !== false
			|| preg_match('/passw|passphrase|pwd|secret|psk|key|community|md5|authentication|credential|token|private|mgmt-user|encrypted|hash|cipher|\bENC\s|^\s*snmp-server\s+(?:host|user)\s|^\s*snmpv3\s+user\s/i', $line))) {
			$lines[$index] = $match[1] . (string) ($match[2] ?? '') . (($match[2] ?? '') === '' ? '' : ' ') . $hidden;
		}
	}

	$unclosed = in_array(true, $state, true) ? $opened : 0;

	return $lines;
}

/**
 * Renders unified diff hunks from grouped opcodes computed on the raw
 * lines, printing the redacted form of each line instead. A replaced line
 * whose redacted form did not change is marked '(changed)', so a changed
 * secret still shows up without its value. Called from
 * plugin_routerconfigs_config_unified_diff().
 *
 * @param array<int, array<int, array<int, int>>> $hunks Grouped opcodes,
 *                                                       each [op, i1, i2,
 *                                                       j1, j2] with the
 *                                                       jfcherng op values.
 * @param array<int, string> $raw1  The previous raw lines.
 * @param array<int, string> $raw2  The new raw lines.
 * @param array<int, string> $show1 The previous lines to print.
 * @param array<int, string> $show2 The new lines to print.
 *
 * @return string The unified diff text.
 */
function plugin_routerconfigs_render_hunks(array $hunks, array $raw1, array $raw2, array $show1, array $show2): string {
	$out = '';

	foreach ($hunks as $hunk) {
		$hunk = array_values($hunk);
		$last = cacti_count($hunk) - 1;
		$i1   = $hunk[0][1];
		$i2   = $hunk[$last][2];
		$j1   = $hunk[0][3];
		$j2   = $hunk[$last][4];

		$out .= '@@ -' . ($i1 === $i2 ? $i1 : $i1 + 1) . ($i2 - $i1 === 1 ? '' : ',' . ($i2 - $i1))
			. ' +' . ($j1 === $j2 ? $j1 : $j1 + 1) . ($j2 - $j1 === 1 ? '' : ',' . ($j2 - $j1)) . " @@\n";

		foreach ($hunk as [$op, $a1, $a2, $b1, $b2]) {
			for ($i = $a1; $i < $a2; $i++) {
				$out .= ($op === 1 ? ' ' : '-') . ($show1[$i] ?? '') . "\n";
			}

			if ($op === 1) {
				continue;
			}

			for ($j = $b1; $j < $b2; $j++) {
				$i       = $a1 + $j - $b1;
				$changed = $i < $a2 && ($show1[$i] ?? '') === ($show2[$j] ?? '') && ($raw1[$i] ?? '') !== ($raw2[$j] ?? '');
				$out    .= '+' . ($show2[$j] ?? '') . ($changed ? ' (changed)' : '') . "\n";
			}
		}
	}

	return $out;
}

/**
 * Converts the edits of a Horde Text_Diff into grouped opcodes in the form
 * plugin_routerconfigs_render_hunks() takes, with $context unchanged lines
 * around each change, as Python difflib groups them.
 *
 * @param array $edits   The Horde_Text_Diff_Op_* edits.
 * @param int   $context The number of context lines.
 *
 * @return array<int, array<int, array<int, int>>> The grouped opcodes.
 */
function plugin_routerconfigs_horde_hunks(array $edits, int $context): array {
	$ops = [];
	$i   = 0;
	$j   = 0;

	foreach ($edits as $edit) {
		$n1 = $edit->norig();
		$n2 = $edit->nfinal();

		if ($edit instanceof Horde_Text_Diff_Op_Copy) {
			$op = 1;
		} else {
			$op = $n1 && $n2 ? 8 : ($n1 ? 2 : 4);
		}

		$ops[] = [$op, $i, $i + $n1, $j, $j + $n2];
		$i    += $n1;
		$j    += $n2;
	}

	if (!cacti_sizeof($ops)) {
		return [];
	}

	$last = cacti_count($ops) - 1;

	if ($ops[0][0] === 1) {
		$ops[0][1] = max($ops[0][1], $ops[0][2] - $context);
		$ops[0][3] = max($ops[0][3], $ops[0][4] - $context);
	}

	if ($ops[$last][0] === 1) {
		$ops[$last][2] = min($ops[$last][2], $ops[$last][1] + $context);
		$ops[$last][4] = min($ops[$last][4], $ops[$last][3] + $context);
	}

	$groups = [];
	$group  = [];

	foreach ($ops as [$op, $a1, $a2, $b1, $b2]) {
		if ($op === 1 && $a2 - $a1 > 2 * $context) {
			$group[]  = [1, $a1, $a1 + $context, $b1, $b1 + $context];
			$groups[] = $group;
			$group    = [];
			$a1       = $a2 - $context;
			$b1       = $b2 - $context;
		}

		$group[] = [$op, $a1, $a2, $b1, $b2];
	}

	if (!(cacti_count($group) === 1 && $group[0][0] === 1)) {
		$groups[] = $group;
	}

	return $groups;
}

/**
 * Renders a unified text diff of two configurations (arrays of lines),
 * preferring the jfcherng/php-diff library bundled with Cacti core
 * (1.2.32+) and falling back to the Horde Text_Diff library shipped with
 * this plugin on older releases. Returns an empty string when the two
 * inputs are identical. Called when building the backup Email's per-device
 * diff section.
 *
 * @param array      $lines1  The previous configuration lines.
 * @param array      $lines2  The new configuration lines.
 * @param int        $context The number of unchanged context lines to show;
 *                            defaults to 3.
 * @param array|null $shown   Optional [previous, new] lines to print in
 *                            place of $lines1 and $lines2, aligned with
 *                            them; the comparison still uses the raw lines.
 *
 * @return string The unified diff text, or '' when there is no difference.
 */
function plugin_routerconfigs_config_unified_diff(array $lines1, array $lines2, int $context = 3, ?array $shown = null): string {
	if ($context < 1) {
		$context = 3;
	}

	if (class_exists(\Jfcherng\Diff\Differ::class)) {
		$differ = new \Jfcherng\Diff\Differ($lines1, $lines2, [
			'context'          => $context,
			'ignoreWhitespace' => false,
			'ignoreCase'       => false,
		]);

		if (!cacti_sizeof($differ->getGroupedOpcodes())) {
			return '';
		}

		if ($shown !== null) {
			return plugin_routerconfigs_render_hunks($differ->getGroupedOpcodesGnu(), $lines1, $lines2, $shown[0], $shown[1]);
		}

		$renderer = \Jfcherng\Diff\Factory\RendererFactory::make('Unified');

		return (string) $renderer->render($differ);
	}

	// Horde Text_Diff fallback for Cacti 1.2.29-1.2.31 (pre jfcherng/php-diff).
	// The test environment always has jfcherng, so this path is not exercised.
	// @codeCoverageIgnoreStart
	require_once(__DIR__ . '/HordeText.php');

	$diff = new Horde_Text_Diff('Native', [$lines1, $lines2]);

	if (!cacti_sizeof($diff->getDiff())) {
		return '';
	}

	if ($shown !== null) {
		return plugin_routerconfigs_render_hunks(plugin_routerconfigs_horde_hunks($diff->getDiff(), $context), $lines1, $lines2, $shown[0], $shown[1]);
	}

	$renderer = new Horde_Text_Diff_Renderer_Unified([
		'leading_context_lines'  => $context,
		'trailing_context_lines' => $context,
	]);

	return (string) $renderer->render($diff);
	// @codeCoverageIgnoreEnd
}

/**
 * Safely reads a stored backup file's contents, only when the backup's
 * directory lies within the configured archive directory and the resolved
 * file stays inside it (see plugin_routerconfigs_backup_path()), so a
 * crafted directory/filename cannot read another file.
 *
 * @param array $backup A backup row with 'directory' and 'filename'.
 *
 * @return string|false The file contents, or false when the row is
 *                      incomplete, the path escapes the archive directory,
 *                      or the file cannot be read.
 */
function plugin_routerconfigs_read_backup_file(array $backup) {
	$path = plugin_routerconfigs_backup_path($backup);

	if ($path === false || !is_file($path)) {
		return false;
	}

	$content = @file_get_contents($path);

	return $content === false ? false : $content;
}

/**
 * Builds a unified diff between a device's two most recent backups,
 * applying the built-in volatile-line patterns and the configured exclude
 * patterns, for inclusion in the backup Email. The comparison runs on the
 * raw lines; unless $redact is false, each line is printed as
 * plugin_routerconfigs_redact_lines() redacts it, and a note is added
 * for a redaction block that never closes. Returns an empty string when the
 * device has fewer than two backups, either file cannot be read, either
 * configuration looks binary, or the two configurations are identical once
 * excluded lines are removed.
 *
 * @param int   $device_id The device id.
 * @param array $patterns  The exclude patterns (see
 *                        plugin_routerconfigs_parse_exclude_patterns()).
 * @param int   $context   The number of context lines; defaults to 3.
 * @param bool  $redact    Whether to hide secret values; defaults to true.
 *
 * @return string The unified diff text, or '' when there is nothing to
 *                report.
 */
function plugin_routerconfigs_device_config_diff($device_id, array $patterns, int $context = 3, bool $redact = true): string {
	$backups = db_fetch_assoc_prepared('SELECT directory, filename
		FROM plugin_routerconfigs_backups
		WHERE device = ?
		ORDER BY btime DESC
		LIMIT 2',
		[$device_id]);

	if (!cacti_sizeof($backups) || cacti_count($backups) < 2) {
		return '';
	}

	$new = plugin_routerconfigs_read_backup_file($backups[0]);
	$old = plugin_routerconfigs_read_backup_file($backups[1]);

	if ($new === false || $old === false) {
		return '';
	}

	if (!plugin_routerconfigs_is_text_config($new) || !plugin_routerconfigs_is_text_config($old)) {
		return '';
	}

	$old_lines = plugin_routerconfigs_config_lines($old);
	$new_lines = plugin_routerconfigs_config_lines($new);
	$old_open  = 0;
	$new_open  = 0;
	$shown     = null;
	$patterns  = array_merge(plugin_routerconfigs_diff_volatile_patterns(), $patterns);
	$old_kept  = plugin_routerconfigs_diff_exclude_lines($old_lines, $patterns, true);
	$new_kept  = plugin_routerconfigs_diff_exclude_lines($new_lines, $patterns, true);

	// The comparison runs on the raw lines, so every real change gives a
	// hunk, but each line is printed as redacted from its whole
	// configuration, so block state always starts at the first line.
	if ($redact) {
		$shown = [
			array_values(array_intersect_key(plugin_routerconfigs_redact_lines($old_lines, $old_open), $old_kept)),
			array_values(array_intersect_key(plugin_routerconfigs_redact_lines($new_lines, $new_open), $new_kept)),
		];
	}

	$diff = plugin_routerconfigs_config_unified_diff(array_values($old_kept), array_values($new_kept), $context, $shown);

	if ($diff === '') {
		return '';
	}

	$notes = '';

	if ($old_open > 0) {
		$notes .= __('Redaction block on line %d of the previous backup never closed; following lines hidden.', $old_open, 'routerconfigs') . "\n";
	}

	if ($new_open > 0) {
		$notes .= __('Redaction block on line %d of the new backup never closed; following lines hidden.', $new_open, 'routerconfigs') . "\n";
	}

	return $notes . $diff;
}

/**
 * Resolves the backup Email recipients: the configured
 * 'routerconfigs_email' addresses, plus the Email and Bcc recipients of
 * the selected Thold Notification List when Thold is installed, a list is
 * chosen and that list is enabled. Thold sends nothing from a disabled
 * list; Thold versions without the Enabled or Bcc fields are still read.
 * Called from plugin_routerconfigs_download() when sending the summary
 * Email.
 *
 * @return array{to: string, bcc: string} Comma separated To and Bcc
 *                                        recipient lists, possibly empty.
 */
function plugin_routerconfigs_notification_recipients(): array {
	$to      = trim((string) read_config_option('routerconfigs_email'));
	$bcc     = '';
	$list_id = (int) read_config_option('routerconfigs_notification_list');

	if ($list_id > 0 && db_table_exists('plugin_notification_lists')) {
		$columns = ['emails'];

		foreach (['bcc_emails', 'enabled'] as $column) {
			if (db_column_exists('plugin_notification_lists', $column)) {
				$columns[] = $column;
			}
		}

		$list = db_fetch_row_prepared('SELECT ' . implode(', ', $columns) . '
			FROM plugin_notification_lists
			WHERE id = ?',
			[$list_id]);

		if (is_array($list) && !empty($list) && ($list['enabled'] ?? 'on') === 'on') {
			$emails = trim((string) ($list['emails'] ?? ''));

			if ($emails !== '') {
				$to = ($to !== '' ? $to . ',' : '') . $emails;
			}

			$bcc = trim((string) ($list['bcc_emails'] ?? ''));
		}
	}

	return ['to' => $to, 'bcc' => $bcc];
}

/**
 * Downloads a single device's configuration: resolves its effective
 * connection settings (timeout/sleep/connection type/elevated flag,
 * falling back through device -> device type -> global setting
 * defaults), tries each configured connection class for the device's
 * connection type in turn (SCP/SFTP/SSH/Telnet, stopping early on an SSH
 * host-key verification failure to avoid falling back to insecure
 * Telnet), downloads the config file once connected, validates and
 * archives the resulting file, and records the device's last/next
 * attempt and backup timestamps. Called from
 * plugin_routerconfigs_download() for each device due for backup.
 *
 * @param array $device       Reference, the device row to back up;
 *                            updated with its new backup/attempt
 *                            timestamps and status as a side effect.
 * @param int   $backuptime   The Unix timestamp this overall backup
 *                            cycle started at, used to compute the next
 *                            scheduled backup time.
 * @param bool  $buffer_debug Whether to buffer verbose per-line debug
 *                            output for the connection; defaults to
 *                            false.
 * @param bool  $scheduled    Whether this download is part of a
 *                            regularly scheduled run (vs. manual/retry);
 *                            defaults to false.
 *
 * @return bool True if the configuration was successfully downloaded and
 *              validated, false otherwise.
 */
function plugin_routerconfigs_download_config(&$device, $backuptime, $buffer_debug = false, $scheduled = false) {
	// Backup download: requires a live SSH/Telnet connection and file transfer; exercised by the CI poller run, not unit tests.
	// @codeCoverageIgnoreStart
	$t_last = time();

	$t_next = plugin_routerconfigs_nexttime($t_last, read_config_option('routerconfigs_retry'),3600,0);

	db_execute_prepared('UPDATE plugin_routerconfigs_devices
		SET lastattempt = ?,
		nextattempt = ?
		WHERE id = ?',
		[$t_last, $t_next, $device['id']]);

	$info    = plugin_routerconfigs_retrieve_account($device['id']);
	$dir     = trim((string) ($device['directory'] ?? ''));
	$ip      = $device['ipaddress'];

	if ($info === false) {
		$fail_msg = "ERROR: No account/username configured for Device '" . $device['hostname'] . "'";
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	$backuppath  = plugin_routerconfigs_dir(trim((string) read_config_option('routerconfigs_backup_path')));
	$archiveroot = plugin_routerconfigs_archive_root();
	$archivepath = $archiveroot;

	if ($archiveroot === false) {
		$fail_msg = __('ERROR: The Archive Path is not set, not an absolute path, not a directory, or inside the Cacti directory', 'routerconfigs');
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	$filename = plugin_routerconfigs_backup_filename($device['hostname']);

	if ($filename === false) {
		$fail_msg = __("ERROR: The hostname of Device '%s' is not valid as a backup file name; edit the Device and use only hostname or IP address characters", $device['hostname'], 'routerconfigs');
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	// Keep the per-device backup folder relative to the configured backup and
	// archive roots so the 'directory' field cannot write outside them.
	$dir = plugin_routerconfigs_safe_subdir($dir);

	if ($dir === false) {
		$fail_msg = "ERROR: Device '" . $device['hostname'] . "' has a backup directory that escapes the backup root";
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	// Optional dated subdirectory (e.g. .../2020-11-04/), inserted before the
	// per-device folder so each run is grouped under its backup date.
	$datedir = plugin_routerconfigs_sched_date_dir(read_config_option('routerconfigs_archive_datedir'), (int) $backuptime);

	if ($datedir !== '') {
		$archivepath = plugin_routerconfigs_dir($archivepath . $datedir);
	}

	if (read_config_option('routerconfigs_archive_separate') == 'on') {
		$archivepath = plugin_routerconfigs_dir($archivepath . $dir);
	}

	$devicetype = db_fetch_row_prepared('SELECT *
		FROM plugin_routerconfigs_devicetypes
		WHERE id = ?',
		[$device['devicetype']]);

	if (!is_array($devicetype) || empty($devicetype)) {
		$devicetype = ['promptuser' => 'username:',
			'promptpass'               => 'password:',
			'promptconfirm'            => 'confirm|to tftp:',
			'copytftp'                 => 'copy start tftp',
			'version'                  => 'show version',
			'sleep'                    => '125000',
			'timeout'                  => '1',
			'confirm'                  => '',
			'forceconfirm'             => '',
			'connecttype'              => 'both',
			'checkendinconfig'         => 'on',
			'elevated'                 => '',
		];
	}

	$readname = "$backuppath$filename";

	if (plugin_routerconfigs_tftp_missing($device, $devicetype)) {
		$fail_msg = __("ERROR: No TFTP server is set for Device '%s'; set a TFTP Server on the device or in the global settings", $device['hostname'], 'routerconfigs');
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	clearstatcache();

	if (file_exists("$readname")) {
		plugin_routerconfigs_log("DEBUG: Attempting to remove pre-existing incoming file: $readname");
		@unlink("$readname");
		clearstatcache();

		if (file_exists("$readname")) {
			$fail_msg = "ERROR: Failed to remove pre-existing incoming file: $readname";
			plugin_routerconfigs_save_error($device['id'],null,$fail_msg);
			plugin_routerconfigs_log($fail_msg);

			return false;
		}
	}

	$timeout  = plugin_routerconfigs_getfirst([$device['timeout'], $devicetype['timeout'], read_config_option('timeout'), 1]);
	$sleep    = plugin_routerconfigs_getfirst([$device['sleep'], $devicetype['sleep'], read_config_option('sleep'), 125000]);
	$type_dev = plugin_routerconfigs_getfirst([$device['connecttype'], $devicetype['connecttype'], read_config_option('routerconfigs_connecttype'), 'both'], true);

	// A capture command only runs over SSH, so never fall back to Telnet.
	if (plugin_routerconfigs_capture_command($devicetype) !== '') {
		$type_dev = RCONFIG_CONNECT_SSH;
	}

	$elevated = plugin_routerconfigs_getfirst([$device['elevated'], $devicetype['elevated'], read_config_option('routerconfigs_elevated'), ''], true);

	$classes = PHPConnection::GetTypes($type_dev);
	plugin_routerconfigs_log("$ip -> DEBUG: $type_dev has '" . implode('\', \'', $classes) . "'");

	$result = 1;

	$connection = null;

	foreach ($classes as $classname) {
		plugin_routerconfigs_log("$ip -> DEBUG: Attempting to use '$classname'");

		if (!class_exists($classname)) {
			plugin_routerconfigs_log("$ip -> DEBUG: Skipped creating '$classname' as classType was not found");

			continue;
		}

		$connection = new $classname($devicetype, $device, $info['username'], $info['password'], $info['enablepw'], $buffer_debug, $elevated);

		if (!$connection instanceof PHPConnection) {
			continue;
		}

		$connection->setTimeout($timeout);
		$connection->setSleep($sleep);

		$result = $connection->Connect();

		if (!$result) {
			$connection->Log('DEBUG: Connected via ' . $connection->classType);

			if ($connection instanceof PHPTelnet) {
				plugin_routerconfigs_log(__("NOTICE: The login for Device '%s' was sent over unencrypted Telnet", $device['hostname'], 'routerconfigs'));
			}

			break;
		}

		if (!plugin_routerconfigs_should_try_next_connection($type_dev, $classname, $result)) {
			if ($result === RCONFIG_CONNECT_HOSTKEY_FAILED) {
				$fail_msg = __("ERROR: SSH host key verification failed for Device '%s'; refusing to send credentials or fall back to Telnet", $device['hostname'], 'routerconfigs');
			} else {
				$fail_msg = __("ERROR: SSH connection failed for Device '%s'; it is not retried over Telnet unless 'Allow Telnet Fallback' is checked and 'Verify SSH Host Keys' is unchecked", $device['hostname'], 'routerconfigs');
			}

			plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
			plugin_routerconfigs_log($fail_msg);

			return false;
		}

		$connection = null;
	}

	if ($result) {
		$fail_msg = __("ERROR: Failed to connect to Device '%s' using connection type: %s",$device['hostname'],$type_dev,'routerconfigs');
		plugin_routerconfigs_save_error($device['id'],null,$fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	if (!$connection instanceof PHPConnection) {
		$fail_msg = __("ERROR: Failed to connect to Device '%s' using connection type: %s",$device['hostname'],$type_dev,'routerconfigs');
		plugin_routerconfigs_save_error($device['id'],null,$fail_msg);
		plugin_routerconfigs_log($fail_msg);

		return false;
	}

	$ip    = $connection->ip();
	$file  = false;

	if (!$connection->Download($filename, $backuppath)) {
		$fail_msg = __("ERROR: Failed to download '%s' to '%s' via '%s'", $filename, $backuppath . $filename, $type_dev,'routerconfigs');
		plugin_routerconfigs_save_error($device['id'],null,$fail_msg);
		plugin_routerconfigs_log($fail_msg);
	}
	$connection->Disconnect();
	$connection->Sleep();
	$data = '';

	$connection->Log("DEBUG: Checking for valid incoming file at $readname");
	clearstatcache();

	$file    = false;
	$data    = false;
	$staging = false;
	$staged  = '';

	// Move the upload into a private staging directory before checking and
	// reading it. The TFTP directory is often writable by others, who could
	// otherwise swap the file for a link between the check and the read.
	// rename() moves a link itself rather than its target.
	if (!file_exists("$readname") && !is_link($readname)) {
		$connection->Log("ERROR: Failed to find file at $readname");
	} elseif (($staging = plugin_routerconfigs_staging_dir($backuppath)) === false || !@rename($readname, $staged = $staging . '/incoming')) {
		$connection->Log("ERROR: Failed to move $readname into a private staging directory");
	} elseif (is_link($staged) || !is_file($staged)) {
		$connection->Log("ERROR: Refusing to read $readname because it is not a regular file");
	} else {
		if (filesize($staged) > 0) {
			$connection->Log("DEBUG: Attempting to open file at $readname");
			$file = @fopen($staged, 'r');
		}

		if ($file === false) {
			$connection->Log("ERROR: Failed to open file at $readname");
		} else {
			$readsize = filesize($staged);
			$data     = $readsize > 0 ? @fread($file, $readsize) : '';
			@fclose($file);

			if ($data === false) {
				$connection->Log("ERROR: Failed to read file at $readname");
			}
		}
	}

	plugin_routerconfigs_staging_remove($staging);
	clearstatcache();

	if ($data === false) {
		$connection->error(7);
		plugin_routerconfigs_save_error($device['id'], $connection);
		plugin_routerconfigs_save_debug($device, $connection);

		return false;
	}

	if (file_exists("$readname")) {
		$connection->Log("WARNING: A new file appeared at $readname while the backup was read");
	}

	// The archive holds the bytes the device sent. Only this copy, which is
	// read line by line below, has its line endings converted.
	$text = preg_replace('/\r\n?|\n/', "\r\n", $data) ?? $data;

	if ($devicetype['checkendinconfig'] == 'on' && !plugin_routerconfigs_check_config($text)) {
		$connection->error(5);
		plugin_routerconfigs_save_error($device['id'], $connection);
		plugin_routerconfigs_save_debug($device, $connection);
		$connection->Log('DEBUG: checking end in config');

		return false;
	}

	if ($devicetype['checkendinconfig'] == 'on') {
		$connection->Log('DEBUG: Configuration end check successful');
	} else {
		$connection->Log('DEBUG: Configuration end check was not performed');
	}

	$data2      = explode("\r\n", $text);
	$lastchange = '';
	$lastuser   = '';

	if (cacti_sizeof($data2)) {
		foreach ($data2 as $d) {
			if (str_contains($d, 'Last configuration change at')) {
				$change_pos = strpos($d, 'change at');
				$by_pos     = strpos($d, ' by ');

				if ($change_pos !== false && $by_pos !== false) {
					$t = explode(' ', substr($d, $change_pos + 10, $by_pos - ($change_pos + 10)));

					// Only a parsed timestamp is compared with or stored as the
					// device's last change; other text falls back to the
					// connection's value below.
					$changed = isset($t[5]) ? strtotime(implode(' ', [$t[3], $t[4], $t[5], $t[0], $t[1]])) : false;

					if ($changed !== false) {
						$lastchange = $changed;

						$by_suffix = substr($d, $by_pos);

						if ($by_suffix !== '') {
							$lastuser = substr($d, $by_pos + 4);
						}
					}
				}
			}

			if (preg_match('~^(host|set system )name ["]{0,1}([a-zA-Z0-9\._\-]+)["]{0,1}~i',$d,$matches)) {
				$parsed = trim($matches[2]);

				// The parsed name becomes the stored hostname and the backup file
				// name, so it must pass the same checks as a hostname typed into
				// the device form. The configured address is kept as entered.
				if (plugin_routerconfigs_valid_hostname($parsed) && plugin_routerconfigs_safe_name($parsed) !== false) {
					$filename = $parsed;

					db_execute_prepared('UPDATE plugin_routerconfigs_devices
						SET hostname = ?
						WHERE id = ?',
						[$filename, $device['id']]);
				}
			}
		}
	}

	if ($lastchange == '') {
		$lastchange = $connection->lastchange;
		$lastuser   = $connection->lastuser;
	}

	if ($lastchange != '' && $lastchange != $device['lastchange']) {
		db_execute_prepared('UPDATE plugin_routerconfigs_devices
			SET lastchange = ?, lastuser = ?
			WHERE id = ?',
			[$lastchange, $lastuser, $device['id']]);
	}

	$connection->Log('DEBUG: Configuration Data Length ' . strlen($data));

	if (strlen($text) > 100) {
		$connection->Log("DEBUG: Checking backup directory exists: $archivepath");

		// The dated and per-device folders must stay inside the archive root
		// and outside the Cacti directory, checked before and after creation.
		$contained = plugin_routerconfigs_archive_dir_contained($archivepath, $archiveroot);

		if ($contained && !is_dir("$archivepath")) {
			$connection->Log("DEBUG: Creating backup directory: $archivepath");
			@mkdir("$archivepath", 0770, true);
		}

		$file = false;

		if (!$contained || !plugin_routerconfigs_archive_dir_contained($archivepath, $archiveroot)) {
			$connection->Log("ERROR: Backup directory $archivepath is outside the Archive Path or inside the Cacti directory");
		} elseif (!is_dir("$archivepath")) {
			$connection->Log("ERROR: Failed to create backup directory: $archivepath");
		} else {
			$date     = date('Y-m-d-Hi');
			$savename = plugin_routerconfigs_archive_reserve($archivepath, "$filename-$date", $device['id']);
			$connection->Log("DEBUG: Attempting to backup to filename '$savename'");

			// Write in a private staging directory and rename the finished file
			// over the reserved name, so a link put there in the meantime is
			// replaced rather than written through. The archive keeps its
			// usual permissions, since the web server may read it as another user.
			$staging = plugin_routerconfigs_staging_dir($archivepath);
			$staged  = $staging === false ? false : $staging . DIRECTORY_SEPARATOR . 'archive';
			$file    = $savename !== false && $staged !== false && @file_put_contents($staged, $data) === strlen($data) && plugin_routerconfigs_staging_publish($staged, $savename, null);

			plugin_routerconfigs_staging_remove($staging);

			if ($file === false) {
				$connection->Log("ERROR: Failed to write file '$archivepath$filename-$date'");

				if ($savename !== false) {
					@unlink($savename);
				}
			} else {
				clearstatcache();
				$filesize = @filesize("$savename");

				if ($filesize < strlen($data)) {
					$connection->Log("WARNING: File '$savename' has size $filesize, expected " . strlen($data));
					$file = false;
				} else {
					$data2  = $data;
					$t_back = time();

					if ($scheduled) {
						$t_next = plugin_routerconfigs_schedule_next_start($device, (int) $backuptime);
					} else {
						$t_next = db_fetch_cell_prepared('SELECT nextbackup FROM plugin_routerconfigs_devices WHERE id = ?', [$device['id']]);
					}

					if ($lastchange == '') {
						$lastchange = 0;
					}

					$device['lastfile'] = $savename;
					db_execute_prepared('UPDATE plugin_routerconfigs_devices
						SET lastbackup = ?,
						nextbackup = ?,
						nextattempt = 0
						WHERE id = ?',
						[$t_back, $t_next, $device['id']]);

					$backup_dir  = dirname($savename);
					$backup_file = basename($savename);

					db_execute_prepared('INSERT INTO plugin_routerconfigs_backups
						(device, btime, directory, filename, lastchange, lastuser)
						VALUES (?, ?, ?, ?, ?, ?)',
						[$device['id'], $t_back, $backup_dir, $backup_file, $lastchange, $lastuser]);
				}
			}
		}
	} else {
		$fail_msg = __("ERROR: The reply of Device '%s' is too short to be a configuration", $device['hostname'], 'routerconfigs');
		$connection->Log($fail_msg);
		plugin_routerconfigs_save_error($device['id'], null, $fail_msg);
		plugin_routerconfigs_save_debug($device, $connection);

		return false;
	}

	if ($file === false) {
		plugin_routerconfigs_save_error($device['id'], $connection);
		plugin_routerconfigs_save_debug($device, $connection);

		$connection->Log('DEBUG: Exiting download as failed');

		return false;
	}

	plugin_routerconfigs_save_error($device['id'], $connection);
	plugin_routerconfigs_save_debug($device, $connection);
	$connection->Log('DEBUG: Backed up');

	return true;
	// @codeCoverageIgnoreEnd
}

/**
 * Persists a connection's accumulated (base64-encoded) debug transcript
 * to the device's row, for later viewing via the 'View Debug' action.
 * Called from plugin_routerconfigs_download_config() after a backup
 * attempt (successful or failed) completes.
 *
 * @param array $device     The device row whose debug column to update.
 * @param mixed $connection The connection instance to read debug output
 *                          from via getDebug().
 *
 * @return void
 */
function plugin_routerconfigs_save_debug($device, $connection) {
	$base64 = base64_encode($connection->getDebug());
	// echo "Saving Debug\n";
	db_execute_prepared('UPDATE plugin_routerconfigs_devices
		SET debug = ?
		WHERE id = ?',
		[$base64, $device['id']]);
}

/**
 * Records the most recent error message for a device, either an
 * explicitly supplied message or one derived from the connection's own
 * ConnectError()/error() state. Called from
 * plugin_routerconfigs_download_config() whenever a connection/download
 * step fails.
 *
 * @param int    $id         The device id to record the error against.
 * @param mixed  $connection The connection instance to derive an error
 *                           message from when $error is empty, or null
 *                           to only use $error.
 * @param string $error      An explicit error message to record; defaults
 *                           to '' (derive from $connection).
 *
 * @return void
 */
function plugin_routerconfigs_save_error($id, $connection, $error = '') {
	if ($connection != null && $error == '') {
		$error = $connection->ConnectError($connection->error());
	}

	db_execute_prepared('UPDATE plugin_routerconfigs_devices
		SET lasterror = ?
		WHERE id = ?',
		[$error, $id]);
}

/**
 * Looks up and decodes the login credentials (username, decoded
 * password, decoded enable password) configured for a device's assigned
 * account. Called from plugin_routerconfigs_download_config() before
 * connecting to a device.
 *
 * @param int|string $device The device id to look up the account for.
 *
 * @return array|false The account row with decoded 'password'/
 *                     'enablepw' fields, or false if $device is empty or
 *                     no account/username is configured.
 */
function plugin_routerconfigs_retrieve_account($device) {
	if ($device == '') {
		return false;
	}

	$info = db_fetch_row_prepared('SELECT plugin_routerconfigs_accounts.*
		FROM plugin_routerconfigs_accounts,plugin_routerconfigs_devices
		WHERE plugin_routerconfigs_accounts.id = plugin_routerconfigs_devices.account
		AND plugin_routerconfigs_devices.id = ?',
		[$device]);

	if (isset($info['username'])) {
		$upgrade = [];

		foreach (['password', 'enablepw'] as $column) {
			if (isset($info[$column]) && strlen($info[$column]) > 0) {
				$stored        = $info[$column];
				$info[$column] = plugin_routerconfigs_decode($stored);

				// Re-store a legacy encoded value encrypted once a key is set.
				if ($info[$column] !== '' && !str_starts_with($stored, RCONFIG_SECRET_PREFIX) && is_string(plugin_routerconfigs_secret_key())) {
					$upgrade[$column] = [plugin_routerconfigs_encode($info[$column]), $stored];
				}
			} else {
				$info[$column] = '';
			}
		}

		// Only replace the value that was read, so an account edited in the
		// meantime keeps its new credential.
		$update = [
			'password' => 'UPDATE plugin_routerconfigs_accounts SET password = ? WHERE id = ? AND password = ?',
			'enablepw' => 'UPDATE plugin_routerconfigs_accounts SET enablepw = ? WHERE id = ? AND enablepw = ?',
		];

		foreach ($upgrade as $column => [$value, $stored]) {
			db_execute_prepared($update[$column], [$value, $info['id'], $stored]);
		}

		return $info;
	}

	return false;
}

/**
 * Returns the key used to encrypt stored account credentials, derived from
 * the $routerconfigs_secret_key variable an administrator sets in Cacti's
 * include/config.php, so the key is never stored in the database next to
 * the values it protects. Returns false when no key is set, in which case
 * credentials keep the legacy reversible encoding, and null when a key is
 * set but cannot be used (shorter than 16 characters, or the sodium
 * extension is missing in this PHP), so callers refuse to store
 * credentials rather than silently leaving them unencrypted.
 *
 * @return string|false|null The 32 byte key, false, or null.
 */
function plugin_routerconfigs_secret_key() {
	$secret = $GLOBALS['routerconfigs_secret_key'] ?? '';

	if ($secret === '' || $secret === null) {
		return false;
	}

	if (!is_string($secret) || strlen($secret) < 16 || !function_exists('sodium_crypto_secretbox')) {
		return null;
	}

	return sodium_crypto_generichash($secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

/**
 * Decodes a stored account credential (base64-encoded serialized array
 * with the real value under a randomized-key wrapper, as produced by
 * plugin_routerconfigs_encode()), failing safely to an empty string on
 * malformed input rather than throwing. Called from
 * plugin_routerconfigs_retrieve_account() to decode a device account's
 * password/enable password.
 *
 * @param string $info The base64-encoded, serialized credential to
 *                     decode.
 *
 * @return string The decoded password value, or '' if decoding failed.
 */
function plugin_routerconfigs_decode($info) {
	if (str_starts_with((string) $info, RCONFIG_SECRET_PREFIX)) {
		$key = plugin_routerconfigs_secret_key();
		$raw = base64_decode(substr($info, strlen(RCONFIG_SECRET_PREFIX)), true);

		if (!is_string($key) || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
			plugin_routerconfigs_log('ERROR: Unable to decrypt a stored credential; check $routerconfigs_secret_key in include/config.php');

			return '';
		}

		$plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);

		if ($plain === false) {
			plugin_routerconfigs_log('ERROR: Unable to decrypt a stored credential; check $routerconfigs_secret_key in include/config.php');

			return '';
		}

		return $plain;
	}

	$info = base64_decode($info, true);

	if ($info === false) {
		plugin_routerconfigs_log('ERROR: Base64 decode failed for stored credential');

		return '';
	}

	$info = unserialize($info, ['allowed_classes' => false]);

	if (!is_array($info) || !isset($info['password'])) {
		plugin_routerconfigs_log('ERROR: Credential decode produced unexpected structure');

		return '';
	}

	return $info['password'];
}

/**
 * Encodes an account credential for storage. With a key configured (see
 * plugin_routerconfigs_secret_key()) the value is encrypted with
 * sodium_crypto_secretbox() and stored as RCONFIG_SECRET_PREFIX followed by
 * the base64 nonce and ciphertext. Without a key it falls back to the
 * legacy reversible encoding: the value wrapped in an array with decoy
 * keys, serialized and base64-encoded. Called from router-accounts.php's
 * save_accounts() and plugin_routerconfigs_retrieve_account().
 *
 * @param string $info The plain-text credential value to encode.
 *
 * @return string|false The stored form of the credential, or false when a
 *                      key is configured but cannot be used.
 */
function plugin_routerconfigs_encode($info) {
	$key = plugin_routerconfigs_secret_key();

	// A key is configured but encryption cannot run in this PHP.
	if ($key === null) {
		plugin_routerconfigs_log('ERROR: $routerconfigs_secret_key is set but cannot be used (too short, or the PHP sodium extension is missing); refusing to store a credential');

		return false;
	}

	if ($key !== false) {
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

		return RCONFIG_SECRET_PREFIX . base64_encode($nonce . sodium_crypto_secretbox((string) $info, $nonce, $key));
	}

	$crypt             = [rand(1, time()) => rand(1, time()), 'password' => '', rand(1, time()) => rand(1, time())];
	$crypt['password'] = $info;
	$crypt             = serialize($crypt);
	$crypt             = base64_encode($crypt);

	return $crypt;
}

/**
 * Verify a device's SSH host key against the fingerprint recorded on first use.
 *
 * When the routerconfigs_verify_hostkey option is enabled, the first successful
 * connection records the device's key fingerprint; a later change is treated as
 * a possible man-in-the-middle and the connection is refused before any
 * credential is sent. A legitimate key change (for example a device reinstall)
 * is resolved by clearing the stored fingerprint for that device. The check is
 * skipped when the option is off. When verification is enabled, missing
 * storage fails closed so credentials are never sent without an enforceable
 * host-key check.
 *
 * @param int|string  $device_id The routerconfigs device id.
 * @param array|false $hostkey   The negotiated algorithm and fingerprint.
 *
 * @return bool True to proceed with authentication, false to refuse.
 */
function plugin_routerconfigs_verify_ssh_hostkey($device_id, $hostkey) {
	if (read_config_option('routerconfigs_verify_hostkey') != 'on') {
		return true;
	}

	if (!is_array($hostkey) || empty($hostkey['type']) || empty($hostkey['fingerprint'])) {
		plugin_routerconfigs_log('ERROR: No SSH host key fingerprint available; refusing to send credentials');

		return false;
	}

	if (!db_column_exists('plugin_routerconfigs_devices', 'ssh_fingerprint') ||
		!db_column_exists('plugin_routerconfigs_devices', 'ssh_hostkey_type')) {
		plugin_routerconfigs_log('ERROR: SSH host key storage columns are missing; refusing to send credentials. Complete the routerconfigs upgrade first.');

		return false;
	}

	$stored = db_fetch_row_prepared('SELECT id, ssh_hostkey_type, ssh_fingerprint
		FROM plugin_routerconfigs_devices
		WHERE id = ?',
		[$device_id]);

	if (!is_array($stored) || empty($stored['id'])) {
		plugin_routerconfigs_log("ERROR: Unable to read the stored SSH host key for device $device_id; refusing to send credentials.");

		return false;
	}

	if (empty($stored['ssh_hostkey_type']) && empty($stored['ssh_fingerprint'])) {
		$updated = db_execute_prepared('UPDATE plugin_routerconfigs_devices
			SET ssh_hostkey_type = ?, ssh_fingerprint = ?
			WHERE id = ?
			AND COALESCE(ssh_hostkey_type, \'\') = \'\'
			AND COALESCE(ssh_fingerprint, \'\') = \'\'',
			[$hostkey['type'], $hostkey['fingerprint'], $device_id]);

		if (!$updated) {
			plugin_routerconfigs_log("ERROR: Unable to store the SSH host key for device $device_id; refusing to send credentials.");

			return false;
		}

		$stored = db_fetch_row_prepared('SELECT id, ssh_hostkey_type, ssh_fingerprint
			FROM plugin_routerconfigs_devices
			WHERE id = ?',
			[$device_id]);

		if (!is_array($stored) || empty($stored['id']) ||
			!hash_equals((string) ($stored['ssh_hostkey_type'] ?? ''), (string) $hostkey['type']) ||
			!hash_equals((string) ($stored['ssh_fingerprint'] ?? ''), (string) $hostkey['fingerprint'])) {
			plugin_routerconfigs_log("ERROR: Unable to confirm the stored SSH host key for device $device_id; refusing to send credentials.");

			return false;
		}

		plugin_routerconfigs_log("NOTICE: Recorded first-use SSH host key for device $device_id; algorithm '{$hostkey['type']}', fingerprint '{$hostkey['fingerprint']}'", POLLER_VERBOSITY_LOW);

		return true;
	}

	if (empty($stored['ssh_hostkey_type']) || empty($stored['ssh_fingerprint'])) {
		plugin_routerconfigs_log("ERROR: Stored SSH host key for device $device_id is incomplete; refusing to send credentials. Clear it with the device action.");

		return false;
	}

	if (hash_equals((string) $stored['ssh_fingerprint'], (string) $hostkey['fingerprint'])) {
		if (!hash_equals((string) $stored['ssh_hostkey_type'], (string) $hostkey['type'])) {
			$updated = db_execute_prepared('UPDATE plugin_routerconfigs_devices
				SET ssh_hostkey_type = ?
				WHERE id = ? AND ssh_fingerprint = ?',
				[$hostkey['type'], $device_id, $hostkey['fingerprint']]);

			if ($updated) {
				plugin_routerconfigs_log("NOTICE: SSH host-key negotiation for device $device_id changed from {$stored['ssh_hostkey_type']} to {$hostkey['type']}, but the key fingerprint is unchanged; updated the stored algorithm.");
			}
		}

		return true;
	}

	plugin_routerconfigs_log("ERROR: SSH host key for device $device_id changed (possible MITM); refusing. Use the device action to clear the stored host key after a legitimate change.");

	return false;
}

/**
 * Resets a device's stored SSH host key (algorithm/fingerprint) so the
 * next connection will trust and record whatever key it receives,
 * logging the discarded key and the reason for clearing it. Called from
 * router-devices.php's device actions handler (manual 'Clear SSH Host
 * Key' action) and from save_devices() when the device's connection
 * target changes.
 *
 * @param int    $device_id The device id whose host key to clear.
 * @param string $reason    A short description of why the key is being
 *                          cleared, included in the log message.
 *
 * @return bool True if the key was successfully cleared, false if the
 *              device couldn't be read or the update failed.
 */
function plugin_routerconfigs_clear_ssh_hostkey($device_id, $reason) {
	$stored = db_fetch_row_prepared('SELECT id, ssh_hostkey_type, ssh_fingerprint
		FROM plugin_routerconfigs_devices
		WHERE id = ?',
		[$device_id]);

	if (!is_array($stored) || empty($stored['id'])) {
		plugin_routerconfigs_log("ERROR: Unable to read SSH host key before reset for device $device_id");

		return false;
	}

	$cleared = db_execute_prepared('UPDATE plugin_routerconfigs_devices
		SET ssh_hostkey_type = NULL, ssh_fingerprint = NULL
		WHERE id = ?',
		[$device_id]);

	if (!$cleared) {
		plugin_routerconfigs_log("ERROR: Unable to clear SSH host key for device $device_id");

		return false;
	}

	$type        = str_replace(["\r", "\n"], '', (string) ($stored['ssh_hostkey_type'] ?? ''));
	$fingerprint = str_replace(["\r", "\n"], '', (string) ($stored['ssh_fingerprint'] ?? ''));
	$reason      = str_replace(["\r", "\n"], '', (string) $reason);

	plugin_routerconfigs_log("NOTICE: Cleared SSH host key for device $device_id ($reason); discarded algorithm '$type', fingerprint '$fingerprint'", POLLER_VERBOSITY_LOW);

	return true;
}

/**
 * Return whether the network target changed and its host-key pin must reset.
 *
 * Called from router-devices.php's save_devices() after saving a
 * device, to decide whether to clear its previously recorded SSH host
 * key.
 *
 * @param array $previous_device The device's row before the save (only
 *                               'ipaddress' is consulted).
 * @param array $new_device      The device's row/submitted values after
 *                               the save (only 'ipaddress' is
 *                               consulted).
 *
 * @return bool True if the IP address changed, false otherwise.
 */
function plugin_routerconfigs_connection_target_changed($previous_device, $new_device) {
	return (string) ($previous_device['ipaddress'] ?? '') !== (string) ($new_device['ipaddress'] ?? '');
}

/**
 * Validates the settings an operator changed on the bulk device-edit form
 * and maps them to device columns. Every value must be one the form
 * offers: Enabled or Disabled, a Schedule Type from
 * plugin_routerconfigs_sched_bulk_types(), a Rerun Every from
 * plugin_routerconfigs_sched_recur_options(), a Connection Type, and an
 * existing Authentication Account and Device Type. Any other value is
 * reported instead of being cast into something storable, and the caller
 * applies nothing. Called from plugin_routerconfigs_bulk_edit_set() in
 * router-devices.php.
 *
 * @param array<string, mixed> $input The submitted values keyed by column
 *                                    (enabled, sched_type, recur_every,
 *                                    connecttype, account, devicetype),
 *                                    holding only the fields not left on
 *                                    "No Change".
 *
 * @return array{set: array<string, int|string>, errors: array<int, string>}
 *               The column => value map and one message per invalid field.
 */
function plugin_routerconfigs_bulk_edit_validate(array $input): array {
	global $rc_connection_types;

	$labels = [
		'enabled'     => __('Enabled', 'routerconfigs'),
		'sched_type'  => __('Schedule Type', 'routerconfigs'),
		'recur_every' => __('Rerun Every', 'routerconfigs'),
		'connecttype' => __('Connection Type', 'routerconfigs'),
		'account'     => __('Authentication Account', 'routerconfigs'),
		'devicetype'  => __('Device Type', 'routerconfigs'),
	];

	$set    = [];
	$errors = [];

	foreach ($input as $column => $value) {
		$valid = false;

		if (isset($labels[$column]) && is_string($value)) {
			switch ($column) {
				case 'enabled':
					$valid = ($value === 'on' || $value === '');

					break;
				case 'sched_type':
					$valid = plugin_routerconfigs_schedule_valid_type($value, plugin_routerconfigs_sched_bulk_types());

					break;
				case 'recur_every':
					$valid = plugin_routerconfigs_schedule_valid_recur($value);

					break;
				case 'connecttype':
					$valid = array_key_exists($value, $rc_connection_types);

					break;
				case 'account':
					$valid = ctype_digit($value) && db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_routerconfigs_accounts WHERE id = ?', [(int) $value]) > 0;

					break;
				case 'devicetype':
					$valid = ctype_digit($value) && db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_routerconfigs_devicetypes WHERE id = ?', [(int) $value]) > 0;

					break;
			}
		}

		if (!$valid) {
			$errors[] = __('The selected %s is not valid; no devices were changed.', $labels[$column] ?? (string) $column, 'routerconfigs');
		} elseif ($column === 'enabled' || $column === 'connecttype') {
			$set[$column] = $value;
		} else {
			$set[$column] = (int) $value;
		}
	}

	return ['set' => $set, 'errors' => $errors];
}

/**
 * Applies validated bulk device-edit settings to the selected devices.
 * When a schedule column changes, each device's row goes through
 * plugin_routerconfigs_schedule_prepare_save(), so a Monthly schedule
 * gets a fixed day of month and the pending nextbackup follows the new
 * schedule, and the resulting row must pass
 * plugin_routerconfigs_schedule_validate(). If any device fails, nothing
 * is written and the failing ids are returned, so bulk edit can never
 * leave a scheduled device with no next run (a nextbackup of 0 would make
 * it due on every scheduled run). Devices that end up with identical values share one
 * UPDATE ... WHERE id IN (...), so a typical bulk change costs one SELECT
 * and a few UPDATEs rather than one UPDATE per device. Called from
 * actions_devices() in router-devices.php.
 *
 * @param array<int, int|string>    $ids The selected device ids.
 * @param array<string, int|string> $set The validated column => value map
 *                                       from
 *                                       plugin_routerconfigs_bulk_edit_validate().
 * @param int                       $now The reference Unix timestamp.
 *
 * @return array{updated: int, invalid: array<int, int>} The number of
 *               devices updated, and the ids whose resulting schedule is
 *               invalid (in which case nothing was updated).
 */
function plugin_routerconfigs_bulk_edit_apply(array $ids, array $set, int $now): array {
	$ids    = array_values(array_unique(array_map(intval(...), $ids)));
	$result = ['updated' => 0, 'invalid' => []];

	if (!cacti_sizeof($ids) || !cacti_sizeof($set)) {
		return $result;
	}

	$fields = plugin_routerconfigs_schedule_fields();
	$rows   = db_fetch_assoc_prepared('SELECT id, nextbackup, ' . implode(', ', $fields) . '
		FROM plugin_routerconfigs_devices
		WHERE id IN (' . implode(',', array_fill(0, cacti_count($ids), '?')) . ')',
		$ids);

	if (!cacti_sizeof($rows)) {
		return $result;
	}

	$reschedule = cacti_sizeof(array_intersect(array_keys($set), $fields)) > 0;
	$groups     = [];

	foreach ($rows as $row) {
		$id = (int) $row['id'];
		unset($row['id']);

		$save = $reschedule ? plugin_routerconfigs_schedule_prepare_save($row, $set, $now) : $set;

		if ($reschedule && plugin_routerconfigs_schedule_validate(array_merge($row, $save), $now) !== '') {
			$result['invalid'][] = $id;

			continue;
		}

		$key = serialize($save);

		$groups[$key]['save']  = $save;
		$groups[$key]['ids'][] = $id;
	}

	if (cacti_sizeof($result['invalid'])) {
		return $result;
	}

	foreach ($groups as $group) {
		$cols = [];

		// Column names come from the fixed allow-list in
		// plugin_routerconfigs_bulk_edit_validate() and
		// plugin_routerconfigs_schedule_prepare_save(), never from the request.
		foreach (array_keys($group['save']) as $column) {
			$cols[] = "`$column` = ?";
		}

		db_execute_prepared('UPDATE plugin_routerconfigs_devices
			SET ' . implode(', ', $cols) . '
			WHERE id IN (' . implode(',', array_fill(0, cacti_count($group['ids']), '?')) . ')',
			array_merge(array_values($group['save']), $group['ids']));
	}

	$result['updated'] = cacti_sizeof($rows);

	return $result;
}

/**
 * Decide whether a failed transport may fall through to the next candidate.
 *
 * Refuses to fall back from a failed SSH attempt to Telnet unless the
 * 'Allow Telnet Fallback' setting is on, and always while SSH host key
 * verification is enabled (since Telnet sends credentials unencrypted with
 * no equivalent verification), and never continues
 * after an explicit host-key mismatch regardless of connection type.
 * Called from plugin_routerconfigs_download_config() after each
 * connection class attempt fails.
 *
 * @param string $connection_type The device's configured connection
 *                                type (e.g. RCONFIG_CONNECT_BOTH).
 * @param string $classname       The connection class that just failed
 *                                (e.g. 'PHPSsh').
 * @param mixed  $result          The failed connection's result code.
 *
 * @return bool True if the next candidate connection class should be
 *              tried, false if attempts should stop here.
 */
function plugin_routerconfigs_should_try_next_connection($connection_type, $classname, $result) {
	if ($result === RCONFIG_CONNECT_HOSTKEY_FAILED) {
		return false;
	}

	// SSH/Telnet mode only falls back to cleartext Telnet when an
	// administrator allows it, and never while host keys are verified.
	if ($connection_type === RCONFIG_CONNECT_BOTH && $classname === 'PHPSsh' &&
		(read_config_option('routerconfigs_verify_hostkey') == 'on' || read_config_option('routerconfigs_telnet_fallback') != 'on')) {
		return false;
	}

	return true;
}

/**
 * Determines a log message's severity prefix (the earliest-occurring of
 * 'ERROR:', 'FATAL:', 'STATS:', 'WARNING:', 'NOTICE:', 'DEBUG:' found in
 * the message text). Called from plugin_routerconfigs_log() to map a
 * message to its appropriate Cacti poller verbosity level.
 *
 * @param string $message The log message to inspect.
 *
 * @return string The detected severity prefix, or the original $message
 *                unchanged if none of the recognized prefixes are
 *                found.
 */
function plugin_routerconfigs_messagetype($message) {
	$types   = ['ERROR:', 'FATAL:', 'STATS:', 'WARNING:', 'NOTICE:', 'DEBUG:'];
	$typepos = [];

	foreach ($types as $type) {
		$pos = strpos($message,$type);

		if ($pos !== false) {
			$typepos[$pos] = $type;
		}
	}

	ksort($typepos);

	foreach ($typepos as $pos=>$type) {
		return $type;
	}

	return $message;
}

/**
 * Log messages to cacti log or syslog
 * This function is the same as thold plugin with a little change
 * to respect cacti log level settings
 *
 * Logs a message to Cacti's log, auto-detecting an appropriate
 * verbosity level from the message's severity prefix (via
 * plugin_routerconfigs_messagetype()) unless one is explicitly supplied,
 * and forcing full verbosity when global debug mode is enabled. Called
 * throughout this plugin to report backup progress/errors.
 *
 * @param string $message   The message to log.
 * @param int    $log_level The Cacti poller verbosity level to log at;
 *                          defaults to POLLER_VERBOSITY_NONE, which
 *                          triggers auto-detection from the message text.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       decide whether to also print (vs. only log) the
 *                       message, based on whether this is a web request.
 * @global bool  $debug  When true, forces full log verbosity regardless
 *                       of the detected/supplied level.
 */
function plugin_routerconfigs_log($message, $log_level = POLLER_VERBOSITY_NONE) {
	global $config, $debug;

	$environ = 'RCONFIG';

	if ($log_level == POLLER_VERBOSITY_NONE) {
		$log_level = POLLER_VERBOSITY_HIGH;

		$message_type = plugin_routerconfigs_messagetype($message);

		if (substr_count($message_type,'ERROR:') || substr_count($message_type, 'FATAL:') || substr_count($message_type,'STATS:')) {
			$log_level = POLLER_VERBOSITY_LOW;
		} elseif (substr_count($message_type,'WARNING:') || substr_count($message_type,'NOTICE:')) {
			$log_level = POLLER_VERBOSITY_MEDIUM;
		} elseif (substr_count($message_type,'DEBUG:')) {
			$log_level = POLLER_VERBOSITY_DEBUG;
		}
	}

	if ($debug) {
		$log_level = POLLER_VERBOSITY_NONE;
	}
	cacti_log($message, plugin_routerconfigs_log_output(), $environ, $log_level);
}

/**
 * Whether log messages are also printed to standard output: true for a
 * command-line run unless router-download.php was started with -q/--quiet,
 * which sets $GLOBALS['routerconfigs_quiet']. Messages are written to the
 * Cacti log either way.
 *
 * @return bool True to print log messages as well as logging them.
 *
 * @global array $config Cacti global configuration array; 'is_web' marks a
 *                       web request.
 */
function plugin_routerconfigs_log_output() {
	global $config;

	return empty($config['is_web']) && empty($GLOBALS['routerconfigs_quiet']);
}

/**
 * Formats a Unix timestamp using Cacti's configured date/time format, or
 * 'N/A' for an unset (zero or negative) timestamp. Called throughout the
 * admin UI to display last-backup/attempt timestamps.
 *
 * @param int $time The Unix timestamp to format.
 *
 * @return string The formatted date/time, or 'N/A'.
 */
function plugin_routerconfigs_date_from_time_with_na($time) {
	return ($time > 0) ? date(CACTI_DATE_TIME_FORMAT, $time) : 'N/A';
}

/**
 * Formats a Unix timestamp using Cacti's configured date/time format, or
 * an empty string for an unset (zero or negative) timestamp. Called from
 * plugin_routerconfigs_view_device_config() to display a backup's
 * timestamp.
 *
 * @param int $time The Unix timestamp to format.
 *
 * @return string The formatted date/time, or ''.
 */
function plugin_routerconfigs_date_from_time($time) {
	return ($time > 0) ? date(CACTI_DATE_TIME_FORMAT, $time) : '';
}

/**
 * Computes the next scheduled run time aligned to a repeating interval
 * (e.g. the next hour/day boundary plus a configured offset), or 0 if
 * scheduling is disabled. Called from
 * plugin_routerconfigs_download_config() to compute a device's next
 * retry attempt time.
 *
 * @param int $time      The reference Unix timestamp to compute the
 *                       next run relative to.
 * @param int $schedule  The number of interval units to offset by (0
 *                       disables scheduling).
 * @param int $multipler The interval size in seconds (e.g. 3600 for
 *                       hourly); 0 disables scheduling.
 * @param int $hour      An additional hour offset to add; defaults to
 *                       0.
 *
 * @return int The computed next run Unix timestamp, or 0 if scheduling
 *             is disabled.
 */
function plugin_routerconfigs_nexttime($time, $schedule, $multipler, $hour = 0) {
	if ($schedule == 0 || $multipler == 0) {
		return 0;
	} else {
		$next = $time - ($time % $multipler) + ($schedule * $multipler) + ($hour * 3600);

		/*
				printf("\n%10d - %4d + %5d (%2d * %5d) + %6d = %10d (%10d)\n\n", $time, ($time % 3600),
					($schedule * $multipler), $schedule, $multipler,
					($hour * 3600), $time - ($time % 3600) + ($schedule * $multipler) + ($hour * 3600), $next);
		*/
		return $next;
	}
}

/**
 * Returns the first non-empty value from a list of candidates, used to
 * implement a device -> device type -> global setting fallback chain.
 * Called from plugin_routerconfigs_download_config() to resolve a
 * device's effective timeout/sleep/connection-type/elevated settings.
 *
 * @param array $array The candidate values to check in order.
 * @param bool  $debug Unused debug flag (kept for interface parity);
 *                     defaults to false.
 *
 * @return mixed The first non-empty candidate value, or false if all are
 *               empty.
 */
function plugin_routerconfigs_getfirst($array, $debug = false) {
	$count = 0;

	foreach ($array as $item) {
		$count++;

		if (!empty($item)) {
			return $item;
		}
	}

	return false;
}

/**
 * Displays the raw content of a device's stored backup configuration
 * file (looked up by a specific backup id, or the most recent backup for
 * a device id), validating that the resolved file path stays within the
 * device's configured backup directory before reading it. Called from
 * router-backups.php's and router-devices.php's view_device_config()
 * dispatch handlers.
 *
 * @param int    $backup_id   A specific plugin_routerconfigs_backups.id
 *                            to display; defaults to 0 (use $device_id
 *                            instead).
 * @param int    $device_id   A device id to display the most recent
 *                            backup for, when $backup_id is not
 *                            supplied; defaults to 0.
 * @param string $failure_url A URL to redirect to if no matching backup
 *                            is found; defaults to '' (no redirect).
 *
 * @return void Outputs the backup file content page directly, or
 *              redirects to $failure_url if no backup is found.
 */
function plugin_routerconfigs_view_device_config($backup_id = 0, $device_id = 0, $failure_url = '') {
	$device = [];

	if (!empty($backup_id)) {
		$device = db_fetch_row_prepared('SELECT prb.*, prd.hostname, prd.ipaddress
			FROM plugin_routerconfigs_devices AS prd
			INNER JOIN plugin_routerconfigs_backups AS prb
			ON prb.device=prd.id
			WHERE prb.id=?',
			[$backup_id]);
	} elseif (!empty($device_id)) {
		$device = db_fetch_row_prepared('SELECT prb.*, prd.hostname, prd.ipaddress
			FROM plugin_routerconfigs_devices AS prd
			INNER JOIN plugin_routerconfigs_backups AS prb
			ON prb.device=prd.id
			WHERE prd.id=?
			ORDER BY btime DESC',
			[$device_id]);
	}

	if (isset($device['id'])) {
		ini_set('memory_limit', '256M');

		$filepath = plugin_routerconfigs_dir($device['directory']) . basename($device['filename']);
		$resolved = plugin_routerconfigs_backup_path($device);

		if ($resolved !== false && is_file($resolved)) {
			$lines = @file($resolved);

			if ($lines === false) {
				$lines = [__("File '%s' failed to load", $filepath, 'routerconfigs')];
			}
		} elseif (plugin_routerconfigs_backup_path($device, false) === false) {
			$lines = [__('File path validation failed', 'routerconfigs')];
		} else {
			$lines = [__("File '%s' was not found", $filepath, 'routerconfigs')];
		}

		top_header();

		display_tabs();

		html_start_box('', '100%', false, 4, 'center', '');

		form_alternate_row();

		print '<td><h2>' . __('Router Config for %s (%s)', html_escape($device['hostname']), html_escape($device['ipaddress']), 'routerconfigs') . '<br>';
		print __('Backup from %s', plugin_routerconfigs_date_from_time($device['btime']), 'routerconfigs') . '</h2>';
		print __('File: %s/%s', html_escape($device['directory']), html_escape($device['filename']), 'routerconfigs');
		print '<br><textarea style="background: white; width:100%; height: auto;" rows=36 cols=120>';
		print html_escape(implode($lines));
		print '</textarea></td></tr>';

		html_end_box(false);
		bottom_footer();
	} elseif (!empty($failure_url)) {
		header('Location: ' . $failure_url);
		exit;
	}
}
