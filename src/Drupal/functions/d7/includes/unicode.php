<?php

/**
 * @file
 * Drupal 7 functions from includes/unicode.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Unicode;

if (!function_exists('truncate_utf8')) {
	/**
	 * Truncates a UTF-8 string, as Drupal 7's truncate_utf8() did.
	 *
	 * The ellipsis is the three-dot string Drupal 7 used, not the single character that
	 * Unicode::truncate() adds.
	 *
	 * @param string $string
	 *   The string to truncate.
	 * @param int $max_length
	 *   The maximum length in characters, including the ellipsis.
	 * @param bool $wordsafe
	 *   Whether to cut at the last word boundary.
	 * @param bool $add_ellipsis
	 *   Whether to append '...' to a truncated string.
	 * @param int $min_wordsafe_length
	 *   The shortest string a word-safe cut may leave.
	 *
	 * @return string
	 *   The truncated string.
	 */
	function truncate_utf8(
		$string,
		$max_length,
		$wordsafe = false,
		$add_ellipsis = false,
		$min_wordsafe_length = 1,
	) {
		$ellipsis = '';
		$max_length = max($max_length, 0);
		$min_wordsafe_length = max($min_wordsafe_length, 0);

		if (mb_strlen($string) <= $max_length) {
			return $string;
		}

		if ($add_ellipsis) {
			$ellipsis = mb_substr((string) t('...'), 0, $max_length);
			$max_length = max($max_length - mb_strlen($ellipsis), 0);
		}

		if ($max_length <= $min_wordsafe_length) {
			$wordsafe = false;
		}

		if ($wordsafe) {
			$found = preg_match(
				'/^(.{' .
					$min_wordsafe_length .
					',' .
					$max_length .
					'})[' .
					Unicode::PREG_CLASS_WORD_BOUNDARY .
					']/us',
				$string,
				$matches,
			);
			$string = $found ? $matches[1] : mb_substr($string, 0, $max_length);
		} else {
			$string = mb_substr($string, 0, $max_length);
		}

		if ($add_ellipsis) {
			$string .= $ellipsis;
		}

		return $string;
	}
}

if (!function_exists('mime_header_encode')) {
	/**
	 * Encodes a header value as UTF-8 base64 words, as Drupal 7's mime_header_encode() did.
	 *
	 * @param string $string
	 *   The header to encode.
	 *
	 * @return string
	 *   The encoded header, or the input when it is plain ASCII.
	 */
	function mime_header_encode($string)
	{
		if (!preg_match('/[^\x20-\x7E]/', $string)) {
			return $string;
		}
		$output = '';
		while ($string !== '') {
			$chunk = Unicode::truncateBytes($string, 47);
			$output .= ' =?UTF-8?B?' . base64_encode($chunk) . "?=\n";
			$string = substr($string, strlen($chunk));
		}
		return trim($output);
	}
}

if (!function_exists('drupal_convert_to_utf8')) {
	/**
	 * Converts a string to UTF-8, as Drupal 7's drupal_convert_to_utf8() did.
	 *
	 * @param string $data
	 *   The string to convert.
	 * @param string $encoding
	 *   The source encoding.
	 *
	 * @return string|false
	 *   The converted string, or false when no converter is available.
	 */
	function drupal_convert_to_utf8($data, $encoding)
	{
		if (function_exists('iconv')) {
			$out = @iconv($encoding, 'utf-8', $data);
		} elseif (function_exists('mb_convert_encoding')) {
			$out = @mb_convert_encoding($data, 'utf-8', $encoding);
		} elseif (function_exists('recode_string')) {
			$out = @recode_string($encoding . '..utf-8', $data);
		} else {
			watchdog(
				'php',
				'Unsupported encoding %s. Please install iconv, GNU recode or mbstring for PHP.',
				['%s' => $encoding],
				WATCHDOG_ERROR,
			);
			return false;
		}

		return $out;
	}
}
