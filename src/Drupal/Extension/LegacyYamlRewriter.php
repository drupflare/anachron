<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Drops the earlier of each repeated key in a YAML block mapping.
 *
 * The 2013 YAML parser kept the last value of a repeated key. Symfony YAML throws
 * "Duplicate key", so core refuses to install a module that ships one. The rewrite works
 * on lines: each removed key takes the lines nested under it, and every other line stays
 * byte for byte. A repeat it cannot judge stays and is listed in $refused: a repeat inside
 * a flow mapping, or any repeat in a document with tab indentation.
 */
final class LegacyYamlRewriter
{
	private const KEY =
		'/^(\'(?:[^\']|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|' .
		'[^ \\t#\'"\\[\\]{},&*!|>%@`\\-][^#]*?)[ \\t]*:(?=[ \\t]|$)/';
	private const BLOCK = '/^[|>][0-9+\\-]*([ \\t]+#.*)?$/';
	private const MARKER = '/^---([ \\t]|$)/';
	private const TABBED = '/^[ \\t]*\\t/';

	/**
	 * Removes each earlier occurrence of a repeated key in a source.
	 *
	 * @param string $yaml
	 *   YAML source, with `\n` or `\r\n` line endings.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each repeat that stays as written, with its 1-based line, in line order.
	 *
	 * @return string
	 *   The rewritten source, or the same string when there is nothing to remove.
	 */
	public function rewrite(string $yaml, array &$refused = []): string
	{
		$lines = preg_split('/(?<=\n)/', $yaml, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$removed = [];
		$new = [];
		$from = 0;
		foreach ($lines as $i => $line) {
			if ($i > 0 && preg_match(self::MARKER, $this->body($line)) === 1) {
				$this->document($lines, $from, $i, $removed, $new);
				$from = $i;
			}
		}
		$this->document($lines, $from, count($lines), $removed, $new);
		usort($new, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);
		foreach ($new as $row) {
			$refused[] = $row;
		}
		if ($removed === []) {
			return $yaml;
		}
		$out = '';
		foreach ($lines as $i => $line) {
			if (!isset($removed[$i])) {
				$out .= $line;
			}
		}
		return $out;
	}

	private function body(string $line): string
	{
		return rtrim($line, "\r\n");
	}

	private function isBlankOrComment(string $body): bool
	{
		$text = trim($body, " \t");
		return $text === '' || $text[0] === '#';
	}

	private function isItem(string $rest): bool
	{
		return $rest === '-' || str_starts_with($rest, '- ') || str_starts_with($rest, "-\t");
	}

	private function normalizeKey(string $raw): string
	{
		if (strlen($raw) >= 2 && $raw[0] === "'" && str_ends_with($raw, "'")) {
			return str_replace("''", "'", substr($raw, 1, -1));
		}
		if (strlen($raw) >= 2 && $raw[0] === '"' && str_ends_with($raw, '"')) {
			return substr($raw, 1, -1);
		}
		return $raw;
	}

	// a quote opens a scalar only at the start of a token, never inside a plain word
	private function opensQuote(string $text, int $k): bool
	{
		return $k === 0 || str_contains("{[,: \t\r\n", $text[$k - 1]);
	}

	/** @param list<array{col: int, keys: array<string, int>}> $stack */
	private function pop(array &$stack, int $col): void
	{
		while ($stack !== [] && $stack[count($stack) - 1]['col'] > $col) {
			array_pop($stack);
		}
	}

	/**
	 * @param list<array{col: int, keys: array<string, int>}> $stack
	 * @param list<array{int, string, int}> $repeats
	 */
	private function register(
		array &$stack,
		array &$repeats,
		string $key,
		int $line,
		int $col,
	): void {
		$this->pop($stack, $col);
		$last = count($stack) - 1;
		if ($last >= 0 && $stack[$last]['col'] === $col) {
			if (isset($stack[$last]['keys'][$key])) {
				$repeats[] = [$stack[$last]['keys'][$key], $key, $col];
			}
			$stack[$last]['keys'][$key] = $line;
		} else {
			$stack[] = ['col' => $col, 'keys' => [$key => $line]];
		}
	}

	/**
	 * @param list<string> $lines
	 * @param array<int, true> $removed
	 * @param array<int, array{line: int, reason: string}> $new
	 */
	private function document(array $lines, int $from, int $to, array &$removed, array &$new): void
	{
		$tabbed = false;
		$stack = [];
		$repeats = [];
		$i = $from;
		while ($i < $to) {
			$body = $this->body($lines[$i]);
			if ($this->isBlankOrComment($body)) {
				$i++;
				continue;
			}
			if (preg_match(self::TABBED, $body) === 1) {
				$tabbed = true;
			}
			$indent = strspn($body, ' ');
			$this->pop($stack, $indent);
			$col = $indent;
			while ($this->isItem(substr($body, $col))) {
				$col++;
				$col += strspn(substr($body, $col), " \t");
			}
			$at = $col;
			$keyCol = $indent;
			if (preg_match(self::KEY, substr($body, $col), $m) === 1) {
				$this->register($stack, $repeats, $this->normalizeKey($m[1]), $i, $col);
				$keyCol = $col;
				$at = $col + strlen($m[0]);
				$at += strspn(substr($body, $at), " \t");
			}
			$value = rtrim(substr($body, $at), " \t");
			if (str_starts_with($value, '{')) {
				$i = $this->flow($lines, $i, $to, $at, $new);
			} elseif (preg_match(self::BLOCK, $value) === 1) {
				$i = $this->skipScalar($lines, $i + 1, $to, $keyCol);
			} else {
				$i++;
			}
		}
		foreach ($repeats as [$earlier, $key, $col]) {
			if ($tabbed) {
				$new[] = [
					'line' => $earlier + 1,
					'reason' => "duplicate key \"$key\" in a document with tab indentation",
				];
				continue;
			}
			$body = $this->body($lines[$earlier]);
			if ($this->isItem(substr($body, strspn($body, ' ')))) {
				$new[] = [
					'line' => $earlier + 1,
					'reason' => "duplicate key \"$key\" opens a sequence item",
				];
				continue;
			}
			$end = $this->blockEnd($lines, $earlier, $to, $col);
			for ($k = $earlier; $k <= $end; $k++) {
				$removed[$k] = true;
			}
		}
	}

	// blank and comment lines count only when a nested line follows them
	private function blockEnd(array $lines, int $from, int $to, int $col): int
	{
		$end = $from;
		for ($k = $from + 1; $k < $to; $k++) {
			$body = $this->body($lines[$k]);
			$text = trim($body, " \t");
			if ($text === '') {
				continue;
			}
			$indent = strspn($body, ' ');
			if ($indent > $col || ($indent === $col && $this->isItem(substr($body, $indent)))) {
				$end = $k;
			} elseif ($text[0] !== '#') {
				break;
			}
		}
		return $end;
	}

	private function skipScalar(array $lines, int $from, int $to, int $col): int
	{
		$j = $from;
		while ($j < $to) {
			$body = $this->body($lines[$j]);
			if (trim($body, " \t") !== '' && strspn($body, ' ') <= $col) {
				break;
			}
			$j++;
		}
		return $j;
	}

	/** @param array<int, array{line: int, reason: string}> $new */
	private function flow(array $lines, int $from, int $to, int $at, array &$new): int
	{
		$chunk = '';
		$j = $from;
		while ($j < $to && $this->closer($chunk, 0) === null) {
			$chunk .= $j === $from ? substr($lines[$j], $at) : $lines[$j];
			$j++;
		}
		if ($this->closer($chunk, 0) === null) {
			$new[] = ['line' => $from + 1, 'reason' => 'a flow mapping that is not closed'];
			return $from + 1;
		}
		$repeats = [];
		$this->flowRepeats($chunk, 0, $repeats);
		foreach ($repeats as [$offset, $key]) {
			$new[] = [
				'line' => $from + 1 + substr_count($chunk, "\n", 0, $offset),
				'reason' => "duplicate key \"$key\" in a flow mapping",
			];
		}
		return $j;
	}

	private function closer(string $text, int $open): ?int
	{
		$depth = 0;
		$quote = '';
		for ($k = $open; $k < strlen($text); $k++) {
			$c = $text[$k];
			if ($quote === "'") {
				if ($c === "'") {
					$quote = '';
				}
			} elseif ($quote === '"') {
				if ($c === '\\') {
					$k++;
				} elseif ($c === '"') {
					$quote = '';
				}
			} elseif (($c === "'" || $c === '"') && $this->opensQuote($text, $k)) {
				$quote = $c;
			} elseif ($c === '{' || $c === '[') {
				$depth++;
			} elseif ($c === '}' || $c === ']') {
				if (--$depth === 0) {
					return $k;
				}
			}
		}
		return null;
	}

	/** @return list<int> */
	private function topLevel(string $text, int $from, int $to, string $char): array
	{
		$at = [];
		$depth = 0;
		$quote = '';
		for ($k = $from; $k < $to; $k++) {
			$c = $text[$k];
			if ($quote === "'") {
				if ($c === "'") {
					$quote = '';
				}
			} elseif ($quote === '"') {
				if ($c === '\\') {
					$k++;
				} elseif ($c === '"') {
					$quote = '';
				}
			} elseif (($c === "'" || $c === '"') && $this->opensQuote($text, $k)) {
				$quote = $c;
			} elseif ($depth === 0 && $c === $char) {
				$at[] = $k;
			} elseif ($c === '{' || $c === '[') {
				$depth++;
			} elseif ($c === '}' || $c === ']') {
				$depth--;
			}
		}
		return $at;
	}

	/** @param list<array{0: int, 1: string}> $repeats */
	private function flowRepeats(string $text, int $open, array &$repeats): void
	{
		$close = $this->closer($text, $open);
		if ($close === null) {
			return;
		}
		$ends = $this->topLevel($text, $open + 1, $close, ',');
		$ends[] = $close;
		$from = $open + 1;
		$seen = [];
		foreach ($ends as $end) {
			$colon = $this->topLevel($text, $from, $end, ':')[0] ?? null;
			$keyEnd = $colon ?? $end;
			$key = $this->normalizeKey(trim(substr($text, $from, $keyEnd - $from), " \t\r\n"));
			if ($key !== '') {
				if (isset($seen[$key])) {
					$repeats[] = [$from + strspn($text, " \t\r\n", $from), $key];
				}
				$seen[$key] = true;
			}
			if ($colon !== null) {
				$value = $colon + 1 + strspn($text, " \t\r\n", $colon + 1);
				if ($value < $end && $text[$value] === '{') {
					$this->flowRepeats($text, $value, $repeats);
				}
			}
			$from = $end + 1;
		}
	}
}
