<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The backup summary email lists device names, errors and file names that
 * come from devices and their output; they are escaped in the HTML body.
 */

require_once __DIR__ . '/../Support/PageHarness.php';

describe('plugin_routerconfigs_message_devicetable()', function () {
	it('escapes the hostname and failure reason of a failed device', function () {
		$message = '';

		plugin_routerconfigs_message_devicetable($message, [
			['hostname' => '<b>core-sw1</b>', 'lasterror' => 'ERROR: <i>timeout</i>'],
		], true);

		expect($message)->toContainEscaped('<b>core-sw1</b>')
			->toContainEscaped('ERROR: <i>timeout</i>');
	})->covers('plugin_routerconfigs_message_devicetable');

	it('escapes the hostname and file name of a backed-up device', function () {
		$message = '';

		plugin_routerconfigs_message_devicetable($message, [
			['hostname' => '<b>core-sw1</b>', 'lastfile' => '<i>core-sw1.cfg</i>'],
		], false);

		expect($message)->toContainEscaped('<b>core-sw1</b>')
			->toContainEscaped('<i>core-sw1.cfg</i>')
			->toContain('<th>Filename</th>');
	})->covers('plugin_routerconfigs_message_devicetable');
});
