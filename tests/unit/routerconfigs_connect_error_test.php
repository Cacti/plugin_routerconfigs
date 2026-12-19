<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the result-code to message maps in PHPSsh::ConnectError()
 * and PHPTelnet::ConnectError(). The expected strings are the ones the
 * original switch statements returned.
 */

require_once __DIR__ . '/../../includes/functions.php';

/** A connection that skips the constructor, which resolves the device address. */
class RouterconfigsTestConnectErrorSsh extends PHPSsh {
	public function __construct() {
		$this->timeout = 30;
	}
}

/** A connection that skips the constructor, which resolves the device address. */
class RouterconfigsTestConnectErrorTelnet extends PHPTelnet {
	public function __construct() {
	}
}

dataset('routerconfigs_ssh_connect_errors', [
	[1, 'WARNING: Unable to open ssh network connection'],
	[2, 'ERROR: Unknown host'],
	[3, 'ERROR: SSH login failed'],
	[4, "ERROR: PHP doesn't have the ssh2 module installed\nFollow the installation instructions in the official manual: http://www.php.net/manual/en/ssh2.installation.php"],
	[5, 'ERROR: Bad download of config'],
	[6, 'ERROR: SSH access not Permitted'],
	[7, 'ERROR: SSH no Config uploaded from Router'],
	[8, 'NOTICE: SSH Timeout of 30 seconds has been reached'],
	[9, 'ERROR: SSH Enable login failed'],
	[0, null],
	[10, null],
]);

dataset('routerconfigs_telnet_connect_errors', [
	[1, 'ERROR: Unable to open telnet network connection'],
	[2, 'ERROR: Unknown host'],
	[3, 'ERROR: TELNET login failed'],
	[4, 'ERROR: Connect failed: Your servers PHP version is too low for PHP Telnet'],
	[5, 'ERROR: Bad download of config'],
	[6, 'ERROR: TELNET access not Permitted'],
	[7, 'ERROR: TELNET no Config uploaded from Router'],
	[9, 'ERROR: TELNET Enable login failed'],
	[0, ''],
	[8, ''],
]);

it('maps every SSH result code to its message', function (int $code, ?string $message) {
	$connection = new RouterconfigsTestConnectErrorSsh();

	expect($connection->ConnectError($code))->toBe($message);
	expect($connection->error())->toBe($code);
})->with('routerconfigs_ssh_connect_errors');

it('maps every telnet result code to its message', function (int $code, string $message) {
	$connection = new RouterconfigsTestConnectErrorTelnet();

	expect($connection->ConnectError($code))->toBe($message);
	expect($connection->error())->toBe($code);
})->with('routerconfigs_telnet_connect_errors');
