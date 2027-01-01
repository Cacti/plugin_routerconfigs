# ChangeLog

--- 3.0 ---

* security: Escape the side-by-side diff (changed and unchanged lines), the Compare page file labels and unified diff, the Devices bulk action value, the SSH, Telnet and Trace Route links, and the Account and Device Type edit headers
* security: Accept saving and bulk actions on the Authentication, Devices and Device Types pages only as POST requests, so Cacti's CSRF protection always applies
* security: Read, show, compare, email and remove stored backups only when they are inside the configured Archive Path, which must now be an absolute, existing directory; a backup run stops with an error instead of writing relative to Cacti's working directory when it is not
* security: Refuse TFTP Backup and Archive directories inside the Cacti directory, where the web server could serve configurations or a script uploaded over TFTP, and default both to /var/lib/cacti/routerconfigs outside the web root
* security: Reject backup file names that start with a dot or contain '..', and accept a host name read from a device's configuration only when it passes the same check as a typed host name; the configured address is no longer replaced by the resolved IP
* security: Validate the device Hostname on save (hostname/IP characters only) and refuse to use a stored hostname that is not a single plain file name when building backup file paths; escape the hostname in the device edit header, delete confirmation list and backup report email
* security: Mask the Telnet login password in the saved debug transcript, and no longer send the stored Enable Password back to the Authentication edit form; a blank field keeps it and a new 'Clear Enable Password' checkbox removes it
* security: Fail a connection whose address is blank or does not resolve, and an SSH connection whose interactive shell cannot be opened, instead of reporting success or connecting to this host; IPv4 and IPv6 address literals are used without a DNS lookup
* security: Validate a device's IP Address and TFTP Server as host names or IP addresses, and refuse a stored TFTP Server holding control characters before it is typed into the device
* security: Default new installs to SSH with SSH host key verification, and make falling back from SSH to Telnet a separate 'Allow Telnet Fallback' setting; an upgrade keeps the earlier behavior for these settings when they were never saved, and a login sent over Telnet is logged
* security: Encrypt stored account passwords and enable passwords with sodium when $routerconfigs_secret_key is set in Cacti's include/config.php; earlier values are re-stored encrypted when next used, without overwriting a concurrent edit, and credentials are not saved when a configured key cannot be used
* security: Hide mgmt-user, encrypted, hash, cipher and ENC lines in emailed configuration diffs
* security: Move the incoming backup into a private staging directory before checking and reading it, and write SCP, SFTP and SSH capture downloads (mode 0600) and archived configurations through a private staging directory before renaming them into place, so another user of a shared directory cannot swap a file or plant a link; check the dated and per-device archive folders against the Archive Path and the Cacti directory
* issue#219: Fix misspelled `'routerconfig'` gettext text domain to `'routerconfigs'` in `router-devices.php` and `setup.php`, pass it to the `'Default'` label in `router-devices.php` that had no domain, and add a test that every translation helper call passes the plugin text domain, and remove orphan `locales/LC_MESSAGES/ka.mo`
* issue#232: Replace the PHP 8.2-deprecated `utf8_encode()`/`utf8_decode()` in the bundled Horde text library with `mb_convert_encoding()`, and count UTF-8 characters with `mb_strlen()`, or `iconv_strlen()` when mbstring is missing
* issue#234: Fix uptime parsing of a 'show version' part without a unit or with a non-numeric count, the Devices list reading the Timeout default from the connection type setting, the Device Types page count query failing with an account selected, and an account being saved after a password mismatch
* issue#249: Accept the listed `router-download.php` options, check the address of a device added from the Cacti Devices page, URL-encode the address in the SSH and Telnet links, fix the backup age label markup and two Backups page labels without the text domain, show the debug log of a device that never connected, and ignore change-time text that does not parse
* issue#235: Handle empty device type columns under strict types, escape '/' in prompt patterns, close the SFTP stream and check its write, default an unset poller interval to 300 seconds, guard a missing INFO version, accept -q/--quiet in router-download.php, fall back to the Devices tab for an unknown tab, take the backup run lock atomically, release it when retention stops early, and show the requested backup from the Backups page
* issue#236: Keep list page sizes and page numbers positive, stop offering sorts on columns that are not in the database, fix PHP 8 errors in the Horde marker renderer, and fix the Compare page form target, its Diff Mode and Context Lines filters losing the selected devices, its side-by-side context lines, its nested tables, and the missing form end on Device Types
* issue#237: Run the SSH standard error test with the ssh2 extension loaded, add the Backups page and Devices import hooks to the security tests, check multi-line prepared SQL, and test POST-only actions and external SCP argument quoting
* issue: Contain device backup file paths within the configured backup and archive directories, so the per-device directory field, the device hostname, and a name parsed from the returned configuration cannot cause a backup to be written, read, or removed outside those directories
* issue: Reject failed SSH capture commands before writing an incoming backup, and drain standard error alongside configuration output
* issue: Remove the duplicate page footer from the Backups page
* issue: Refresh the README release and compatibility notes, installation guidance and settings
* issue#255: Archive a configuration exactly as the device sent it: line endings are no longer changed, so a binary backup file can be restored and a CRLF configuration keeps its line endings; comparisons ignore the carriage returns that earlier releases added, so existing backups do not show as changed
* issue#255: Give every backup its own file: when two devices report the same host name in the same minute, or a device is backed up twice in one minute, the later file gets the device id added to its name instead of replacing the first one; a file that earlier releases stored for several backups is only removed with the last of them
* issue#255: Report a device whose reply is too short to be a configuration as failed, with an error on the device, instead of counting it as backed up although nothing was saved
* issue#257: Keep the newest usable backup of every device in the device list, also of a disabled one, whatever its age. A device that could not be backed up for longer than the Retention Period lost its last configuration
* issue#257: Retry a device that was never backed up, as other failed devices are, and do not let a second backup run start while one takes longer than two hours
* feature#206: Back up MikroTik RouterOS devices over SSH. A new per-Device-Type 'Capture Command' field runs a command on an SSH exec channel and saves its output as the configuration, instead of asking the device to copy it to a TFTP server, which RouterOS cannot do; no TFTP server is needed for these devices, so one no longer has to be set for them to run; the backup run no longer stops when the global TFTP Server is empty, and instead each device that does need a TFTP server and has none fails on its own with an error. A capture command always runs over SSH, never Telnet. A built-in 'MikroTik RouterOS' device type (SSH, '/export') is added on install and upgrade, and existing installs gain the new capturecmd column automatically. Restoring a configuration to a device is not part of this change
* feature: Add built-in device types for ten more switch vendors, seeded on install and upgrade without touching existing or customized device types. Juniper Junos, Arista EOS, HPE Aruba CX, Extreme EXOS, Huawei VRP and Fortinet FortiOS use an SSH Capture Command (no TFTP server needed); Ruckus ICX, Ubiquiti EdgeSwitch, Netgear Managed and TP-Link JetStream copy their configuration to the TFTP server. These definitions are starting points and should be checked against your own firmware, as prompts and commands vary between models and releases

