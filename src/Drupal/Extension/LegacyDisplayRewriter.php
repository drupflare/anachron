<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Writes a base field display option that hides a field the way Drupal 11 reads it.
 *
 * Drupal 8 alpha code hid a base field with `setDisplayOptions('form', ['type' => 'hidden'])`.
 * Drupal 11 has no widget or formatter named hidden and fails when a display is saved, and reads
 * `'region' => 'hidden'` instead. Only an options array with no nested array or call is read.
 */
final class LegacyDisplayRewriter
{
	/**
	 * Replaces the hidden type in each matching options array of one source.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with `'type' => 'hidden'` written as `'region' => 'hidden'`, or the same string.
	 */
	public function rewrite(string $code): string
	{
		if (!str_contains($code, 'setDisplayOptions')) {
			return $code;
		}
		$pattern =
			'/(->setDisplayOptions\(\s*[\'"](?:form|view)[\'"]\s*,\s*(?:array\(|\[))([^()\[\]]*)/';
		return (string) preg_replace_callback(
			$pattern,
			static fn(array $m): string => $m[1] .
				preg_replace(
					'/([\'"])type\1(\s*=>\s*)([\'"])hidden\3/',
					"\$1region\$1\$2\$3hidden\$3",
					$m[2],
				),
			$code,
		);
	}
}
