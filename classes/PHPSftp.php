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

/**
 * The following PHPSsh class is based loosely on code by Abdul Pallares
 * adapted from code found on the PHP website in the public domain but
 * has been heavily modified to work with this plugin and the cacti base
 * system.
 *
 * PHPTelnet now relies on the above PHPConnection class which must be
 * included to have proper functionality.  Most common connection code is
 * now within PHPConnection with only SSH specific code in this class
 */
class PHPSftp extends PHPConnection implements ShellSsh {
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
	 * Initializes an SFTP connection for a device. Called when a new
	 * PHPSftp object is constructed for a backup attempt.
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
		parent::__construct('SFTP', $devicetype, $device, $user, $pass, $enablepw, $buffer_debug, $elevated);
	}

	/**
	 * Opens and authenticates an SSH connection for SFTP use, verifying the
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
	 * Downloads the device's configured configuration file over SFTP by
	 * opening the ssh2.sftp:// stream wrapper and reading/writing its
	 * contents locally. Called from the backup flow after a successful
	 * Connect().
	 *
	 * @param string $filename   The local filename to save the downloaded
	 *                           config as.
	 * @param string $backuppath The local directory to save the downloaded
	 *                           config into.
	 *
	 * @return bool True on success, false if the SFTP subsystem, stream,
	 *              read, or local write failed.
	 */
	function Download($filename, $backuppath) {
		$sftp_source = $this->deviceType['configfile'];
		$sftp_dest   = "$backuppath$filename";

		$this->Log("DEBUG: Attempting to download '$sftp_source' to '$sftp_dest'");

		$contents = $this->sftpRead($sftp_source);

		if ($contents === false || $contents === '') {
			$this->Log("DEBUG: Failed to download file '$sftp_source'");

			return false;
		}
		// Write in a private staging directory and rename the file into place,
		// so no other user can swap the file or a link at the destination
		// while it is written.
		$staging = plugin_routerconfigs_staging_dir(dirname($sftp_dest));
		$temp    = $staging === false ? false : $staging . DIRECTORY_SEPARATOR . 'incoming';
		$ok      = $temp !== false && file_put_contents($temp, $contents) === strlen($contents) && plugin_routerconfigs_staging_publish($temp, $sftp_dest);

		plugin_routerconfigs_staging_remove($staging);

		if (!$ok) {
			$this->Log("DEBUG: Failed to write to file '$sftp_dest'");

			return false;
		}

		return true;
	}

	/**
	 * Reads a remote file through the ssh2.sftp:// stream wrapper on the
	 * current SSH connection. Kept apart from Download() so the local write
	 * can be exercised without the ssh2 extension.
	 *
	 * @param string $source The remote file path.
	 *
	 * @return string|false The file contents, or false on failure.
	 */
	protected function sftpRead($source) {
		$sftp = @ssh2_sftp($this->connection);

		if (!$sftp) {
			$this->Log('DEBUG: Failed to initialise SFTP subsystem');

			return false;
		}

		$sftpfile = 'ssh2.sftp://' . intval($sftp) . $source;
		$stream   = @fopen($sftpfile, 'r');

		if (!is_resource($stream)) {
			$this->Log("DEBUG: Failed to open stream to file '$sftpfile'");

			return false;
		}

		$contents = stream_get_contents($stream);

		fclose($stream);

		return $contents;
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

PHPConnection::AddType('PHPSftp','sftp');
