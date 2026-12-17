<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A function on the plugin's pages imports a global only to use it. None
 * of them include files or use variable variables, so a global that is
 * never referenced again in the function body is dead.
 */

/**
 * The globals each function in a source file declares but never uses, as
 * "file:line function() $name" strings.
 *
 * @param string $path Absolute path of the PHP file.
 *
 * @return array<int, string>
 */
function rc_unused_globals(string $path): array {
	$tokens = token_get_all((string) file_get_contents($path));
	$count  = count($tokens);
	$unused = [];

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
			continue;
		}

		$name = '';

		for ($j = $i + 1; $j < $count && $tokens[$j] !== '('; $j++) {
			if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
				$name = $tokens[$j][1];
			}
		}

		for (; $j < $count && $tokens[$j] !== '{' && $tokens[$j] !== ';'; $j++);

		if ($j >= $count || $tokens[$j] === ';') {
			continue;
		}

		$depth   = 0;
		$globals = [];
		$used    = [];

		for ($k = $j; $k < $count; $k++) {
			$token = $tokens[$k];
			$text  = is_array($token) ? $token[1] : $token;

			if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
				$depth++;
			} elseif ($text === '}' && --$depth === 0) {
				break;
			}

			if (is_array($token) && $token[0] === T_GLOBAL) {
				for ($k++; $tokens[$k] !== ';'; $k++) {
					if (is_array($tokens[$k]) && $tokens[$k][0] === T_VARIABLE) {
						$globals[$tokens[$k][1]] = $tokens[$k][2];
					}
				}

				continue;
			}

			if (is_array($token) && $token[0] === T_VARIABLE) {
				$used[$token[1]] = true;
			}
		}

		foreach ($globals as $global => $line) {
			if (!isset($used[$global])) {
				$unused[] = basename($path) . ':' . $line . ' ' . $name . '() ' . $global;
			}
		}
	}

	return $unused;
}

/**
 * The @global tags in each function's docblock that name a global the
 * function does not declare, as "file:line function() $name" strings.
 *
 * @param string $path Absolute path of the PHP file.
 *
 * @return array<int, string>
 */
function rc_undeclared_global_docs(string $path): array {
	$tokens = token_get_all((string) file_get_contents($path));
	$count  = count($tokens);
	$stale  = [];
	$doc    = null;

	for ($i = 0; $i < $count; $i++) {
		$token = $tokens[$i];

		if (is_array($token) && $token[0] === T_DOC_COMMENT) {
			$doc = $token;

			continue;
		}

		if (!is_array($token) || $token[0] !== T_FUNCTION) {
			if (!is_array($token) || $token[0] !== T_WHITESPACE) {
				$doc = null;
			}

			continue;
		}

		$name     = '';
		$declared = [];
		$depth    = 0;

		for ($j = $i + 1; $j < $count && $tokens[$j] !== '('; $j++) {
			if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
				$name = $tokens[$j][1];
			}
		}

		for (; $j < $count; $j++) {
			$text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];

			if ($text === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
				$depth++;
			} elseif ($text === '}' && --$depth === 0) {
				break;
			} elseif (is_array($tokens[$j]) && $tokens[$j][0] === T_GLOBAL) {
				for ($j++; $tokens[$j] !== ';'; $j++) {
					if (is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE) {
						$declared[] = $tokens[$j][1];
					}
				}
			}
		}

		if ($doc !== null && preg_match_all('/@global\s+\S+\s+(\$\w+)/', $doc[1], $matches)) {
			foreach (array_diff($matches[1], $declared) as $global) {
				$stale[] = basename($path) . ':' . $doc[2] . ' ' . $name . '() ' . $global;
			}
		}

		$doc = null;
		$i   = $j;
	}

	return $stale;
}

describe('routerconfigs page globals', function () {
	it('uses every global a page function imports', function () {
		$unused = [];

		foreach (glob(realpath(__DIR__ . '/../..') . '/router-*.php') as $path) {
			$unused = array_merge($unused, rc_unused_globals($path));
		}

		expect($unused)->toBe([]);
	});

	it('documents only the globals a page function imports', function () {
		$stale = [];

		foreach (glob(realpath(__DIR__ . '/../..') . '/router-*.php') as $path) {
			$stale = array_merge($stale, rc_undeclared_global_docs($path));
		}

		expect($stale)->toBe([]);
	});
});
