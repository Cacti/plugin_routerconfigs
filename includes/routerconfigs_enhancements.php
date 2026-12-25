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
 * Masks sensitive credentials and shared secrets across Cisco IOS/NX-OS/ASA,
 * Juniper Junos, and MikroTik RouterOS configurations before diffing,
 * emailing, or displaying configuration text.
 *
 * @param string $config_text Raw device configuration text.
 *
 * @return string Configuration text with secret values replaced by '[REDACTED]'.
 */
function routerconfigs_mask_secrets(string $config_text): string {
	return RouterconfigsToolkit::maskSecrets($config_text);
}

/**
 * Give distinct lines that mask to the same text comparison-local numbers.
 * Both renderers see only masked text. An unchanged line keeps its number
 * even if an insertion shifts it in the second backup.
 *
 * @param list<string> $before
 * @param list<string> $after
 *
 * @return array{list<string>, list<string>}
 */
function routerconfigs_mask_comparison(array $before, array $after): array {
	$variants = [];
	$mask = static function (string $line) use (&$variants): string {
		$masked = routerconfigs_mask_secrets($line);

		if ($masked === $line) {
			return $masked;
		}

		$variants[$masked] ??= [];
		$variants[$masked][$line] ??= count($variants[$masked]) + 1;

		return $masked . ' [' . $variants[$masked][$line] . ']';
	};

	return [array_map($mask, $before), array_map($mask, $after)];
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
	return RouterconfigsToolkit::checkBaseline($config_text, $required_lines, $forbidden_patterns);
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
	return RouterconfigsToolkit::compileSafeRegex($pattern);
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
	return RouterconfigsToolkit::backupRetentionPlan($backups, $keep_count, $max_age_days, $now);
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
	return RouterconfigsToolkit::normalizeDeviceTarget($address, $port, $protocol);
}
