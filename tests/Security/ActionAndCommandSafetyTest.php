<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Cacti's CSRF check only covers POST requests, so every page that saves,
 * deletes or runs a bulk action must refuse the same action over GET. Each
 * page routes 'save' and 'actions' through plugin_routerconfigs_is_post()
 * before calling the handler.
 */

it('requires POST before dispatching a state-changing action', function (string $file, array $handlers) {
	$contents = (string) file_get_contents(__DIR__ . '/../../' . $file);

	$guard = strpos($contents, 'if (!plugin_routerconfigs_is_post()) {');

	expect($guard)->not->toBeFalse("$file does not check the request method");

	foreach ($handlers as $handler) {
		$call = strpos($contents, $handler . '();');

		expect($call)->not->toBeFalse("$file does not call $handler()");
		expect($call)->toBeGreaterThan($guard, "$file calls $handler() before the POST check");
	}

	// The guard must sit on the shared 'actions'/'save' branch.
	expect($contents)->toMatch("~case 'actions':\s*case 'save':\s*//[^\n]*\n\s*//[^\n]*\n\s*if \(!plugin_routerconfigs_is_post\(\)\)~");
})->with([
	'accounts'     => ['router-accounts.php', ['actions_accounts', 'save_accounts']],
	'devices'      => ['router-devices.php', ['actions_devices', 'save_devices']],
	'device types' => ['router-devtypes.php', ['actions_devicetypes', 'save_devicetypes']],
]);

it('passes the external scp source and destination as single quoted arguments', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$calls = [];

	$GLOBALS['__stub_overrides']['read_config_option'] = fn ($name, $force = false) => $name === 'routerconfigs_scp_path' ? '/usr/bin/scp' : '';
	$GLOBALS['__stub_overrides']['exec_background']    = function ($command, $args = '') use (&$calls) {
		$calls[] = [$command, $args];

		return true;
	};

	$scp = new PHPScp(['configfile' => '/cfg;touch /tmp/pwned'], ['id' => 1, 'ipaddress' => '192.0.2.1'], 'admin $(id)', 'pw', '');

	$scp->Download("router.cfg'x", '/var/backups/');

	expect($calls)->toBe([[
		'/usr/bin/scp',
		cacti_escapeshellarg('admin $(id)@192.0.2.1:/cfg;touch /tmp/pwned') . ' ' . cacti_escapeshellarg("/var/backups/router.cfg'x"),
	]]);

	// scp needs an IPv6 host in brackets to find the path after it.
	$calls = [];
	$scp6  = new PHPScp(['configfile' => '/cfg'], ['id' => 1, 'ipaddress' => '2001:db8::1'], 'admin', 'pw', '');

	$scp6->Download('router.cfg', '/var/backups/');

	expect($calls[0][1])->toBe(cacti_escapeshellarg('admin@[2001:db8::1]:/cfg') . ' ' . cacti_escapeshellarg('/var/backups/router.cfg'));
});
