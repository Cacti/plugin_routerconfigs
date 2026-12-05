<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('Text/Util/String.php converts ISO-8859-1/UTF-8 and measures UTF-8 length without deprecated utf8_encode/utf8_decode', function () {
	$root = dirname(__DIR__, 2);
	$src  = (string) file_get_contents($root . '/Text/Util/String.php');

	expect($src)->not->toMatch('/\butf8_(encode|decode)\s*\(/');

	require_once $root . '/Text/Util/Util.php';
	require_once $root . '/Text/Util/String.php';

	$deprecations = [];
	set_error_handler(function (int $severity, string $message) use (&$deprecations) : bool {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;
		}

		return true;
	});

	try {
		$utf8 = Horde_String::convertCharset("\xE9", 'ISO-8859-1', 'UTF-8');
		$iso  = Horde_String::convertCharset($utf8, 'UTF-8', 'ISO-8859-1');
		$len  = Horde_String::length('café', 'UTF-8');
	} finally {
		restore_error_handler();
	}

	expect($deprecations)->toBe([]);
	expect($utf8)->toBe('é');
	expect($iso)->toBe("\xE9");
	expect($len)->toBe(4);
});
