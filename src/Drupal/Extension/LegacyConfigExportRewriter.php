<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Adds the `config_export` key that a Drupal 8 alpha configuration entity annotation lacked.
 *
 * Drupal 8 alphas wrote an entity's configuration from the keys of its config schema. Drupal 11
 * reads the list from the annotation and refuses an entity type that has none, so the module
 * cannot be enabled. The list is the mapping keys of the schema named `MODULE.PREFIX.*`, in
 * schema order, where MODULE is the module of the class's namespace and PREFIX its
 * `config_prefix`. The key goes on the `config_prefix` line, so no line is added.
 *
 * An annotation that has the key, a class whose namespace names no module, and an entity type
 * whose schema has no mapping are left alone.
 */
final class LegacyConfigExportRewriter
{
	/**
	 * Adds the key to every annotation that lacks it.
	 *
	 * @param string $code
	 *   PHP source of one class.
	 * @param string $schema
	 *   The text of the module's configuration schema files.
	 *
	 * @return string
	 *   The source with the key added, or the same string when nothing needed it.
	 */
	public function rewrite(string $code, string $schema): string
	{
		if (!str_contains($code, '@ConfigEntityType(')) {
			return $code;
		}
		$module = self::module($code);
		if ($module === null) {
			return $code;
		}
		$annotation = self::annotation($code);
		if ($annotation === null || str_contains($annotation['text'], 'config_export')) {
			return $code;
		}
		if (!preg_match('/config_prefix\s*=\s*"([^"]+)"/', $annotation['text'], $prefix)) {
			return $code;
		}
		$keys = self::mappingKeys($schema, $module . '.' . $prefix[1] . '.*');
		if ($keys === []) {
			return $code;
		}
		$list = implode(', ', array_map(static fn(string $key): string => '"' . $key . '"', $keys));
		$edited = preg_replace(
			'/config_prefix\s*=\s*"' . preg_quote($prefix[1], '/') . '"/',
			'config_export = {' . $list . '}, $0',
			$annotation['text'],
			1,
		);
		return substr($code, 0, $annotation['at']) .
			$edited .
			substr($code, $annotation['at'] + strlen($annotation['text']));
	}

	/**
	 * Reads the module a class belongs to from its namespace.
	 */
	private static function module(string $code): ?string
	{
		return preg_match('/^namespace\s+Drupal\\\\([a-z0-9_]+)\\\\/m', $code, $match)
			? $match[1]
			: null;
	}

	/**
	 * Finds the text of the `@ConfigEntityType(...)` annotation and where it starts.
	 *
	 * @return array{text: string, at: int}|null
	 *   The annotation, or null when its parentheses do not balance.
	 */
	private static function annotation(string $code): ?array
	{
		$start = strpos($code, '@ConfigEntityType(');
		if ($start === false) {
			return null;
		}
		$depth = 0;
		for (
			$i = $start + strlen('@ConfigEntityType'), $length = strlen($code);
			$i < $length;
			$i++
		) {
			if ($code[$i] === '(') {
				$depth++;
			} elseif ($code[$i] === ')' && --$depth === 0) {
				return ['text' => substr($code, $start, $i - $start + 1), 'at' => $start];
			}
		}
		return null;
	}

	/**
	 * Lists the keys of the `mapping` of one schema entry.
	 *
	 * @param string $schema
	 *   The schema text.
	 * @param string $name
	 *   The entry's name, such as `uc_country.country.*`.
	 *
	 * @return list<string>
	 *   The keys in file order, or an empty list when the entry or its mapping is missing.
	 */
	private static function mappingKeys(string $schema, string $name): array
	{
		$inEntry = false;
		$inMapping = false;
		$keys = [];
		foreach (preg_split('/\R/', $schema) ?: [] as $line) {
			if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
				continue;
			}
			$indent = strlen($line) - strlen(ltrim($line));
			if ($indent === 0) {
				if ($inEntry) {
					break;
				}
				$inEntry = trim(rtrim($line), ':\'"') === $name;
				continue;
			}
			if (!$inEntry) {
				continue;
			}
			if ($indent === 2) {
				$inMapping = rtrim($line) === '  mapping:';
			} elseif (
				$inMapping &&
				$indent === 4 &&
				preg_match('/^\s+([A-Za-z0-9_]+):/', $line, $m)
			) {
				$keys[] = $m[1];
			}
		}
		return $keys;
	}
}
