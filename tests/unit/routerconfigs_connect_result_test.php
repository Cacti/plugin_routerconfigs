<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Connect() returns 0 only when a connection is ready to use. The backup
 * flow (plugin_routerconfigs_download_config()) treats 0 as connected and
 * any other value as a failure, so a device whose name does not resolve,
 * or whose SSH shell cannot be opened, must not report 0.
 */

require_once __DIR__ . '/../../includes/functions.php';

/**
 * SSH transport doubles: the ssh2 calls are replaced so Connect() runs
 * without a network, and the resolved address can be set directly.
 */
trait RouterconfigsConnectResultTransport {
	/** @var bool Whether the interactive shell opens. */
	public $test_shell = true;

	/** @var array<int, string> Log lines written. */
	public $test_log = [];

	public function setResolvedIp(string $ip): static {
		$this->ip = $ip;

		return $this;
	}

	protected function sshAvailable() {
		return true;
	}

	protected function sshConnect() {
		return (object) ['connected' => true];
	}

	protected function sshAuthPassword() {
		return true;
	}

	protected function sshHostKey() {
		return ['type' => 'ssh-ed25519', 'fingerprint' => 'AA:BB'];
	}

	protected function sshShell() {
		return $this->test_shell ? (object) ['shell' => true] : false;
	}

	function Log($message) {
		$this->test_log[] = (string) $message;
	}
}

class RouterconfigsConnectResultSsh extends PHPSsh {
	use RouterconfigsConnectResultTransport;
}

class RouterconfigsConnectResultScp extends PHPScp {
	use RouterconfigsConnectResultTransport;
}

class RouterconfigsConnectResultSftp extends PHPSftp {
	use RouterconfigsConnectResultTransport;
}

class RouterconfigsConnectResultTelnet extends PHPTelnet {
	use RouterconfigsConnectResultTransport;
}

/**
 * Build a transport for a device at 192.0.2.1.
 *
 * @param string $class The transport double's class name.
 *
 * @return PHPConnection
 */
function rc_connect_result_transport(string $class): PHPConnection {
	return new $class(['promptuser' => 'Username:'], ['id' => 4, 'ipaddress' => '192.0.2.1'], 'admin', 'secret', '', false, false);
}

// read_config_option() stubs to '', so host key verification is off here;
// SshHostKeyVerificationTest covers it.
describe('Connect() result', function () {
	it('reports an unresolved device address as a failure', function (string $class) {
		$connection = rc_connect_result_transport($class)->setResolvedIp('');

		expect($connection->Connect())->toBe(2)
			->and($connection->test_log)->toContain($connection->ConnectError(2));
	})->with([
		'ssh'    => [RouterconfigsConnectResultSsh::class],
		'scp'    => [RouterconfigsConnectResultScp::class],
		'sftp'   => [RouterconfigsConnectResultSftp::class],
		'telnet' => [RouterconfigsConnectResultTelnet::class],
	])->covers(PHPSsh::class, PHPScp::class, PHPSftp::class, PHPTelnet::class);

	it('reports an SSH shell that does not open as a failure', function () {
		$connection             = rc_connect_result_transport(RouterconfigsConnectResultSsh::class);
		$connection->test_shell = false;

		expect($connection->Connect())->not->toBe(0)
			->and($connection->test_log)->not->toContain('DEBUG: okay: logged in...');
	})->covers(PHPSsh::class);

	it('reports a working SSH session as connected', function (string $class) {
		$connection = rc_connect_result_transport($class);

		expect($connection->Connect())->toBe(0)
			->and($connection->test_log)->toContain('DEBUG: okay: logged in...');
	})->with([
		'ssh'  => [RouterconfigsConnectResultSsh::class],
		'scp'  => [RouterconfigsConnectResultScp::class],
		'sftp' => [RouterconfigsConnectResultSftp::class],
	])->covers(PHPSsh::class, PHPScp::class, PHPSftp::class);
});
