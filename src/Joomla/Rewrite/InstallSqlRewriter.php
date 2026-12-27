<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Rewrite;

/**
 * Adds the default that non-strict MySQL used to a NOT NULL column that has none.
 *
 * Joomla 3 ran with an empty sql_mode, so a NOT NULL column without a DEFAULT took the type's
 * implicit value when an INSERT left it out. Joomla 6 runs in STRICT_TRANS_TABLES, which rejects
 * that INSERT. The rewrite writes the implicit value as an explicit DEFAULT in CREATE TABLE and in
 * ALTER TABLE ADD, MODIFY and CHANGE. An existing DEFAULT is never changed.
 *
 * Primary keys, AUTO_INCREMENT and generated columns are left alone, as are geometry and JSON
 * columns. TEXT and BLOB take the parenthesised form, which MariaDB and MySQL 8.0.13 accept where
 * they refuse a literal. A statement the scanner
 * cannot read is returned unchanged and listed as unparsed.
 *
 * The report returned by rewrite() has four keys: sql (the rewritten text), defaults (each added
 * DEFAULT, with table, column and default), skipped (each NOT NULL column left without a default,
 * with table, column and reason) and unparsed (each statement left as it was, with statement and
 * reason).
 */
final class InstallSqlRewriter
{
	// these take a default only as an expression
	private const TEXT_TYPES = [
		'TINYTEXT',
		'TEXT',
		'MEDIUMTEXT',
		'LONGTEXT',
		'TINYBLOB',
		'BLOB',
		'MEDIUMBLOB',
		'LONGBLOB',
	];

	// no empty value of these types exists to write
	private const NO_DEFAULT_TYPES = [
		'GEOMETRY',
		'POINT',
		'LINESTRING',
		'POLYGON',
		'MULTIPOINT',
		'MULTILINESTRING',
		'MULTIPOLYGON',
		'GEOMETRYCOLLECTION',
		'JSON',
	];

	private const NUMBER_TYPES = [
		'TINYINT',
		'SMALLINT',
		'MEDIUMINT',
		'INT',
		'INTEGER',
		'BIGINT',
		'BOOL',
		'BOOLEAN',
		'DECIMAL',
		'DEC',
		'NUMERIC',
		'FIXED',
		'FLOAT',
		'DOUBLE',
		'REAL',
		'BIT',
	];

	private const STRING_TYPES = ['CHAR', 'VARCHAR', 'BINARY', 'VARBINARY', 'SET'];

	private const DATE_TYPES = [
		'DATE' => "'0000-00-00'",
		'DATETIME' => "'0000-00-00 00:00:00'",
		'TIMESTAMP' => "'0000-00-00 00:00:00'",
		'TIME' => "'00:00:00'",
		'YEAR' => "'0000'",
	];

	private const TABLE_ITEM_WORDS = [
		'PRIMARY',
		'KEY',
		'UNIQUE',
		'INDEX',
		'FULLTEXT',
		'SPATIAL',
		'CONSTRAINT',
		'FOREIGN',
		'CHECK',
	];

	private const TYPE_MODIFIER =
		'/\G\s*(?:UNSIGNED|SIGNED|ZEROFILL|BINARY|ASCII|UNICODE' .
		'|(?:CHARACTER\s+SET|CHARSET|COLLATE)\s+\w+)\b/i';

	/**
	 * Rewrites every table definition in the SQL and reports what it changed.
	 *
	 * @param string $sql
	 *   The SQL as written, with the table prefix still in place.
	 *
	 * @return array<string, mixed>
	 *   The keys sql, defaults, skipped and unparsed, as described on the class.
	 */
	public function rewrite(string $sql): array
	{
		$report = ['sql' => $sql, 'defaults' => [], 'skipped' => [], 'unparsed' => []];
		$mask = self::mask($sql);

		if ($mask === null) {
			$report['unparsed'][] = [
				'statement' => self::excerpt($sql),
				'reason' => 'unterminated literal or comment',
			];

			return $report;
		}

		$out = '';
		$start = 0;
		foreach (self::statementEnds($mask) as $end) {
			$out .= $this->rewriteStatement(
				substr($sql, $start, $end - $start),
				substr($mask, $start, $end - $start),
				$report,
			);
			$start = $end;
		}
		$report['sql'] = $out;

		return $report;
	}

