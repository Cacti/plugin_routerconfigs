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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

describe('fuzz: routerconfigs_mask_secrets', function () {
	it('handles empty, binary, NUL-byte, and malformed inputs without warnings or exceptions', function () {
		$inputs = [
			'',
			"\0\0\0",
			str_repeat('A', 8192),
			"enable secret\r\npassword 7\r\nsnmp-server community\r",
			"tacacs-server key \0secret\nradius-server key \xff\xfe",
			"pre-shared-key=\"unclosed\n",
		];

		foreach ($inputs as $input) {
			$out = routerconfigs_mask_secrets($input);
			expect($out)->toBeString();
		}
	});
});

describe('fuzz: routerconfigs_check_baseline', function () {
	it('ignores invalid regexes and non-string rules without triggering PHP warnings', function () {
		$config = "hostname r1\ninterface eth0\n";
		$bad_patterns = [
			'[unclosed',
			'(unclosed',
			'*invalid',
			'~tilde~pattern~',
			'',
			null,
			123,
		];

		$res = routerconfigs_check_baseline($config, ['', null, 42, 'hostname r1'], $bad_patterns);

		expect($res)->toBe([
			'compliant' => true,
			'missing'   => [],
			'forbidden' => [],
		]);
	});
});

describe('fuzz: routerconfigs_normalize_device_target', function () {
	it('rejects control characters, NUL bytes, oversized hostnames, and injection payloads', function () {
		$bad_addresses = [
			'',
			'   ',
			"192.0.2.1\0",
			"192.0.2.1\nrm -rf /",
			"host\tname",
			str_repeat('a', 260) . '.example.com',
			'router;whoami',
			'$(id)',
			'999.999.999.999',
			'-leading-dash.example.com',
			'trailing-dash-.example.com',
		];

		foreach ($bad_addresses as $addr) {
			$res = routerconfigs_normalize_device_target($addr, 22, 'ssh');
			expect($res['valid'])->toBeFalse();
			expect($res['error'])->not->toBe('');
		}
	});
});

describe('fuzz: routerconfigs_process_command and status_pill', function () {
	it('rejects empty or NUL-byte commands and arguments safely', function () {
		$out  = null;
		$code = null;

		expect(routerconfigs_process_command('', [], $out, $code))->toBeFalse();
		expect($code)->toBe(1);
		expect($out)->toBe([]);

		expect(routerconfigs_process_command("echo\0bad", ['ok'], $out, $code))->toBeFalse();
		expect(routerconfigs_process_command('echo', ["ok\0bad"], $out, $code))->toBeFalse();
	});

	it('escapes XSS payloads in routerconfigs_status_pill', function () {
		$payloads = [
			'<script>alert(1)</script>',
			"' onmouseover='alert(1)",
			'"><img src=x onerror=alert(1)>',
		];

		foreach ($payloads as $payload) {
			$html = routerconfigs_status_pill($payload, $payload);
			expect($html)->not->toContain('<script>');
			expect($html)->not->toContain('<img');
			expect($html)->toStartWith("<span class='rc-status-pill deviceUnknown'>");
		}
	});
});