--- 2.0 ---

* issue#203: Fix the built-in HP Comware device type seeding its Telnet username prompt as the misspelled 'usernmae:', which never matched a device printing 'Username:' so Telnet logins failed after their retries; the seed now uses 'username:' and an upgrade corrects existing installs whose HP Comware prompt is still exactly the misspelling, leaving any admin-customized value alone
* issue#109: Optionally append a per-device unified configuration diff to the backup Email, so a reviewer can see exactly what changed on each device after a run. A new 'Include Config Diffs' setting enables it, a 'Diff Exclude Patterns' setting lists regular expressions for volatile lines to ignore (e.g. timestamps or serial numbers), binary (non-text) configurations are skipped, and the existing Config Diff Context Lines setting controls the surrounding context. When the Thold plugin is installed, a 'Thold Notification List' option can also send the Email to that list's recipients
* issue#116: Add a 'Keep Inactive Device Backups' setting so the retention cleanup no longer deletes aged-out backups belonging to disabled or removed devices, keeping configurations for decommissioned/unreachable equipment
* issue#117: Let Weekly schedules pick specific day(s) of the week and Monthly schedules pick specific day(s) of the month (plus a Monthly on Day type: e.g. the first Monday of selected months), using Automation Networks style multi-selects on the device form that appear only for the relevant Schedule Type
* issue#117: Add a 'Dated Subdirectory' archive option (Off / YYYY-MM-DD / YYYY/MM/DD / DD-MM-YYYY) that inserts a date-based folder into the archive path before the per-device folder, so each run is grouped under its backup date (e.g. .../2020-11-04/hostname/...); Off preserves the existing layout
* issue#130: Add a per-Device-Type 'Post-Login Prompts' field (one prompt|response pair per line) that is answered right after login, before the copy-to-TFTP command. Each prompt is matched as a case-insensitive regular expression against the device output and the response is sent as typed, or use <CR> to send just a carriage return. This lets devices that interpose extra prompts after login (e.g. HPE Aruba stacks: 'Press any key to continue' and 'Enter switch number to connect to or <CR>:') be backed up
* issue#132: Add a configurable 'Connection timeout' (default 10s) so a hung or unreachable device no longer stalls a scheduled backup run; Telnet opens its socket with the timeout and SSH performs a bounded TCP reachability probe before connecting, skipping the device and continuing the run when it cannot be reached in time
* issue#133: Preserve the configured local backup hour across daylight-saving transitions for daily and weekly schedules
* issue#133: Replace the fixed Daily/Weekly/Monthly (=every 10 days) device schedule with an Automation Networks style scheduler (Schedule Type + Rerun Every), adding a true calendar Monthly backup and an explicit 10-day cadence (Daily, Rerun Every 10); the next-run calendar math is a plugin-local replica of Cacti core's api_scheduler (for Cacti 1.2.29+ where that library is unavailable), used on every Cacti version so 1.2 and 1.3 compute the same dates, and it skips dates a month does not have (e.g. February 30) instead of rolling them into the next month. A Monthly schedule saved without a day of month keeps the day it was saved on (Last after the 28th), and changing a schedule recomputes the next backup time. Existing devices are migrated automatically (legacy weekly becomes a true Weekly, every other interval becomes Daily/rerun-every-N, preserving the original cadence)
* issue#133: Add an 'Edit (bulk change settings)' Devices action so Enabled, Schedule Type, Rerun Every, Connection Type, Authentication Account, and Device Type can be changed on many devices at once; each field offers a 'No Change' option so untouched settings are left alone
* issue#133: Skip the Telnet username prompt when a device/account has no username configured, waiting directly for the password prompt so password-only Telnet devices can be backed up
* issue#133: Add an 'Add to RouterConfigs Backup' action to the Cacti Console Devices page (Management -> Devices) that imports the selected devices into RouterConfigs, seeding each new device's name from the Cacti device description and its address from the Cacti hostname, rejecting any device that is already present, and raising a per-device added/skipped message (closes #115)
* issue#133: Add an optional per-device 'TFTP Server' so a device can copy its configuration to a TFTP server other than the global default (blank falls back to the global 'TFTP Server' setting); the device edit form exposes the field, the Devices list shows a 'TFTP Server' column, and the backup poller uses the per-device value when set
* issue#151: Defense-in-depth hardening
* issue#160: Opt-in SSH host-key verification
* issue#195: Add a configurable 'Config Diff Context Lines' setting (and a matching per-comparison 'Context Lines' selector on the Compare page) so backup diffs can show more than the fixed 3 unchanged lines before and after each change, making it easier to see the surrounding configuration context. The per-comparison value is constrained to the offered choices, and the Horde Text_Diff fallback (Cacti 1.2.29-1.2.31) now clamps its leading-context slice so a short preceding block is no longer truncated when the context is increased; note the Horde Unified fallback's default context drops from its built-in 4 to the new configurable default of 3
* issue: Pass a boolean (not the integer `1`) to `api_plugin_register_hook()`'s `$enable` argument in `routerconfigs_check_upgrade()`; under this file's `declare(strict_types=1)` and Cacti 1.3's `bool $enable` type-hint the integer threw an uncaught `TypeError` that fatalled the plugin management page
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel/Return buttons with the CSP-safe `cactiReturnTo` class and move the compare page's device/file selects' inline `onChange` handlers into the ready block so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* issue: Declare plugin table primary keys as a scalar column name (the legacy string form) so a fresh install via api_plugin_db_table_create() creates the tables instead of emitting PRIMARY KEY (`Array`) and failing; index keys remain arrays and db_update_table() accepts either form
* security: Add a version-safe CSP nonce (`plugin_routerconfigs_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* issue: Fix the Device Types and Authentication pages failing to list any rows (SQL syntax error near ''0', '30'') because show_devicetypes() and show_accounts() passed the pagination offset/row count as prepared 'LIMIT ?, ?' placeholders, which MariaDB/MySQL reject when bound as quoted strings; interpolate the integer-cast offset and row count directly like the other list pages
* issue: Fix router-compare.php using '==' instead of '=' when defaulting an invalid $device1 selection, and assigning the default to $device1 instead of $device2 when $device2 was invalid
* issue: Fix router-devices.php's actions_devices() and router-devtypes.php's actions_devicetypes() indexing their action-label arrays with an unvalidated drp_action request value before checking it's a known action id
* issue: Fix router-download.php's option parser referencing the undefined EXIT_OPTERR constant (would fatal with 'Undefined constant' if a malformed option specification were ever encountered)
* issue: Fix PHPShellConnection's connection retry loop never updating $ret from DoCommand()'s return value, silently relying only on the iteration-count safety net to exit
* issue: Fix plugin_routerconfigs_download_config() proceeding to connect with an undefined username/password/enable password when the device's account lookup failed
* issue: Fix router-backups.php's html_header_sort() call passing an incorrect $last_item_colspan argument value

--- 1.7 ---

* issue#139: Routerconfigs deprecation warnings
* issue#141: Backups not showing by device
* issue#149: Safe PHP 7.4 modernization (short arrays, null coalescing, strict types in first-party code)
* feature: Convert images to Font Awesome icons

--- 1.6.1 ---

* issue#126: Sorting on backups page not working
* issue#137: Fix PHP8.2 warning messages, fix comware device type 

--- 1.6 ---

* issue#122: Backtrace and Deprecation with PHP 8.1
* issue#123: Search should be like Cacti devices search
* feature#124: Allow RouterConfigs to be both a Top tab and Console item
* feature#125: Allow both SideBySide and Inline File Diff
* feature: Leverage Cacti's internal Diff API vs. Horde
* feature: Raise message when performing backups from the user interface

--- 1.5.3 ---

* issue#113: Prompt confirmation db field wrong size
* issue#118: Prompt Confirmation column change during upgrade fails
* issue#119: Changed By column uses wrong backing field on Devices screen

--- 1.5.2 ---

* feature#110: Allow confirmation prompt to be dynamically defined

--- 1.5.1 ---

* issue#105: New backups created actually backup but do not show up in user interface
* issue#106: Devices with no devicetype set cause runtime errors
* feature#111: Enable backup to assume elevation for devices/types that do not offer elevation

--- 1.5.0 ---

* issue#95: Upgrade does not function as expected
* issue#96: i18n is not being properly utilised
* issue#101: Hours do not display properly for retry schedule
* issue#100: When attempting to compare device backups, warning is issued about unsaved changes
* issue#104: Device types do not populate when installing from scratch
* feature#74: Feature Request: Enable SCP/SFTP method of backup
* feature#97: Allow connection type to be inherited

--- 1.4.2 ---

* issue#90: Undefined column 'AnyKey'
* issue#91: Empty settings against device type can cause runtime errors

--- 1.4.1 ---

* issue#87: Login stalls due to "Press Any Key" styled prompt
* issue#88: Configuration files are not always completely downloaded
* feature#65: Make routerconfigs able to backup HP devices

--- 1.4.0 ---

* issue#57: Fixed issue with schedule time not being 100% right
* issue#60: PHP 5.4 generates runtime errors
* issue#61: Login Password being used when elevating via Enable
* issue#62: Undefined variable 'result' when attempting to elevate during backup
* issue#63: Ensure correct action icons are displayed
* issue#64: Comparison between devices is not working as expected
* issue#69: View Configuration is broken with recent file-based changes
* issue#70: Allow close without issuing an exit command
* issue#72: Backup time showing only latest backup time
* issue#82: Field definitions for Device Type are missing max_length
* issue#84: Manual backup was not working from web interface
* feature#27: Improve Backup Directory Structure

--- 1.3.4 ---

* feature: Added field to set timeout and sleep
* feature: Added suffix to allow filtering in email systems on failure
* feature: Added Scheduled, Manual, Reattempt, Forced tags to subject line when applicable
* feature: Apply some styling to the backup email
* feature: Backup file now displayed in email
* feature: Added number of disabled devices to email
* issue: Fixed issue where nextbackup being null cause device to be ignored
* issue: Fixed issue where subject was being hard coded
* issue: Fixed issue where confirmation command always sent as 'y'
* issue: Fixed issue where number of rows when listing devices was blank
* issue: Fixed issue where telnet username prompt was only looked for once
* issue: Fixed issue where subject always thought it was manual
* issue: Fixed issue where stats cache may believe a file existed when it did not
* issue: Fixed issue where connection errors may be returned as blank
* issue: Fixed issue where %file% and %server% where not always replaced properly

--- 1.3.3 ---

* feature: Added field to clearly identify next automated backup time
* feature: Added field to clearly identify next automated retry time
* feature: Added setting for retry schedule
* feature: Rejigged device selection queries to use new fields
* feature: Move failed backups to beginning of email as you are more worried about those!
* issue: Fixed issue where hostname was incorrectly picked up and prevents wipe of hostname
* issue: Fixed issue where number of rows for filter pages didn't match displayed rows
* issue: Fixed issue where --retry option would not actually activate
* issue: Fixed issue where device was not marked for retry until after a connection was made
* issue: Fixed issue where if date matched week, month or year, backup date would not show 'Today' even if it was today

--- 1.3.2 ---

* feature: Add two new options, email name and download hour
* feature: Expanded editing area of email to, so email addresses can be seen
* issue: Another attempt to correct automatic vs manual backups
* issue: Prevent 0/0 emails from being generated
* issue: Prevent endless loop when connecting via telnet and not enabled
* issue: Correct string requirement error for command line options

--- 1.3.1 ---

* feature: Parameters can now be specified with values separated by space ( ) or equals sign (=)
* feature: Debug Buffer can be turned on via command line
* issue: Number of devices display in manual mode was always 0
* issue: Echo'd tftp command would sometimes cause premature termination
* issue: Only send destination filename and server once
* issue: Device inclusion could be duplicated causing more than one download
* issue: Correct spelling of 'socked'
* issue: Include successful devices in email if using --force option.
* issue: Correct wording during object creation, it's not connecting and needs classType
* issue: Suppress PHP warning when SSH connection fails

--- 1.3 ---

* feature: Completely rejigged PHPSsh/PHPTelnet to use base PHPConnection class
* feature: Moved RouterConfig settings to their own tab as more have been added
* feature: Added debug flag to suppress log output of debug buffer (does not affect adding to debug buffer to db)
* issue: A return was being sent to early in Telnet mode
* issue: SSH and Telnet would not operate the same after initial connection
* issue: TFTP bytes copied would not be picked up as a transfer completion
* issue: Midnight full download would not trigger without --retry cause no full downloads
* issue: Default sort column was not a valid field

--- 1.2 ---

* issue: Correct most config comparison code
* issue: Added in missing Horde library functions and created common include file
* issue: Fixed the poller spawn issue that was preventing automatic backups
* issue: Fixed comparison device/file selection code
* issue: Don't send email if nothing changed and checking for failures
* feature: Filtering - Added to both Devices and Backups tab
* feature: Backups - Now all use same code
* feature: Backups - Manual now work the same way as automatic ones
* feature: Backups - Manual can be done regardless of last attempt state
* feature: Backups - Success state should work with more devices
* feature: Backups - Devices can be specified on command line to run individual backups
* feature: Debug - Notifications are better formatted and consistent
* feature: Debug - Passwords are now hidden from debug for the most part.
* note: router-redownload.php no longer exists, any code relying on this should use router-download.php

--- 1.1 ---

* issue#9: Constructors missing on the Horde class library
* issue#16: HTML style issues during enable/disable operations
* issue: Updating text domain for i18n

--- 0.3 ---

* compat: Remove PIA 1.x support
* compat: Register Realms
* compat: 0.8.7g

--- 0.2 ---

* feature: Allow the use of enable passwords
* feature: Add support for SSH Connections (thanks to Abdul Pallarés)

--- 0.1 ---

* Initial Release
* Nightly Backups
* View Config of any backup
* Compare Configs
* Automatically update Hostname from config file
