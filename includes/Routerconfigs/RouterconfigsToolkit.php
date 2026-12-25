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

namespace Cacti\Plugin\Routerconfigs;

/**
 * Namespaced toolkit for Routerconfigs compatibility, secret masking,
 * baseline compliance checks, backup retention planning, and target validation.
 */
final class RouterconfigsToolkit {
	/**
	 * Checks whether the running Cacti core or PHP environment supports a named
	 * capability, allowing plugin code to degrade gracefully across versions.
	 *
	 * @param string $feature Capability identifier (e.g. 'csp_nonce', 'sql_save',
	 *                        'db_prepared', 'process_command', 'ssh2').
	 *
	 * @return bool True when the capability is available.
	 */
	public static function coreSupports(string $feature): bool {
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
	public static function processCommand(string $command, array $args = [], ?array &$output = null, ?int &$exit_code = null): bool {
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
	public static function sqlSaveOk(mixed $result): bool {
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
	public static function statusPill(string $status, string $label = ''): string {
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

	/**
	 * Masks sensitive credentials and shared secrets across Cisco IOS/NX-OS/ASA,
	 * Juniper Junos, and MikroTik RouterOS configurations before diffing,
	 * emailing, or displaying configuration text.
	 *
	 * @param string $config_text Raw device configuration text.
	 *
	 * @return string Configuration text with secret values replaced by '[REDACTED]'.
	 */
	public static function maskSecrets(string $config_text): string {
		if ($config_text === '') {
			return '';
		}

		$patterns = [
			// Cisco enable secret / enable password (with optional level and encryption type digit)
			'/^([ \t]*enable[ \t]+(?:secret|password)(?:[ \t]+level[ \t]+[0-9]+)?(?:[ \t]+[0-9]+)?[ \t]+)(?:"[^"\r\n]*"|\S+)(.*)$/im' => '$1[REDACTED]$2',
			// Cisco / generic password 7 / secret <type> <value>
			'/^([^\r\n]*\b(?:password|secret)[ \t]+(?:0|4|5|6|7|8|9)[ \t]+)(?:"[^"\r\n]*"|\S+)(.*)$/im' => '$1[REDACTED]$2',
			// Username password without explicit encryption type digit
			'/^([ \t]*username[ \t]+\S+(?:[ \t]+privilege[ \t]+[0-9]+)?[ \t]+(?:password|secret)[ \t]+)(?![0-9]+[ \t])(?:"[^"\r\n]*"|\S+)(.*)$/im' => '$1[REDACTED]$2',
			// Cisco SNMP community strings (keep trailing RO/RW/ACL tokens)
			'/^([ \t]*snmp-server[ \t]+community[ \t]+)\S+(.*)$/im' => '$1[REDACTED]$2',
			// TACACS+ and RADIUS server keys (with optional encryption type digit)
			'/^([ \t]*(?:tacacs-server|radius-server)[ \t]+(?:[^\r\n]*?[ \t]+)?key(?:[ \t]+[0-9]+)?[ \t]+)(?:"[^"\r\n]*"|\S+)(.*)$/im' => '$1[REDACTED]$2',
			// IPsec / IKE pre-shared-key (Cisco, Juniper ascii-text/hexadecimal, MikroTik key=value)
			'/^([^\r\n]*\bpre-shared-key[ \t]*=[ \t]*)(?:"[^"\r\n]*"|[^\s"\r\n]+)(.*)$/im' => '$1[REDACTED]$2',
			'/^([^\r\n]*\bpre-shared-key(?:[ \t]+(?:ascii-text|hexadecimal|address[ \t]+\S+[ \t]+key|key|[0-9]+))?[ \t]+)(?:"[^"\r\n]*"|\S+)(.*)$/im' => '$1[REDACTED]$2',
			// Juniper encrypted-password "..."
			'/^([^\r\n]*\bencrypted-password[ \t]+)"[^"\r\n]*"(.*)$/im' => '$1"[REDACTED]"$2',
			// MikroTik password="..." / secret="..."
			'/(\b(?:password|secret)=)"[^"\r\n]*"/i' => '$1"[REDACTED]"',
			'/(\b(?:password|secret)=)[^\s"\r\n]+/i' => '$1[REDACTED]',
		];

		$masked = $config_text;

		foreach ($patterns as $pattern => $replacement) {
			$next = preg_replace($pattern, $replacement, $masked);

			if ($next !== null) {
				$masked = $next;
			}
		}

		return $masked;
	}

	/**
	 * Checks a device configuration against an approved baseline of required lines
	 * and forbidden regex patterns (issue #204). Matched forbidden lines are
	 * masked before being returned so secrets are never leaked in reports.
	 *
	 * @param string $config_text        Device configuration text.
	 * @param array  $required_lines     Lines that must be present (trimmed exact match).
	 * @param array  $forbidden_patterns Case-insensitive regex patterns (without delimiters)
	 *                                   that must not match any configuration line.
	 *
	 * @return array{compliant: bool, missing: array<int, string>, forbidden: array<int, array<string, mixed>>}
	 */
	public static function checkBaseline(string $config_text, array $required_lines, array $forbidden_patterns = []): array {
		$raw_lines     = $config_text === '' ? [] : preg_split('/\r\n|\r|\n/', $config_text);
		$trimmed_lines = [];

		foreach ($raw_lines as $line) {
			$trimmed_lines[] = trim((string) $line);
		}

		$line_lookup = array_flip($trimmed_lines);
		$missing     = [];

		foreach ($required_lines as $required) {
			if (!is_string($required)) {
				continue;
			}

			$needle = trim($required);

			if ($needle === '') {
				continue;
			}

			if (!isset($line_lookup[$needle])) {
				$missing[] = $needle;
			}
		}

		$forbidden = [];

		foreach ($forbidden_patterns as $pattern) {
			if (!is_string($pattern)) {
				continue;
			}

			$pattern = trim($pattern);

			if ($pattern === '') {
				continue;
			}

			$compiled = function_exists('plugin_routerconfigs_regex')
				? plugin_routerconfigs_regex($pattern)
				: self::compileSafeRegex($pattern);

			if ($compiled === null) {
				continue;
			}

			foreach ($trimmed_lines as $idx => $line) {
				if ($line === '') {
					continue;
				}

				if (@preg_match($compiled, $line) === 1) {
					$forbidden[] = [
						'pattern' => $pattern,
						'line'    => $idx + 1,
						'text'    => self::maskSecrets($line),
					];
				}
			}
		}

		return [
			'compliant' => $missing === [] && $forbidden === [],
			'missing'   => $missing,
			'forbidden' => $forbidden,
		];
	}

	/**
	 * Compiles an un-delimited case-insensitive regex pattern safely when
	 * plugin_routerconfigs_regex() is not loaded.
	 *
	 * @param string $pattern Raw regex pattern without delimiters.
	 *
	 * @return string|null Delimited regex or null when invalid.
	 */
	public static function compileSafeRegex(string $pattern): ?string {
		$escaped = preg_replace('/(?<!\\\\)(?:\\\\\\\\)*\K~/', '\\~', $pattern);

		if ($escaped === null) {
			return null;
		}

		// Reject a trailing unescaped backslash that would escape the closing delimiter.
		if (preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\$/', $escaped) === 1) {
			return null;
		}

		$compiled = '~' . $escaped . '~i';

		if (@preg_match($compiled, '') === false) {
			return null;
		}

		return $compiled;
	}

	/**
	 * Computes a deterministic backup retention plan, always preserving at least
	 * the newest $keep_count backups and pruning only older backups that exceed
	 * $max_age_days.
	 *
	 * @param array $backups      List of backup records containing 'btime' (or 'timestamp')
	 *                            and optional 'id'.
	 * @param int   $keep_count   Minimum number of newest backups to keep unconditionally.
	 * @param int   $max_age_days Maximum age in days before eligible backups are pruned.
	 * @param int   $now          Reference Unix timestamp (defaults to current time()).
	 *
	 * @return array{keep: array<int, array<string, mixed>>, prune: array<int, array<string, mixed>>}
	 */
	public static function backupRetentionPlan(array $backups, int $keep_count = 30, int $max_age_days = 90, int $now = 0): array {
		$now          = $now > 0 ? $now : time();
		$keep_count   = max(0, $keep_count);
		$max_age_days = max(0, $max_age_days);
		$cutoff       = $max_age_days > 0 ? ($now - ($max_age_days * 86400)) : 0;

		$indexed = [];

		foreach (array_values($backups) as $pos => $entry) {
			if (!is_array($entry)) {
				continue;
			}

			$ts = 0;

			if (isset($entry['btime'])) {
				$ts = (int) $entry['btime'];
			} elseif (isset($entry['timestamp'])) {
				$ts = (int) $entry['timestamp'];
			} elseif (isset($entry['time'])) {
				$ts = (int) $entry['time'];
			}

			$id = isset($entry['id']) ? (int) $entry['id'] : 0;

			$indexed[] = [
				'ts'    => $ts,
				'id'    => $id,
				'pos'   => $pos,
				'entry' => $entry,
			];
		}

		usort($indexed, static function (array $a, array $b): int {
			if ($a['ts'] !== $b['ts']) {
				return $b['ts'] <=> $a['ts'];
			}

			if ($a['id'] !== $b['id']) {
				return $b['id'] <=> $a['id'];
			}

			return $a['pos'] <=> $b['pos'];
		});

		$keep  = [];
		$prune = [];

		foreach ($indexed as $rank => $item) {
			if ($rank < $keep_count) {
				$keep[] = $item['entry'];
				continue;
			}

			if ($max_age_days > 0 && $item['ts'] < $cutoff) {
				$prune[] = $item['entry'];
			} else {
				$keep[] = $item['entry'];
			}
		}

		return [
			'keep'  => $keep,
			'prune' => $prune,
		];
	}

	/**
	 * Validates and normalizes a device connection target (address, port, protocol).
	 *
	 * @param string $address  IPv4, IPv6, or RFC-compliant hostname.
	 * @param int    $port     TCP/UDP port number in the range 1..65535.
	 * @param string $protocol Transport protocol ('ssh', 'telnet', 'tftp', or 'scp').
	 *
	 * @return array{valid: bool, address: string, port: int, protocol: string, type: string, error: string}
	 */
	public static function normalizeDeviceTarget(string $address, int $port = 22, string $protocol = 'ssh'): array {
		$protocol = strtolower(trim($protocol));

		if (preg_match('/[\x00-\x1f\x7f]/', $address) === 1) {
			return [
				'valid'    => false,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => '',
				'error'    => 'Address contains control characters or NUL bytes',
			];
		}

		$address = trim($address);

		$allowed_protocols = ['ssh', 'telnet', 'tftp', 'scp'];

		if (!in_array($protocol, $allowed_protocols, true)) {
			return [
				'valid'    => false,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => '',
				'error'    => 'Unsupported protocol; expected ssh, telnet, tftp, or scp',
			];
		}

		if ($port < 1 || $port > 65535) {
			return [
				'valid'    => false,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => '',
				'error'    => 'Port must be between 1 and 65535',
			];
		}

		if ($address === '' || strlen($address) > 253 || preg_match('/[\s\x00-\x1f\x7f]/', $address) === 1) {
			return [
				'valid'    => false,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => '',
				'error'    => 'Address is empty, too long, or contains invalid characters',
			];
		}

		if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			return [
				'valid'    => true,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => 'ipv4',
				'error'    => '',
			];
		}

		if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			return [
				'valid'    => true,
				'address'  => strtolower($address),
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => 'ipv6',
				'error'    => '',
			];
		}

		if (preg_match('/^[0-9.]+$/', $address) === 1 || preg_match('/\.[0-9]+$/', $address) === 1) {
			return [
				'valid'    => false,
				'address'  => $address,
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => '',
				'error'    => 'Address is neither a valid IP address nor a valid hostname',
			];
		}

		if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D', $address) === 1) {
			return [
				'valid'    => true,
				'address'  => strtolower($address),
				'port'     => $port,
				'protocol' => $protocol,
				'type'     => 'hostname',
				'error'    => '',
			];
		}

		return [
			'valid'    => false,
			'address'  => $address,
			'port'     => $port,
			'protocol' => $protocol,
			'type'     => '',
			'error'    => 'Address is neither a valid IP address nor a valid hostname',
		];
	}
}
