<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Php\CollisionRenamer;

/**
 * Renames the functions of an aliased Drupal 7 module that collide with Drupal 11 core.
 *
 * The ingest script calls this once per aliased module, after the module is copied to its alias
 * directory. The caller decides whether the rename is on and which module is aliased. The files
 * are rewritten in place, so the directory must be the copy the site will serve.
 */
final class CollisionIngest
{
	private const FILES = '#\.(php|inc|module|install|theme|engine|profile)$#';

	private const SKIPPED = '#(^|/)(tests?|fixtures?)(/|$)#';

	/**
	 * Core functions that Drupal 7 views and media also declare, reached through forwarders.
	 *
	 * A Drupal 7 caller outside the alias directory of those modules calls `anachron_via_NAME`.
	 * The list is `coreCollisions()` over Drupal 7 views and media. `functions/core-forwarders.php`
	 * declares one forwarder per name, and `ts/collision-ingest.ts` holds the same list.
	 */
	public const FORWARDED = [
		'_views_query_tag_alter_condition',
		'media_install',
		'template_preprocess_views_exposed_form',
		'template_preprocess_views_ui_display_tab_bucket',
		'template_preprocess_views_ui_display_tab_setting',
		'template_preprocess_views_ui_view_preview_section',
		'template_preprocess_views_view',
		'template_preprocess_views_view_field',
		'template_preprocess_views_view_fields',
		'template_preprocess_views_view_grid',
		'template_preprocess_views_view_grouping',
		'template_preprocess_views_view_list',
		'template_preprocess_views_view_row_rss',
		'template_preprocess_views_view_rss',
		'template_preprocess_views_view_summary',
		'template_preprocess_views_view_summary_unformatted',
		'template_preprocess_views_view_table',
		'template_preprocess_views_view_unformatted',
		'views_add_contextual_links',
		'views_element_validate_tags',
		'views_embed_view',
		'views_get_current_view',
		'views_get_view_result',
		'views_install',
		'views_invalidate_cache',
		'views_set_current_view',
		'views_ui_add_ajax_trigger',
		'views_ui_add_ajax_wrapper',
		'views_ui_add_limited_validation',
		'views_ui_ajax_update_form',
		'views_ui_build_form_url',
		'views_ui_contextual_links_suppress',
		'views_ui_contextual_links_suppress_pop',
		'views_ui_contextual_links_suppress_push',
		'views_ui_form_button_was_clicked',
		'views_ui_nojs_submit',
		'views_ui_standard_display_dropdown',
		'views_ui_view_preview_section_display_category_links',
		'views_ui_view_preview_section_handler_links',
		'views_ui_view_preview_section_rows_links',
		'views_view_is_disabled',
		'views_view_is_enabled',
	];

	/**
	 * Renames the colliding functions in every runtime file of one module.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $names
	 *   Functions to rename: those that collide with Drupal 11 core, and those the module declares.
	 * @param array<int, string> $skip
	 *   Directories inside the directory to leave out, relative to it.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *   The `renamed` and `refused` rows: what was renamed and what stayed as written.
	 */
	public static function apply(string $directory, array $names, array $skip = []): array
	{
		return self::rename(
			new CollisionRenamer('anachron_', ModuleAliases::DISPATCHERS),
			$directory,
			$names,
			$skip,
		);
	}

	/**
	 * Points each Drupal 7 call of a forwarded core function at its `anachron_via_` forwarder.
	 *
	 * Runs on every runtime file that is not skipped, so the caller passes the alias directories
	 * and the files that are not Drupal 7. A forwarder finds the renamed function when a module
	 * provides it and core's function otherwise.
	 *
	 * @param string $directory
	 *   The tree to rewrite, absolute.
	 * @param array<int, string> $skip
	 *   Directories and files to leave out, relative to the tree.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *   The `renamed` and `refused` rows, as `apply()` reports them.
	 */
	public static function forward(string $directory, array $skip = []): array
	{
		return self::rename(
			new CollisionRenamer('anachron_via_', ModuleAliases::DISPATCHERS, true),
			$directory,
			self::FORWARDED,
			$skip,
		);
	}