	/**
	 * Sends one statement to the CREATE or ALTER rewriter, or returns it unchanged.
	 *
	 * @param string $chunk
	 *   The statement as written, with its terminator.
	 * @param string $m
	 *   The statement with literals and comments masked to the same length.
	 * @param array<string, mixed> $report
	 *   The report being built; updated in place.
	 *
	 * @return string
	 *   The statement after the rewrite.
	 */
	private function rewriteStatement(string $chunk, string $m, array &$report): string
	{
		if (
			preg_match(
				'/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(`[^`]*`|\w+)\s*\(/i',
				$m,
				$h,
				PREG_OFFSET_CAPTURE,
			) === 1
		) {
			return $this->rewriteCreate($chunk, $m, $h, $report);
		}

		if (
			preg_match(
				'/^\s*ALTER\s+(?:IGNORE\s+)?TABLE\s+(`[^`]*`|\w+)\s+/i',
				$m,
				$h,
				PREG_OFFSET_CAPTURE,
			) === 1
		) {
			return $this->rewriteAlter($chunk, $m, $h, $report);
		}

		if (preg_match('/\/\*!.*\b(?:CREATE|ALTER)\s+TABLE\b/is', $chunk) === 1) {
			$report['unparsed'][] = [
				'statement' => self::excerpt($chunk),
				'reason' => 'table DDL inside a conditional comment',
			];
		}

		return $chunk;
	}

	/**
	 * Adds defaults to the column definitions of one CREATE TABLE statement.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param string $m
	 *   The statement with literals and comments masked.
	 * @param array<int, array{0: string, 1: int}> $h
	 *   The match of the table name in the mask, with offsets.
	 * @param array<string, mixed> $report
	 *   The report being built; updated in place.
	 *
	 * @return string
	 *   The statement after the rewrite.
	 */
	private function rewriteCreate(string $chunk, string $m, array $h, array &$report): string
	{
		$table = self::identOf($chunk, $h[1][1], strlen($h[1][0]));
		$open = $h[0][1] + strlen($h[0][0]) - 1;
		$close = self::matchParen($m, $open);

		if ($close === null) {
			$report['unparsed'][] = [
				'statement' => self::excerpt($chunk),
				'reason' => 'unbalanced parentheses',
			];

			return $chunk;
		}

		$items = self::splitTop($m, $open + 1, $close);
		$primary = [];
		foreach ($items as [$from, $to]) {
			if (preg_match('/\G\s*PRIMARY\s+KEY\b/i', $m, $pk, 0, $from) === 1) {
				$primary = array_merge($primary, self::backtickedNames($chunk, $from, $to));
			}
		}

		$edits = [];
		foreach ($items as [$from, $to]) {
			if (self::isTableItem($m, $from)) {
				continue;
			}
			$this->columnItem($chunk, $m, $from, $to, $table, $primary, $edits, $report);
		}

		return self::applyEdits($chunk, $edits);
	}

