<?php

declare(strict_types = 1);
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

require_once(__DIR__ . '/PHPConnection.php');

/*
The following PHPSsh class is based loosely on code by Abdul Pallares
adapted from code found on the PHP website in the public domain but
has been heavily modified to work with this plugin and the cacti base
system.

PHPTelnet now relies on the above PHPConnection class which must be
included to have proper functionality.  Most common connection code is
now within PHPConnection with only SSH specific code in this class
*/
class PHPScp extends PHPConnection implements ShellSsh {
	/** @var int */
	var $show_connect_error = 1;

	/*
	0 = success
	1 = couldn't open network connection
	2 = unknown host
	3 = login failed
	4 = No ssh2 extension
	5 = Error enabling device
	*/
	/**
	 * Initializes an SCP connection for a device. Called when a new PHPScp
	 * object is constructed for a backup attempt.
	 *
	 * @param array  $devicetype   The device type row (prompt patterns,
	 *                             commands, etc.) for this device.
	 * @param array  $device       The device row being connected to.
	 * @param string $user         The login username.
	 * @param string $pass         The login password.
	 * @param string $enablepw     The enable/elevated password, if any.
	 * @param bool   $buffer_debug Whether to buffer verbose per-line debug
	 *                             output; defaults to false.
	 * @param bool   $elevated     Whether this device type is always
	 *                             considered enabled/elevated; defaults to
	 *                             false.
	 *
	 * @return void
	 */
	function __construct($devicetype, $device, $user, $pass, $enablepw, $buffer_debug = false, $elevated = false) {
		parent::__construct('SCP', $devicetype, $device, $user, $pass, $enablepw, $buffer_debug, $elevated);
	}

	/**
	 * Opens and authenticates an SSH connection for SCP use, verifying the
	 * remote host's SSH key against any previously recorded fingerprint.
	 * Called from the backup flow before downloading a device's
	 * configuration file via Download().
	 *
	 * @return int 0 on success, or a nonzero result code (also recordable
	 *             via ConnectError()) on failure.
	 */
	function Connect() {
		$rv = 0;

		if (!$this->sshAvailable()) {
			$this->Log("DEBUG: PHP doesn't have the ssh2 module installed");
			$this->Log('DEBUG: Follow the installation instructions in the official manual at http://www.php.net/manual/en/ssh2.installation.php');

			$rv = 4;

			return $rv;
		}

		if (!strlen($this->ip)) {
			$rv = 2;
		} elseif (!$this->connection = $this->sshConnect()) {
			$rv = 1;
		} elseif (!plugin_routerconfigs_verify_ssh_hostkey($this->device['id'], $this->sshHostKey())) {
			$this->Log('ERROR: SSH host key verification failed for ' . $this->server);

			return RCONFIG_CONNECT_HOSTKEY_FAILED;
		} elseif (!$this->sshAuthPassword()) {
			$rv = 3;
		} else {
			$this->Log('DEBUG: okay: logged in...');
		}

		if ($rv) {
			$error = $this->ConnectError($rv);

			$this->Log($error ?? '');
		}

		return $rv; // everything goes well ;)
	}

	/**
	 * Downloads the device's configured configuration file via SCP, either
	 * using PHP's built-in ssh2_scp_recv() wrapper or an external scp
	 * binary (when configured, and only when SSH host key verification is
	 * disabled, since the external binary can't reuse this instance's
	 * already-verified connection). Called from the backup flow after a
	 * successful Connect().
	 *
	 * @param string $filename   The local filename to save the downloaded
	 *                           config as.
	 * @param string $backuppath The local directory to save the downloaded
	 *                           config into.
	 *
	 * @return bool|void True/false result of the internal SCP receive, or
	 *                   no return value when using the external scp
	 *                   binary (the transfer runs in the background).
	 */
	function Download($filename, $backuppath) {
		$scp_path   = read_config_option('routerconfigs_scp_path');
		$scp_source = $this->deviceType['configfile'];
		$scp_dest   = $backuppath . $filename;

		if (!empty($scp_path) && read_config_option('routerconfigs_verify_hostkey') == 'on') {
			$this->Log('ERROR: External SCP is disabled while SSH host key verification is enabled because it cannot reuse the verified connection');

			return false;
		}

		if (empty($scp_path)) {
			$this->Log("DEBUG: Using PHP Internal 'ssh2_scp_recv' command");
			$this->Log("DEBUG: Attempting to download '$scp_source' to '$scp_dest'");

			// Receive into a private staging directory and rename the file into
			// place, so no other user can swap the file or a link at the
			// destination while it is written.
			$staging = plugin_routerconfigs_staging_dir(dirname($scp_dest));

			if ($staging === false) {
				return false;
			}

			$temp = $staging . DIRECTORY_SEPARATOR . 'incoming';
			$ok   = $this->sshScpRecv($scp_source, $temp) && plugin_routerconfigs_staging_publish($temp, $scp_dest);

			plugin_routerconfigs_staging_remove($staging);

			return $ok;
		} else {
			$this->Log("DEBUG: Using external '$scp_path' command");

			$scp_args = cacti_escapeshellarg($this->user . '@' . $this->socketHost($this->server) . ':' . $scp_source) . ' ' . cacti_escapeshellarg($scp_dest);

			$this->Log("DEBUG: Using external '$scp_path' command with \"$scp_args\"");

			exec_background($scp_path, $scp_args);
		}
	}

	/**
	 * Translates a Connect()/Download() numeric result code into a
	 * human-readable error message, recording the code on $this->error.
	 * Called from Connect() when a nonzero result is returned.
	 *
	 * @param int $num The result code to translate.
	 *
	 * @return string|null The corresponding error message, or null if
	 *                     $show_connect_error is disabled or the code is
	 *                     unrecognized.
	 */
	function ConnectError($num) {
		if ($this->show_connect_error) {
			$this->error = $num;

			switch ($num) {
				case 1:
					return 'WARNING: Unable to open ssh network connection';
				case 2:
					return 'ERROR: Unknown host';
				case 3:
					return 'ERROR: SSH login failed';
				case 4:
					return "ERROR: PHP doesn't have the ssh2 module installed\nFollow the installation instructions in the official manual: http://www.php.net/manual/en/ssh2.installation.php";
				case 5:
					return 'ERROR: Bad download of config';
				case 6:
					return 'ERROR: SSH access not Permitted';
				case 7:
					return 'ERROR: SSH no Config uploaded from Router';
				case 8:
					return "NOTICE: SSH Timeout of {$this->timeout} seconds has been reached";
				case 9:
					return 'ERROR: SSH Enable login failed';
			}

			return null;
		}

		return null;
	}
}

PHPConnection::AddType('PHPScp','scp');