	/**
	 * Renames the listed names with a renamer and writes back each file it changed.
	 *
	 * @param CollisionRenamer $renamer
	 *   The renamer that holds the prefix and the mode.
	 * @param string $directory
	 *   The tree to rewrite, absolute.
	 * @param array<int, string> $names
	 *   Function names to rename, in any case.
	 * @param array<int, string> $skip
	 *   Directories and files to leave out, relative to the directory.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *   The `renamed` and `refused` rows.
	 */
	private static function rename(
		CollisionRenamer $renamer,
		string $directory,
		array $names,
		array $skip,
	): array {
		$files = self::read($directory, $skip);
		$renamed = [];
		$refused = [];
		$out = $renamer->rename($files, $names, $renamed, $refused);
		foreach ($out as $path => $code) {
			if (
				$code !== $files[$path] &&
				file_put_contents($directory . '/' . $path, $code) === false
			) {
				throw new \RuntimeException("could not write renamed file $path");
			}
		}
		return ['renamed' => $renamed, 'refused' => $refused];
	}

	/**
	 * Renames a Drupal 7 module name that a renamed module compares with a module variable.
	 *
	 * Drupal 7 views checks `$module_dir == 'views'` to find its own theme directory. After the rename
	 * the module's machine name is the alias, so the literal has to follow it. Only a literal that is
	 * a ModuleAliases key, compared with a variable whose name contains "module", is changed.
	 *
	 * @param string $directory
	 *   The renamed module's directory, absolute. Call it for an aliased module only.
	 */
	public static function aliasModuleLiterals(string $directory): void
	{
		foreach (self::read($directory) as $path => $code) {
			$out = self::aliasLiterals($code);
			if ($out !== $code && file_put_contents($directory . '/' . $path, $out) === false) {
				throw new \RuntimeException("could not write aliased file $path");
			}
		}
	}

	/**
	 * Points the entity loads inside a get_result_entities() function at the row loader.
	 *
	 * Drupal 7 views loads a result's entities in get_result_entities() and reads scalar properties of
	 * them. Only the calls inside that function move; the other entity_load() calls keep plain entities.
	 *
	 * @param string $directory
	 *   The renamed module's directory, absolute. Call it for an aliased module only.
	 */
	public static function rowLoads(string $directory): void
	{
		foreach (self::read($directory) as $path => $code) {
			$out = self::renameRowLoads($code);
			if ($out !== $code && file_put_contents($directory . '/' . $path, $out) === false) {
				throw new \RuntimeException("could not write row loads in $path");
			}
		}
	}

	/**
	 * Points the '#theme' strings of a renamed module at the renamed theme hooks.
	 *
	 * The theme registry gives a hook that starts with a renamed module's Drupal 7 name the `anachron_`
	 * prefix (Registry::processExtension). A theme() call is mapped at run time; a render array's '#theme'
	 * string is not, so the string is renamed here.
	 *
	 * @param string $directory
	 *   The renamed module's directory, absolute. Call it for an aliased module only.
	 */
	public static function themeHooks(string $directory): void
	{
		foreach (self::read($directory) as $path => $code) {
			$out = self::renameThemeHooks($code);
			if ($out !== $code && file_put_contents($directory . '/' . $path, $out) === false) {
				throw new \RuntimeException("could not write theme hooks in $path");
			}
		}
	}

	/**
	 * Passes the search type of a Drupal 7 view query through anachron_search_type().
	 *
	 * Drupal 7 views searches the base table's type: the searchExpression() second argument, and the
	 * type condition on search_index. Drupal 11 writes node search under another type, so the value is
	 * mapped where it is used.
	 *
	 * @param string $directory
	 *   The renamed module's directory, absolute. Call it for an aliased module only.
	 */
	public static function searchTypes(string $directory): void
	{
		foreach (self::read($directory) as $path => $code) {
			$out = self::renameSearchTypes($code);
			if ($out !== $code && file_put_contents($directory . '/' . $path, $out) === false) {
				throw new \RuntimeException("could not write search types in $path");
			}
		}
	}