	/**
	 * Adds defaults to the columns that an ALTER TABLE adds, modifies or changes.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param string $m
	 *   The statement with literals and comments masked.
	 * @param array<int, array{0: string, 1: int}> $h
	 *   The match of the table name in the mask, with offsets.
	 * @param array<string, mixed> $report
	 *   The report being built; updated in place.
	 *
	 * @return string
	 *   The statement after the rewrite.
	 */
	private function rewriteAlter(string $chunk, string $m, array $h, array &$report): string
	{
		$table = self::identOf($chunk, $h[1][1], strlen($h[1][0]));
		$end = strrpos($m, ';');
		$end = $end === false ? strlen($m) : $end;
		$edits = [];

		foreach (self::splitTop($m, $h[0][1] + strlen($h[0][0]), $end) as [$from, $to]) {
			if (preg_match('/\G\s*ADD\b\s*(COLUMN\b\s*)?/i', $m, $a, 0, $from) === 1) {
				$at = $from + strlen($a[0]);
				if (!isset($a[1]) && preg_match('/\G\(/', $m, $p, 0, $at) === 1) {
					$close = self::matchParen($m, $at);
					if ($close === null) {
						$report['unparsed'][] = [
							'statement' => self::excerpt($chunk),
							'reason' => 'unbalanced parentheses',
						];
						continue;
					}
					foreach (self::splitTop($m, $at + 1, $close) as [$f, $t]) {
						if (!self::isTableItem($m, $f)) {
							$this->columnItem($chunk, $m, $f, $t, $table, [], $edits, $report);
						}
					}
					continue;
				}
				if (!self::isTableItem($m, $at)) {
					$this->columnItem($chunk, $m, $at, $to, $table, [], $edits, $report);
				}
				continue;
			}

			if (preg_match('/\G\s*MODIFY\b\s*(COLUMN\b\s*)?/i', $m, $a, 0, $from) === 1) {
				$at = $from + strlen($a[0]);
				$this->columnItem($chunk, $m, $at, $to, $table, [], $edits, $report);
				continue;
			}

			if (
				preg_match(
					'/\G\s*CHANGE\b\s*(COLUMN\b\s*)?(`[^`]*`|\w+)\s*/i',
					$m,
					$a,
					0,
					$from,
				) === 1
			) {
				$newAt = $from + strlen($a[0]);
				if (preg_match('/\G(`[^`]*`|\w+)/', $m, $n, 0, $newAt) !== 1) {
					continue;
				}
				$newName = self::identOf($chunk, $newAt, strlen($n[1]));
				$this->columnItem(
					$chunk,
					$m,
					$newAt + strlen($n[0]),
					$to,
					$table,
					[],
					$edits,
					$report,
					false,
					$newName,
				);
			}
		}

		return self::applyEdits($chunk, $edits);
	}

	/**
	 * Reads one column definition and records the DEFAULT it needs, if any.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param string $m
	 *   The statement with literals and comments masked.
	 * @param int $from
	 *   Offset of the column name, or of the type when $nameInItem is false.
	 * @param int $to
	 *   Offset just past the end of the definition.
	 * @param string $table
	 *   The table the column belongs to.
	 * @param list<string> $primary
	 *   Names of the columns in a table-level PRIMARY KEY.
	 * @param list<array{0: int, 1: string}> $edits
	 *   Insertions to make, as an offset and the text to insert; updated in place.
	 * @param array<string, mixed> $report
	 *   The report being built; updated in place.
	 * @param bool $nameInItem
	 *   Whether the column name starts the item at $from.
	 * @param string $name
	 *   The column name, when it is not read from the item.
	 */
	private function columnItem(
		string $chunk,
		string $m,
		int $from,
		int $to,
		string $table,
		array $primary,
		array &$edits,
		array &$report,
		bool $nameInItem = true,
		string $name = '',
	): void {
		$pos = $from;
		if ($nameInItem) {
			if (preg_match('/\G\s*(`[^`]*`|\w+)/', $m, $n, 0, $from) !== 1) {
				$report['unparsed'][] = [
					'statement' => self::excerpt($chunk),
					'reason' => 'column without a name',
				];

				return;
			}
			$name = self::identOf($chunk, $from + strlen($n[0]) - strlen($n[1]), strlen($n[1]));
			$pos = $from + strlen($n[0]);
		}

		if (preg_match('/\G\s*([A-Za-z]+)/', $m, $t, 0, $pos) !== 1) {
			$report['unparsed'][] = [
				'statement' => self::excerpt($chunk),
				'reason' => "column {$name} has no type",
			];

			return;
		}

		$type = strtoupper($t[1]);
		$pos += strlen($t[0]);
		$args = null;
		if (preg_match('/\G\s*\(/', $m, $p, 0, $pos) === 1) {
			$open = strpos($m, '(', $pos);
			$close = self::matchParen($m, $open);
			if ($close === null) {
				$report['unparsed'][] = [
					'statement' => self::excerpt($chunk),
					'reason' => "column {$name} has unbalanced type arguments",
				];

				return;
			}
			$args = substr($chunk, $open, $close - $open + 1);
			$pos = $close + 1;
		}
		while (preg_match(self::TYPE_MODIFIER, $m, $mod, 0, $pos) === 1) {
			$pos += strlen($mod[0]);
		}

		$attributes = substr($m, $pos, $to - $pos);
		if (
			preg_match('/\bNOT\s+NULL\b/i', $attributes) !== 1 ||
			preg_match('/\bDEFAULT\b/i', $attributes) === 1
		) {
			return;
		}

		$isPrimary =
			in_array($name, $primary, true) || preg_match('/\bPRIMARY\b/i', $attributes) === 1;
		$generated = preg_match('/\b(?:GENERATED|VIRTUAL|STORED)\b|\bAS\s*\(/i', $attributes) === 1;
		$value = null;
		$skip = null;

		if (preg_match('/\bAUTO_INCREMENT\b/i', $attributes) === 1) {
			$skip = 'auto_increment';
		} elseif ($isPrimary) {
			$skip = 'primary key';
		} elseif ($generated) {
			$skip = 'generated column';
		} elseif (in_array($type, self::TEXT_TYPES, true)) {
			$value = "('')";
		} elseif (in_array($type, self::NO_DEFAULT_TYPES, true)) {
			$skip = "{$type} (no empty value)";
		} elseif ($type === 'ENUM') {
			$value = self::firstEnumValue($args);
			$skip = $value === null ? 'ENUM without a readable first value' : null;
		} elseif (in_array($type, self::NUMBER_TYPES, true)) {
			$value = '0';
		} elseif (in_array($type, self::STRING_TYPES, true)) {
			$value = "''";
		} elseif (isset(self::DATE_TYPES[$type])) {
			$value = self::DATE_TYPES[$type];
		} else {
			$skip = "unknown type {$type}";
		}

		if ($skip !== null) {
			$report['skipped'][] = ['table' => $table, 'column' => $name, 'reason' => $skip];

			return;
		}

		$edits[] = [$pos, " DEFAULT {$value}"];
		$report['defaults'][] = ['table' => $table, 'column' => $name, 'default' => $value];
	}

