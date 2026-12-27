<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Rewrite;

/**
 * Decides whether a file belongs to a package written for Joomla 3.
 *
 * A package is written for Joomla 3 when its manifest says `version="3.*"`, or when the manifest
 * has no `namespace` element, which Joomla 4 and later require. The manifest is the nearest XML
 * file whose root is `extension`, looked up from the file's own directory upward.
 */
final class Joomla3Manifest
{
	/**
	 * Checks whether an XML document is an extension manifest.
	 *
	 * @param string $xml
	 *   The document.
	 *
	 * @return bool
	 *   True when its root element is `extension`.
	 */
	public static function isManifest(string $xml): bool
	{
		$pattern = '/^\s*(?:(?:<\?.*?\?>|<!DOCTYPE[^>]*>)\s*)*<extension\b/si';

		return preg_match($pattern, self::withoutComments($xml)) === 1;
	}

	/**
	 * Checks whether a manifest is written for Joomla 3.
	 *
	 * @param string $xml
	 *   The manifest.
	 *
	 * @return bool
	 *   True for a manifest version below 4; with no version, for one without a namespace element
	 *   that is not a package, since a package never declares one.
	 */
	public static function isJoomla3(string $xml): bool
	{
		$xml = self::withoutComments($xml);

		preg_match('/<extension\b([^>]*)>/', $xml, $root);
		preg_match('/\bversion\s*=\s*"([^"]*)"/', $root[1] ?? '', $version);

		// kunena declares version 4 with no namespace element, so the version decides when present
		if (preg_match('/^(\d+)/', $version[1] ?? '', $major) === 1) {
			return (int) $major[1] < 4;
		}

		return preg_match('/<namespace\b/', $xml) !== 1 &&
			preg_match('/\btype\s*=\s*"package"/', $root[1] ?? '') !== 1;
	}

	/**
	 * Checks whether PHP source names a class Joomla 3 does not have.
	 *
	 * A package that does was written to run on Joomla 4 or later too, whatever its manifest
	 * version says, so it is told the running version.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return bool
	 *   True when it names something under `Joomla\Database`, which Joomla 3 does not ship.
	 */
	public static function namesJoomla4(string $code): bool
	{
		return preg_match('/(?<!\w)(?<!\w\\\\)Joomla\\\\Database\\\\[A-Z]/', $code) === 1;
	}

	/**
	 * Decides whether the package a file belongs to is written for Joomla 3.
	 *
	 * @param array<string, bool> $manifests
	 *   Each manifest's directory, relative to the tree root with `''` for the root, mapped to
	 *   whether it is written for Joomla 3.
	 * @param string $relative
	 *   The file, relative to the tree root.
	 *
	 * @return bool
	 *   The nearest manifest's answer, or false when no directory above the file has one.
	 */
	public static function governs(array $manifests, string $relative): bool
	{
		$key = self::governor($manifests, $relative);

		return $key !== null && $manifests[$key];
	}

	/**
	 * Finds the manifest a file belongs to: the nearest one at or above it.
	 *
	 * @param array<string, bool> $manifests
	 *   Manifests by directory, as for governs().
	 * @param string $relative
	 *   The file, relative to the tree root.
	 *
	 * @return string|null
	 *   The manifest's directory, or null when no directory above the file has one.
	 */
	public static function governor(array $manifests, string $relative): ?string
	{
		$dir = dirname($relative);

		while (true) {
			$key = $dir === '.' ? '' : $dir;

			if (isset($manifests[$key])) {
				return $key;
			}

			if ($key === '') {
				return null;
			}

			$dir = dirname($dir);
		}
	}

	/**
	 * Removes XML comments, so a commented-out element does not count.
	 *
	 * @param string $xml
	 *   The document.
	 *
	 * @return string
	 *   The document without comments.
	 */
	private static function withoutComments(string $xml): string
	{
		return preg_replace('/<!--.*?-->/s', '', $xml) ?? $xml;
	}
}