	/**
	 * Lists the functions an aliased module declares under its Drupal 7 name.
	 *
	 * Each is renamed with the module, so a hook is found under the alias by module name, and so
	 * is a function a caller builds from the module name. A function in a module nested inside the
	 * directory, which has its own info file, keeps its name because its module is not renamed.
	 * A `*_hook_name` function keeps its name too: CTools finds it by the owner's Drupal 7 name.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $legacy
	 *   The Drupal 7 machine names of the modules in the directory.
	 *
	 * @return array<int, string>
	 *   The function names, each starting with a legacy module name and an underscore.
	 */
	public static function declared(string $directory, array $legacy): array
	{
		$nested = [];
		$walk = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
		);
		foreach ($walk as $file) {
			$path = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1);
			$name = preg_replace('#\.info(\.yml)?$#', '', basename($path), -1, $count);
			if (
				$file->isFile() &&
				$count === 1 &&
				str_contains($path, '/') &&
				!in_array($name, $legacy, true)
			) {
				$nested[] = dirname($path);
			}
		}
		$names = [];
		foreach (self::read($directory, $nested) as $code) {
			foreach (self::functions($code) as $function) {
				if (str_ends_with($function, '_hook_name')) {
					continue;
				}
				foreach ($legacy as $module) {
					if (str_starts_with(strtolower($function), $module . '_')) {
						$names[] = $function;
						break;
					}
				}
			}
		}
		return array_values(array_unique($names));
	}

	/**
	 * Lists the named functions declared outside any class in a source string.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return array<int, string>
	 *   The function names.
	 */
	private static function functions(string $code): array
	{
		$tokens = token_get_all($code);
		$names = [];
		$depth = 0;
		$classes = [];
		$pendingClass = false;
		foreach ($tokens as $at => $token) {
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
				if ($pendingClass) {
					$classes[] = $depth;
					$pendingClass = false;
				}
			} elseif ($token === '}') {
				if ($classes !== [] && end($classes) === $depth) {
					array_pop($classes);
				}
				$depth--;
			} elseif (
				is_array($token) &&
				in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
			) {
				$before = self::significant($tokens, $at, -1);
				$pendingClass = !(
					is_array($before) && in_array($before[0], [T_DOUBLE_COLON], true)
				);
			} elseif (is_array($token) && $token[0] === T_FUNCTION && $classes === []) {
				$name = self::significant($tokens, $at, 1, true);
				if (is_array($name) && $name[0] === T_STRING) {
					$names[] = $name[1];
				}
			}
		}
		return $names;
	}

	/**
	 * Finds the nearest token before or after an index that is not space, a comment or a reference mark.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index to start from.
	 * @param int $step
	 *   Use 1 to look after, -1 to look before.
	 * @param bool $skipReference
	 *   Whether to pass over the ampersand of a function returned by reference.
	 *
	 * @return string|array{int, string, int}|null
	 *   The token, or null at the end of the list.
	 */
	private static function significant(
		array $tokens,
		int $at,
		int $step,
		bool $skipReference = false,
	): string|array|null {
		$skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
		if ($skipReference) {
			$skipped[] = T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
		}
		for ($k = $at + $step; isset($tokens[$k]); $k += $step) {
			if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], $skipped, true)) {
				return $tokens[$k];
			}
		}
		return null;
	}

	/**
	 * Replaces a ModuleAliases literal that sits beside a module variable in an equality test.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each such literal renamed, or the same string when none is.
	 */
	private static function aliasLiterals(string $code): string
	{
		$tokens = token_get_all($code);
		foreach ($tokens as $at => $token) {
			if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}
			$quote = $token[1][0];
			$name = substr($token[1], 1, -1);
			if (
				isset(ModuleAliases::TABLE[$name]) &&
				$token[1] === $quote . $name . $quote &&
				self::comparesModuleVariable($tokens, $at)
			) {
				$tokens[$at][1] = $quote . ModuleAliases::TABLE[$name] . $quote;
			}
		}
		return implode(
			'',
			array_map(
				static fn(string|array $token): string => is_array($token) ? $token[1] : $token,
				$tokens,
			),
		);
	}

	/**
	 * Renames the entity_load() calls inside a function or method named get_result_entities().
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each such call renamed, or the same string when none is.
	 */
	private static function renameRowLoads(string $code): string
	{
		$tokens = token_get_all($code);
		$depth = 0;
		$body = null;
		$pending = false;
		foreach ($tokens as $at => $token) {
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
				if ($pending) {
					$body = $depth;
					$pending = false;
				}
			} elseif ($token === '}') {
				if ($body === $depth) {
					$body = null;
				}
				$depth--;
			} elseif ($token === ';') {
				$pending = false;
			} elseif (is_array($token) && $token[0] === T_FUNCTION) {
				$name = self::significant($tokens, $at, 1, true);
				$pending = is_array($name) && $name[1] === 'get_result_entities';
			} elseif (
				$body !== null &&
				is_array($token) &&
				$token[0] === T_STRING &&
				$token[1] === 'entity_load'
			) {
				$before = self::significant($tokens, $at, -1);
				$after = self::significant($tokens, $at, 1);
				$member =
					is_array($before) &&
					in_array(
						$before[0],
						[T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON],
						true,
					);
				if ($after === '(' && !$member) {
					$tokens[$at][1] = 'anachron_load_row_entities';
				}
			}
		}
		return implode(
			'',
			array_map(
				static fn(string|array $token): string => is_array($token) ? $token[1] : $token,
				$tokens,
			),
		);
	}

	/**
	 * Renames a theme hook string in a '#theme' key when the hook belongs to a renamed module.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each such string renamed, or the same string when none is.
	 */
	private static function renameThemeHooks(string $code): string
	{
		$tokens = token_get_all($code);
		foreach ($tokens as $at => $token) {
			if (
				!is_array($token) ||
				$token[0] !== T_CONSTANT_ENCAPSED_STRING ||
				!in_array($token[1], ["'#theme'", '"#theme"'], true)
			) {
				continue;
			}
			$next = self::neighbour($tokens, $at, 1);
			if ($next !== null && self::kind($tokens[$next]) === ']') {
				$next = self::neighbour($tokens, $next, 1);
				if ($next === null || self::kind($tokens[$next]) !== '=') {
					continue;
				}
			} elseif ($next === null || self::kind($tokens[$next]) !== T_DOUBLE_ARROW) {
				continue;
			}
			$value = self::neighbour($tokens, $next, 1);
			if (
				$value === null ||
				!is_array($tokens[$value]) ||
				$tokens[$value][0] !== T_CONSTANT_ENCAPSED_STRING
			) {
				continue;
			}
			$end = self::neighbour($tokens, $value, 1);
			if ($end === null || !in_array(self::kind($tokens[$end]), [',', ']', ')', ';'], true)) {
				continue;
			}
			$quote = $tokens[$value][1][0];
			$name = substr($tokens[$value][1], 1, -1);
			if (self::isRenamedHook($name) && $tokens[$value][1] === $quote . $name . $quote) {
				$tokens[$value][1] = $quote . 'anachron_' . $name . $quote;
			}
		}
		return implode(
			'',
			array_map(
				static fn(string|array $token): string => is_array($token) ? $token[1] : $token,
				$tokens,
			),
		);
	}

	/**
	 * Tells whether a theme hook name starts with the Drupal 7 name of a renamed module.
	 *
	 * @param string $name
	 *   The hook name.
	 */
	private static function isRenamedHook(string $name): bool
	{
		foreach (array_keys(ModuleAliases::TABLE) as $legacy) {
			if (str_starts_with($name, $legacy . '_')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wraps the search type argument of searchExpression() and of a search_index type condition.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each such argument wrapped in anachron_search_type(), or the same string when none is.
	 */
	private static function renameSearchTypes(string $code): string
	{
		$tokens = token_get_all($code);
		$before = [];
		$after = [];
		foreach ($tokens as $at => $token) {
			if (
				!is_array($token) ||
				$token[0] !== T_STRING ||
				!in_array($token[1], ['searchExpression', 'condition'], true)
			) {
				continue;
			}
			$prev = self::neighbour($tokens, $at, -1);
			$open = self::neighbour($tokens, $at, 1);
			if (
				$prev === null ||
				self::kind($tokens[$prev]) !== T_OBJECT_OPERATOR ||
				$open === null ||
				self::kind($tokens[$open]) !== '('
			) {
				continue;
			}
			$args = self::arguments($tokens, $open);
			if (!isset($args[1])) {
				continue;
			}
			if ($token[1] === 'condition' && !self::isSearchTypeColumn($tokens, $args[0])) {
				continue;
			}
			$span = self::span($tokens, $args[1][0], $args[1][1]);
			if ($span !== null) {
				$before[$span[0]] = 'anachron_search_type(';
				$after[$span[1]] = ')';
			}
		}
		$out = '';
		foreach ($tokens as $at => $token) {
			$out .=
				($before[$at] ?? '') .
				(is_array($token) ? $token[1] : $token) .
				($after[$at] ?? '');
		}
		return $out;
	}

	/**
	 * Splits the argument list of a call into the index range of each argument.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the call's opening parenthesis.
	 *
	 * @return array<int, array{int, int}>
	 *   The first and last index of each argument, including its spaces.
	 */
	private static function arguments(array $tokens, int $open): array
	{
		$args = [];
		$depth = 0;
		$start = $open + 1;
		for ($k = $open; isset($tokens[$k]); $k++) {
			$kind = self::kind($tokens[$k]);
			if (
				$kind === '(' ||
				$kind === '[' ||
				$kind === '{' ||
				$kind === T_CURLY_OPEN ||
				$kind === T_DOLLAR_OPEN_CURLY_BRACES
			) {
				$depth++;
			} elseif ($kind === ')' || $kind === ']' || $kind === '}') {
				$depth--;
				if ($depth === 0) {
					$args[] = [$start, $k - 1];
					break;
				}
			} elseif ($kind === ',' && $depth === 1) {
				$args[] = [$start, $k - 1];
				$start = $k + 1;
			}
		}
		return $args;
	}

	/**
	 * Finds the first and last token of an index range that are not space or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $start
	 *   First index of the range.
	 * @param int $end
	 *   Last index of the range.
	 *
	 * @return array{int, int}|null
	 *   The first and last significant index, or null when the range holds none.
	 */
	private static function span(array $tokens, int $start, int $end): ?array
	{
		$first = null;
		$last = null;
		for ($k = $start; $k <= $end; $k++) {
			if (
				!in_array(self::kind($tokens[$k]), [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$first ??= $k;
				$last = $k;
			}
		}
		return $first === null ? null : [$first, $last];
	}

	/**
	 * Tells whether a range of tokens is the search_index type column.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The first and last index of the range.
	 */
	private static function isSearchTypeColumn(array $tokens, array $range): bool
	{
		$text = '';
		for ($k = $range[0]; $k <= $range[1]; $k++) {
			$text .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
		}
		return str_contains($text, '$search_index.type');
	}

	/**
	 * Tells whether the literal at an index is one side of an equality test on a module variable.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the string literal.
	 *
	 * @return bool
	 *   True when the other side is a variable whose name contains "module" and is not indexed or called.
	 */
	private static function comparesModuleVariable(array $tokens, int $at): bool
	{
		$equality = [T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL];
		$left = self::neighbour($tokens, $at, -1);
		$right = self::neighbour($tokens, $at, 1);
		if ($left !== null && in_array(self::kind($tokens[$left]), $equality, true)) {
			$variable = self::neighbour($tokens, $left, -1);
		} elseif ($right !== null && in_array(self::kind($tokens[$right]), $equality, true)) {
			$variable = self::neighbour($tokens, $right, 1);
		} else {
			return false;
		}
		if ($variable === null || self::kind($tokens[$variable]) !== T_VARIABLE) {
			return false;
		}
		if (stripos((string) $tokens[$variable][1], 'module') === false) {
			return false;
		}
		$next = self::neighbour($tokens, $variable, 1);
		$accessors = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '[', '('];
		return $next === null || !in_array(self::kind($tokens[$next]), $accessors, true);
	}

	/**
	 * Finds the index of the nearest token before or after an index that is not space or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index to start from.
	 * @param int $step
	 *   Use 1 to look after, -1 to look before.
	 *
	 * @return int|null
	 *   The index, or null at the end of the list.
	 */
	private static function neighbour(array $tokens, int $at, int $step): ?int
	{
		for ($k = $at + $step; isset($tokens[$k]); $k += $step) {
			if (
				!in_array(self::kind($tokens[$k]), [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Gives the kind of a token: its id for a named token, or its text for a single character.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 */
	private static function kind(string|array $token): int|string
	{
		return is_array($token) ? $token[0] : $token;
	}

	/**
	 * Tells whether a path is inside one of the directories.
	 *
	 * @param string $path
	 *   A path inside the module.
	 * @param array<int, string> $directories
	 *   Directories relative to the module, or to the output root.
	 *
	 * @return bool
	 *   True when the path starts with a directory and a slash.
	 */
	private static function under(string $path, array $directories): bool
	{
		foreach ($directories as $directory) {
			if ($path === $directory || str_starts_with($path, rtrim($directory, '/') . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads the runtime PHP files of a module, keyed by their path inside it.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $skip
	 *   Directories inside it to leave out.
	 *
	 * @return array<string, string>
	 *   The source of each file, keyed by its path.
	 */
	private static function read(string $directory, array $skip = []): array
	{
		$files = [];
		$walk = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
		);
		foreach ($walk as $file) {
			$path = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1);
			if (
				!$file->isFile() ||
				!preg_match(self::FILES, $path) ||
				preg_match(self::SKIPPED, $path) ||
				self::under($path, $skip)
			) {
				continue;
			}
			if (str_ends_with($path, '.api.php')) {
				continue;
			}
			$files[$path] = (string) file_get_contents($file->getPathname());
		}
		ksort($files);
		return $files;
	}
}