	/**
	 * Returns the first quoted value of an ENUM list, as written.
	 *
	 * @param string|null $args
	 *   The parenthesised value list, with its quotes, or null when the type had none.
	 *
	 * @return string|null
	 *   The first value as a SQL literal, or null when there is none.
	 */
	private static function firstEnumValue(?string $args): ?string
	{
		if ($args === null) {
			return null;
		}
		$found = preg_match("/^\(\s*('(?:[^'\\\\]|\\\\.|'')*')/s", $args, $e);

		return $found === 1 ? $e[1] : null;
	}

	/**
	 * Replaces the inside of literals and the text of comments with filler of the same length.
	 *
	 * Offsets in the mask are offsets in the SQL.
	 *
	 * @param string $sql
	 *   The SQL as written.
	 *
	 * @return string|null
	 *   The mask, or null when a literal or comment never ends.
	 */
	private static function mask(string $sql): ?string
	{
		$len = strlen($sql);
		$out = $sql;
		$i = 0;
		while ($i < $len) {
			$c = $sql[$i];
			if ($c === "'" || $c === '"' || $c === '`') {
				$j = $i + 1;
				while (true) {
					if ($j >= $len) {
						return null;
					}
					if ($c !== '`' && $sql[$j] === '\\') {
						$j += 2;
						continue;
					}
					if ($sql[$j] === $c) {
						if ($c !== '`' && $j + 1 < $len && $sql[$j + 1] === $c) {
							$j += 2;
							continue;
						}
						break;
					}
					$j++;
				}
				for ($k = $i + 1; $k < $j; $k++) {
					$out[$k] = '_';
				}
				$i = $j + 1;
				continue;
			}

			$comment =
				$c === '#' ||
				($c === '-' &&
					substr($sql, $i, 2) === '--' &&
					($i + 2 >= $len || strpbrk($sql[$i + 2], " \t\r\n") !== false));
			if ($comment) {
				$nl = strpos($sql, "\n", $i);
				$end = $nl === false ? $len : $nl;
				for ($k = $i; $k < $end; $k++) {
					$out[$k] = ' ';
				}
				$i = $end;
				continue;
			}

			if ($c === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
				$close = strpos($sql, '*/', $i + 2);
				if ($close === false) {
					return null;
				}
				for ($k = $i; $k < $close + 2; $k++) {
					$out[$k] = ' ';
				}
				$i = $close + 2;
				continue;
			}

			$i++;
		}

		return $out;
	}

	/**
	 * Finds the end of each statement, which is the offset just past its terminator.
	 *
	 * @param string $mask
	 *   The masked SQL.
	 *
	 * @return list<int>
	 *   The end offsets, with the end of any text after the last terminator.
	 */
	private static function statementEnds(string $mask): array
	{
		$ends = [];
		$pos = 0;
		while (($semi = strpos($mask, ';', $pos)) !== false) {
			$ends[] = $semi + 1;
			$pos = $semi + 1;
		}
		if ($pos < strlen($mask)) {
			$ends[] = strlen($mask);
		}

		return $ends;
	}

