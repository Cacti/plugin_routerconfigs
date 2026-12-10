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

abstract class PHPShellConnection extends PHPConnection {
	/** @var bool Whether the Post-Login Prompts were already answered. */
	protected $loginPromptsDone = false;

	/*
	0 = success
	1 = couldn't open network connection
	2 = unknown host
	3 = login failed
	4 = No ssh2 extension
	5 = Error enabling device
	*/
	/**
	 * Initializes a shell-based (Telnet/SSH interactive shell) connection
	 * for a device. Called by concrete subclasses (PHPSsh/PHPTelnet) when
	 * constructed for a backup attempt.
	 *
	 * @param string $classtype    The concrete connection class name (for
	 *                             logging).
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
	function __construct($classtype, $devicetype, $device, $user, $pass, $enablepw, $buffer_debug = false, $elevated = false) {
		parent::__construct($classtype, $devicetype, $device, $user, $pass, $enablepw, $buffer_debug, $elevated);
	}

	/**
	 * Runs the device type's configured 'copy to TFTP' command (with
	 * %SERVER%/%FILE% placeholders substituted) over the interactive shell,
	 * then walks the resulting prompt sequence to confirm the transfer
	 * (answering source/destination address questions and confirmation
	 * prompts as needed) until the device reports success, an error, or the
	 * shell returns to a normal/enabled prompt. Called from the backup flow
	 * after a successful Connect(), for SSH/Telnet interactive-shell-based
	 * device types.
	 *
	 * @param string $filename   The remote filename the device should
	 *                           write to the TFTP server (substituted for
	 *                           %FILE%).
	 * @param string $backuppath Unused directly here (the transfer target
	 *                           is the configured TFTP server, not a local
	 *                           path); kept for interface parity with
	 *                           PHPScp/PHPSftp's Download().
	 *
	 * @return bool True if the transfer was confirmed successful, false on
	 *              error or if elevation could not be ensured.
	 */
	function Download($filename, $backuppath) {
		// Answer any device-specific prompts that appear right after login
		// (e.g. "Press any key to continue", stacked-switch selection) before
		// issuing the copy-to-TFTP command (issue #130).
		$this->ProcessLoginPrompts();

		// Per-device TFTP server overrides the global default when set (issue #133).
		$tftpserver = plugin_routerconfigs_device_tftpserver($this->device);
		$command    = (string) ($this->deviceType['copytftp'] ?? '');

		// The server is typed into the device CLI, so a stored value holding a
		// newline or other non-address characters could run extra commands.
		if ($tftpserver !== '' && !plugin_routerconfigs_valid_address($tftpserver)) {
			$this->Log('ERROR: The TFTP Server is not a valid host name or IP address');
			$this->error(5);

			return false;
		}

		if (stristr($command, '%SERVER%')) {
			$command = str_ireplace('%SERVER%', $tftpserver, $command);
		}

		if (stristr($command, '%FILE%')) {
			$command = str_ireplace('%FILE%', $filename, $command);
		}

		if (!$this->EnsureEnabled()) {
			$this->error(9);

			return false;
		}

		$response = '';
		$result   = $this->DoCommand($command, $response);

		$lines = explode("\n", preg_replace('/[\r\n]+/', "\n", $response) ?? $response);

		foreach ($lines as $line) {
			$this->Log("DEBUG: Line: $line");
		}

		$this->Log("DEBUG: Result: ($result)");

		// check if there is questions to confirm
		// i.e: in ASA it ask for confirmation of the source file
		// but this also confirm in case that all command is executed
		// in one line
		$x   = 0;
		$ret = 0;

		$confirmed  = false;
		$sent_srv   = false;
		$sent_dst   = false;

		$tftpserver = plugin_routerconfigs_device_tftpserver($this->device);

		while (($ret == 0 || $ret == 8) && $x < 30 &&
			$this->prompt() != LinePrompt::Enabled &&
			$this->prompt() != LinePrompt::Normal) {
			$x++;

			$try_level   = 'DEBUG:';
			$try_command = '';
			$try_prompt  = '';

			if (stristr($response, 'bytes copied') ||
				stristr($response,'successful')) {
				$this->Log('DEBUG: TFTP Transfer successful');

				break;
			}

			if (stristr($response, 'error')) {
				$this->Log('DEBUG: TFTP Transfer ERRORED');
				$this->error(5);

				return false;
			}

			if ($this->prompt() == LinePrompt::Confirm) {
				$this->Log('DEBUG: Confirmation prompt found');

				if ($try_prompt == '' && !$confirmed) {
					$try_command = (string) ($this->deviceType['confirm'] ?? '');
					$try_prompt  = 'confirmation:';
					$confirmed   = true;
				}
			} elseif ($this->prompt() == LinePrompt::Question) {
				$this->Log('DEBUG: Question found');

				if (stristr($response, 'address') && !stristr($response, '[' . $this->ip . ']')) {
					if (!$sent_srv) {
						// send tftpserver if necessary
						$try_level   = 'NOTICE:';
						$try_command = $tftpserver;
						$try_prompt  = 'Server:';
						$sent_srv    = true;
					}
				} elseif (stristr($response, 'filename')) {
					if (!stristr($response, 'source') && !stristr($response, "[$filename]")) {
						if (!$sent_dst) {
							$try_level   = 'NOTICE:';
							$try_prompt  = 'Filename (Destination):';
							$try_command = $filename;
							$sent_dst    = true;
						}
					} else {
						$try_level  = 'NOTICE:';
						$try_prompt = 'Filename (Source):';
					}
				}

				// An empty Confirm Prompt has always matched any question here.
				if ($try_prompt == '' && !$confirmed &&
					((string) ($this->deviceType['promptconfirm'] ?? '') === '' || $this->promptMatches('promptconfirm', $response) || !empty($this->deviceType['forceconfirm']))) {
					$try_command = (string) ($this->deviceType['confirm'] ?? '');
					$try_prompt  = 'confirmation:';
					$confirmed   = true;
				}
			}

			if ($try_prompt == '') {
				$try_prompt = 'a return';
			}

			$this->Log("$try_level Sending $try_prompt $try_command");

			$response = '';
			$result   = $this->DoCommand($try_command, $response);
			$ret      = $result;
			$lines    = explode("\n", preg_replace('/[\r\n]+/', "\n", $response) ?? $response);

			foreach ($lines as $line) {
				$this->Log("DEBUG: Line: $line");
			}

			$this->Log("DEBUG: Result: ($result)");
		}

		$this->lastuser   = '';
		$this->lastchange = '';

		if ($this->deviceType['version'] != '') {
			$length = '';

			$this->DoCommand('terminal length 0', $length);
			$this->DoCommand('terminal pager 0', $length);

			$version = '';
			$this->DoCommand($this->deviceType['version'], $version);

			$t       = time();
			$version = explode("\n", $version);

			if (cacti_sizeof($version)) {
				foreach ($version as $v) {
					if (str_contains($v, ' uptime is ')) {
						$uptime = $this->uptimeSeconds(substr($v, strpos($v, ' uptime is ') + 11));

						$this->lastuser   = '-- Reboot --';
						$this->lastchange = $t - $uptime;

						$ver_diff = $this->lastchange - (int) ($this->device['lastchange'] ?? 0);

						if ($ver_diff < 0) {
							$ver_diff = $ver_diff * -1;
						}

						if ($ver_diff > 60) {
							$this->lastchange = $this->device['lastchange'];
						}
					}
				}
			}
		}

		return true;
	}

