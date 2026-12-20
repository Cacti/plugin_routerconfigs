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
 * Masks sensitive credentials and shared secrets across Cisco IOS/NX-OS/ASA,
 * Juniper Junos, and MikroTik RouterOS configurations before diffing,
 * emailing, or displaying configuration text.
 *
 * @param string $config_text Raw device configuration text.
 *
 * @return string Configuration text with secret values replaced by '[REDACTED]'.
 */
function routerconfigs_mask_secrets(string $config_text): string {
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
function routerconfigs_check_baseline(string $config_text, array $required_lines, array $forbidden_patterns = []): array {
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
			: routerconfigs_compile_safe_regex($pattern);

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
					'text'    => routerconfigs_mask_secrets($line),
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
function routerconfigs_compile_safe_regex(string $pattern): ?string {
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
function routerconfigs_backup_retention_plan(array $backups, int $keep_count = 30, int $max_age_days = 90, int $now = 0): array {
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
function routerconfigs_normalize_device_target(string $address, int $port = 22, string $protocol = 'ssh'): array {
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
