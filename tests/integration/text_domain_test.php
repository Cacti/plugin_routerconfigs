<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Cacti's __() and friends use their last argument as the text domain only
 * when it names a loaded domain; otherwise they look the string up in
 * Cacti's own catalog. A plugin string translated without the
 * 'routerconfigs' domain, or with a misspelt one, never reaches the
 * plugin's translations.
 */

/**
 * The i18n calls in a source file whose last argument is not the literal
 * 'routerconfigs', as "file:line function" strings.
 *
 * @param string $path     Absolute path of the PHP file.
 * @param string $relative Path to report.
 *
 * @return array<int, string>
 */
function rc_text_domain_misses(string $path, string $relative): array {
	$functions = ['__', '__esc', '__n', '__x', '__xn', '__esc_n', '__esc_x', '__esc_xn'];
	$tokens    = token_get_all((string) file_get_contents($path));
	$count     = count($tokens);
	$misses    = [];
	$skip      = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || !in_array($tokens[$i][1], $functions, true)) {
			continue;
		}

		// Skip declarations and method calls of the same name.
		for ($p = $i - 1; $p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], $skip, true); $p--);

		if ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
			continue;
		}

		for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true); $j++);

		if ($tokens[$j] !== '(') {
			continue;
		}

		// Collect the tokens of the last top-level argument.
		$depth = 0;
		$last  = [];

		for ($k = $j; $k < $count; $k++) {
			$token = $tokens[$k];
			$text  = is_array($token) ? $token[1] : $token;

			if (in_array($text, ['(', '[', '{', '${'], true) || (is_array($token) && $token[0] === T_CURLY_OPEN)) {
				if ($depth++ === 0) {
					continue;
				}
			} elseif (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
				break;
			} elseif ($text === ',' && $depth === 1) {
				$last = [];

				continue;
			}

			if (!is_array($token) || !in_array($token[0], $skip, true)) {
				$last[] = $token;
			}
		}

		// The last argument must be the 'routerconfigs' literal on its own.
		$source    = implode('', array_map(fn ($token) => is_array($token) ? $token[1] : $token, $last));
		$is_domain = in_array($source, ["'routerconfigs'", '"routerconfigs"'], true);

		if (!$is_domain) {
			$misses[] = $relative . ':' . $tokens[$i][2] . ' ' . $tokens[$i][1] . '()';
		}
	}

	return $misses;
}

describe('routerconfigs text domain', function () {
	it('translates every string in the routerconfigs domain', function () {
		$root   = realpath(__DIR__ . '/../..');
		$misses = [];

		// The files locales/build_gettext.sh extracts strings from.
		foreach (array_merge(glob($root . '/*.php'), glob($root . '/*/*.php')) as $path) {
			$misses = array_merge($misses, rc_text_domain_misses($path, substr($path, strlen($root) + 1)));
		}

		expect($misses)->toBe([]);
	});
});
