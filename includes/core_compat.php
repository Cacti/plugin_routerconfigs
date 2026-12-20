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
	$feature = strtolower(trim($feature));

	if ($feature === '') {
		return false;
	}

	if (str_starts_with($feature, 'function:')) {
		return function_exists(substr($feature, 9));
	}

	if (str_starts_with($feature, 'class:')) {
		return class_exists(substr($feature, 6));
	}

	if (str_starts_with($feature, 'extension:')) {
		return extension_loaded(substr($feature, 10));
	}

	switch ($feature) {
		case 'csp_nonce':
			return class_exists('CactiSecureHeaders');

		case 'process_command':
			return function_exists('cacti_process_command') || function_exists('proc_open') || function_exists('exec');

		case 'sql_save':
			return function_exists('sql_save');

		case 'db_prepared':
			return function_exists('db_fetch_row_prepared') && function_exists('db_execute_prepared');

		case 'html_escape':
			return function_exists('html_escape');

		case 'cacti_sizeof':
			return function_exists('cacti_sizeof');

		case 'ssh2':
			return extension_loaded('ssh2');

		case 'cacti_version':
			return isset($GLOBALS['config']['cacti_version']) && is_string($GLOBALS['config']['cacti_version']) && $GLOBALS['config']['cacti_version'] !== '';

		default:
			return false;
	}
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
	$output    = [];
	$exit_code = 1;

	if (trim($command) === '' || str_contains($command, "\0")) {
		return false;
	}

	$argv = [$command];

	foreach ($args as $arg) {
		$arg_str = (string) $arg;

		if (str_contains($arg_str, "\0")) {
			return false;
		}

		$argv[] = $arg_str;
	}

	if (function_exists('cacti_process_command')) {
		$result    = cacti_process_command($command, $args, $output, $exit_code);
		$output    = is_array($output) ? $output : [];
		$exit_code = is_int($exit_code) ? $exit_code : ($result ? 0 : 1);

		return (bool) $result && $exit_code === 0;
	}

	if (function_exists('proc_open')) {
		$descriptors = [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];

		$process = @proc_open($argv, $descriptors, $pipes);

		if (is_resource($process)) {
			fclose($pipes[0]);
			stream_set_blocking($pipes[1], false);
			stream_set_blocking($pipes[2], false);

			$stdout  = '';
			$streams = [$pipes[1], $pipes[2]];

			while ($streams !== []) {
				$read   = $streams;
				$write  = null;
				$except = null;

				if (@stream_select($read, $write, $except, 5) === false) {
					break;
				}

				foreach ($read as $stream) {
					$chunk = fread($stream, 8192);

					if ($chunk === false || $chunk === '') {
						if (feof($stream)) {
							$idx = array_search($stream, $streams, true);

							if ($idx !== false) {
								unset($streams[$idx]);
								$streams = array_values($streams);
							}
						}
						continue;
					}

					if ($stream === $pipes[1]) {
						$stdout .= $chunk;
					}
				}
			}

			fclose($pipes[1]);
			fclose($pipes[2]);
			$exit_code = proc_close($process);

			$trimmed = rtrim($stdout, "\r\n");

			if ($trimmed !== '') {
				$output = preg_split('/\r\n|\r|\n/', $trimmed);
			}

			return $exit_code === 0;
		}

		return false;
	}

	if (function_exists('exec')) {
		$escaped = [];

		foreach ($argv as $part) {
			$escaped[] = function_exists('cacti_escapeshellarg') ? cacti_escapeshellarg($part) : escapeshellarg($part);
		}

		exec(implode(' ', $escaped), $lines, $code);
		$output    = is_array($lines) ? $lines : [];
		$exit_code = (int) $code;

		return $exit_code === 0;
	}

	return false;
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
	if ($result === false || $result === null || $result === '') {
		return false;
	}

	if (is_bool($result)) {
		return $result;
	}

	if (is_int($result)) {
		return $result > 0;
	}

	if (is_string($result)) {
		return ctype_digit($result) && (int) $result > 0;
	}

	return false;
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
	$normalized = strtolower(trim($status));
	$text       = $label !== '' ? $label : $status;
	$escaped    = function_exists('html_escape')
		? html_escape($text)
		: htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

	$class_map = [
		'up'           => 'deviceUp',
		'ok'           => 'deviceUp',
		'success'      => 'deviceUp',
		'compliant'    => 'deviceUp',
		'enabled'      => 'deviceUp',
		'online'       => 'deviceUp',
		'down'         => 'deviceDown',
		'error'        => 'deviceDown',
		'failed'       => 'deviceDown',
		'noncompliant' => 'deviceDown',
		'critical'     => 'deviceDown',
		'offline'      => 'deviceDown',
		'recovering'   => 'deviceRecovering',
		'warning'      => 'deviceRecovering',
		'warn'         => 'deviceRecovering',
		'drifted'      => 'deviceRecovering',
		'pending'      => 'deviceRecovering',
		'disabled'     => 'deviceDisabled',
		'inactive'     => 'deviceDisabled',
		'unknown'      => 'deviceUnknown',
	];

	$css_class = $class_map[$normalized] ?? 'deviceUnknown';

	return '<span class=\'rc-status-pill ' . $css_class . '\'>' . $escaped . '</span>';
}