	/**
	 * Converts the text after 'uptime is' in a 'show version' reply, such
	 * as '2 years, 3 weeks, 1 day, 4 hours, 5 minutes', into seconds. A
	 * part without a unit, or whose count is not a whole number, is
	 * skipped. Called from Download().
	 *
	 * @param string $text The uptime text.
	 *
	 * @return int The uptime in seconds.
	 */
	protected function uptimeSeconds($text) {
		$units = [
			'year'   => 31449600,
			'month'  => 2419200,
			'week'   => 604800,
			'day'    => 86400,
			'hour'   => 3600,
			'minute' => 60,
			'second' => 1,
		];

		$uptime = 0;

		foreach (explode(',', trim((string) $text)) as $part) {
			$s = preg_split('/\s+/', trim($part)) ?: [];

			if (!isset($s[1]) || !ctype_digit($s[0])) {
				continue;
			}

			$unit = rtrim(strtolower($s[1]), 's');

			if (isset($units[$unit])) {
				$uptime += (int) $s[0] * $units[$unit];
			}
		}

		return $uptime;
	}

	/**
	 * Sends the device type's configured Post-Login Prompt responses
	 * (issue #130). For each parsed prompt/response pair it waits briefly
	 * for the prompt to appear in the device output (matched as a
	 * case-insensitive regular expression), then sends the response, with
	 * an empty response meaning just a carriage return. A response is only
	 * ever sent after its prompt was seen: when the prompt does not appear
	 * within 5 reads, or is not a valid regular expression, a WARNING is
	 * logged and the response is not sent, so a reply such as 'y' or '2'
	 * cannot land on the CLI prompt and run as a command. Download() then
	 * carries on, and EnsureEnabled() fails the backup if the device is
	 * still waiting at an unanswered prompt. Devices without any configured
	 * prompts are unaffected. Called from PHPTelnet::Connect() when the
	 * password reply is not a CLI prompt, and otherwise at the start of
	 * Download(), before the copy-to-TFTP command. The prompts are answered
	 * at most once per connection.
	 *
	 * @param string $pending Output already read but not yet matched, such
	 *                        as the reply to the password; defaults to ''.
	 *
	 * @return void
	 */
	function ProcessLoginPrompts($pending = '') {
		if ($this->loginPromptsDone) {
			return;
		}

		$text    = $this->deviceType['loginprompts'] ?? '';
		$prompts = plugin_routerconfigs_parse_login_prompts($text);

		if (!cacti_sizeof($prompts)) {
			return;
		}

		$this->loginPromptsDone = true;

		// $pending holds output already read but not yet matched, such as the
		// reply to the previous response, which may hold the next prompt in a
		// chain.

		foreach ($prompts as $entry) {
			$regex = plugin_routerconfigs_regex($entry['prompt']);

			if ($regex === null) {
				$this->Log("WARNING: Post-login prompt '" . $entry['prompt'] . "' is not a valid regular expression, not sending its response");

				continue;
			}

			$response = $pending;
			$pending  = '';
			$seen     = preg_match($regex, $response) === 1;
			$x        = 0;

			while (!$seen && $x < 5) {
				$this->GetResponse($response);

				if (preg_match($regex, $response) === 1) {
					$seen = true;

					break;
				}

				$this->Sleep();
				$x++;
			}

			if (!$seen) {
				$this->Log("WARNING: Post-login prompt '" . $entry['prompt'] . "' was not seen after $x attempts, not sending its response");

				$pending = $response;

				continue;
			}

			$this->Log("DEBUG: Sending post-login response for prompt '" . $entry['prompt'] . "'");

			$this->SendResponse($entry['response'], $pending);
		}
	}
}