	/**
	 * Finds the parenthesis that closes the one at an offset.
	 *
	 * @param string $m
	 *   The masked statement.
	 * @param int $open
	 *   Offset of the opening parenthesis.
	 *
	 * @return int|null
	 *   Offset of the closing parenthesis, or null when it never closes.
	 */
	private static function matchParen(string $m, int $open): ?int
	{
		$depth = 0;
		$len = strlen($m);
		for ($i = $open; $i < $len; $i++) {
			if ($m[$i] === '(') {
				$depth++;
			} elseif ($m[$i] === ')') {
				$depth--;
				if ($depth === 0) {
					return $i;
				}
			}
		}

		return null;
	}

	/**
	 * Splits a span of the mask at the commas that sit outside parentheses.
	 *
	 * @param string $m
	 *   The masked statement.
	 * @param int $from
	 *   Offset where the span starts.
	 * @param int $to
	 *   Offset where the span ends.
	 *
	 * @return list<array{0: int, 1: int}>
	 *   The start and end offset of each item.
	 */
	private static function splitTop(string $m, int $from, int $to): array
	{
		$items = [];
		$depth = 0;
		$start = $from;
		for ($i = $from; $i < $to; $i++) {
			if ($m[$i] === '(') {
				$depth++;
			} elseif ($m[$i] === ')') {
				$depth--;
			} elseif ($m[$i] === ',' && $depth === 0) {
				$items[] = [$start, $i];
				$start = $i + 1;
			}
		}
		if (trim(substr($m, $start, $to - $start)) !== '') {
			$items[] = [$start, $to];
		}

		return $items;
	}

	/**
	 * Tells a table-level item (KEY, PRIMARY KEY, CONSTRAINT and so on) from a column.
	 *
	 * @param string $m
	 *   The masked statement.
	 * @param int $from
	 *   Offset where the item starts.
	 *
	 * @return bool
	 *   True when the item is a table-level index or constraint.
	 */
	private static function isTableItem(string $m, int $from): bool
	{
		if (preg_match('/\G\s*(`[^`]*`|\w+)/', $m, $w, 0, $from) !== 1) {
			return false;
		}

		return $w[1][0] !== '`' && in_array(strtoupper($w[1]), self::TABLE_ITEM_WORDS, true);
	}

	/**
	 * Returns the backquoted names between two offsets.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param int $from
	 *   Offset where the span starts.
	 * @param int $to
	 *   Offset where the span ends.
	 *
	 * @return list<string>
	 *   The names, without their backquotes.
	 */
	private static function backtickedNames(string $chunk, int $from, int $to): array
	{
		preg_match_all('/`([^`]*)`/', substr($chunk, $from, $to - $from), $names);

		return $names[1];
	}

	/**
	 * Returns an identifier with its backquotes removed.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param int $offset
	 *   Offset of the identifier.
	 * @param int $length
	 *   Length of the identifier, backquotes included.
	 *
	 * @return string
	 *   The identifier.
	 */
	private static function identOf(string $chunk, int $offset, int $length): string
	{
		return trim(substr($chunk, $offset, $length), '`');
	}

	/**
	 * Applies the insertions from the last offset backwards, so earlier offsets stay valid.
	 *
	 * @param string $chunk
	 *   The statement as written.
	 * @param list<array{0: int, 1: string}> $edits
	 *   The insertions, as an offset and the text to insert.
	 *
	 * @return string
	 *   The statement with the insertions made.
	 */
	private static function applyEdits(string $chunk, array $edits): string
	{
		usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
		foreach ($edits as [$pos, $text]) {
			$chunk = substr($chunk, 0, $pos) . $text . substr($chunk, $pos);
		}

		return $chunk;
	}

	/**
	 * Returns the start of a statement on one line, for the report.
	 *
	 * @param string $statement
	 *   The statement as written.
	 *
	 * @return string
	 *   Up to 120 characters, with runs of whitespace collapsed.
	 */
	private static function excerpt(string $statement): string
	{
		return substr(trim(preg_replace('/\s+/', ' ', $statement) ?? ''), 0, 120);
	}
}
