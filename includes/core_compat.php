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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/Routerconfigs/RouterconfigsToolkit.php';

use Cacti\Plugin\Routerconfigs\RouterconfigsToolkit;

/**
 * Checks whether the running Cacti core or PHP environment supports a named
 * capability, allowing plugin code to degrade gracefully across versions.
 *
 * @param string $feature Capability identifier (e.g. 'csp_nonce', 'sql_save',
 *                        'db_prepared', 'process_command', 'ssh2').
 *
 * @return bool True when the capability is available.
 */
function routerconfigs_core_supports(string $feature): bool {
	return RouterconfigsToolkit::coreSupports($feature);
}

/**
 * Executes an external command safely without shell interpolation when
 * arguments are supplied, delegating to cacti_process_command() if available.
 *
 * @param string     $command   Executable name or path.
 * @param array      $args      Positional command arguments.
 * @param array|null $output    Populated with output lines on completion.
 * @param int|null   $exit_code Populated with process exit status.
 *
 * @return bool True when the command exited with status 0.
 */
function routerconfigs_process_command(string $command, array $args = [], ?array &$output = null, ?int &$exit_code = null): bool {
	return RouterconfigsToolkit::processCommand($command, $args, $output, $exit_code);
}

/**
 * Checks whether a Cacti sql_save() return value represents a successful save.
 * sql_save() returns the saved row ID (positive integer or numeric string) or
 * false on failure.
 *
 * @param mixed $result Return value from sql_save().
 *
 * @return bool True when the save succeeded.
 */
function routerconfigs_sql_save_ok($result): bool {
	return RouterconfigsToolkit::sqlSaveOk($result);
}

/**
 * Renders an HTML status pill badge with escaped text and a normalized Cacti
 * status class.
 *
 * @param string $status Status key (e.g. 'up', 'down', 'warning', 'disabled').
 * @param string $label  Optional display label; defaults to $status.
 *
 * @return string Safe HTML span element.
 */
function routerconfigs_status_pill(string $status, string $label = ''): string {
	return RouterconfigsToolkit::statusPill($status, $label);
}
