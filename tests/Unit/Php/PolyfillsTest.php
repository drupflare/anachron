<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;
use Stringable;

final class PolyfillsTest extends TestCase
{
	public function testEachWalksAnArrayAndAdvancesThePointer(): void
	{
		$data = ['a' => 1, 'b' => 2];
		$seen = [];
		while (($pair = each($data)) !== false) {
			$seen[] = [$pair['key'], $pair['value'], $pair[0], $pair[1]];
		}
		$this->assertSame([['a', 1, 'a', 1], ['b', 2, 'b', 2]], $seen);
	}

	public function testEachReturnsFalseOnAnEmptyArray(): void
	{
		$data = [];
		$this->assertFalse(each($data));
	}

	public function testEachKeepsFalsyValuesAndKeyZero(): void
	{
		$data = [0 => 0];
		$pair = each($data);
		$this->assertSame([1 => 0, 'value' => 0, 0 => 0, 'key' => 0], $pair);
		$this->assertFalse(each($data));
	}

	public function testMagicQuotesReadAsDisabled(): void
	{
		$this->assertFalse(get_magic_quotes_gpc());
		$this->assertFalse(get_magic_quotes_runtime());
	}

	public function testSettingRuntimeMagicQuotesSucceedsOnlyWhenDisabling(): void
	{
		$this->assertTrue(set_magic_quotes_runtime(false));
		$this->assertTrue(set_magic_quotes_runtime(0));
		$this->assertFalse(set_magic_quotes_runtime(true));
		$this->assertFalse(set_magic_quotes_runtime(1));
	}

	public function testLegacyCountReturnsZeroForNullAndOneForAScalarWithAWarning(): void
	{
		[$null, $warned] = $this->capture(fn() => legacy_count(null));
		$this->assertSame(0, $null);
		$this->assertCount(1, $warned);

		[$scalar, $warned] = $this->capture(fn() => legacy_count(5));
		$this->assertSame(1, $scalar);
		$this->assertCount(1, $warned);
	}

	public function testLegacyCountIsQuietForArraysAndCountables(): void
	{
		[$array, $warned] = $this->capture(fn() => legacy_count(['a', 'b']));
		$this->assertSame(2, $array);
		$this->assertSame([], $warned);

		[$countable, $warned] = $this->capture(fn() => legacy_count(new \ArrayObject([1, 2, 3])));
		$this->assertSame(3, $countable);
		$this->assertSame([], $warned);
	}

	public function testLegacyInArrayAndArrayKeysReturnNullForANonArrayWithAWarning(): void
	{
		[$found, $warned] = $this->capture(fn() => legacy_in_array('a', false));
		$this->assertNull($found);
		$this->assertCount(1, $warned);

		[$keys, $warned] = $this->capture(fn() => legacy_array_keys(null));
		$this->assertNull($keys);
		$this->assertCount(1, $warned);

		[$values, $warned] = $this->capture(fn() => legacy_array_values(false));
		$this->assertNull($values);
		$this->assertCount(1, $warned);
	}

	public function testLegacyArrayMergeNullsOnAnyNonArrayAndMergesOtherwise(): void
	{
		[$merged, $warned] = $this->capture(fn() => legacy_array_merge(['a'], ['b']));
		$this->assertSame(['a', 'b'], $merged);
		$this->assertSame([], $warned);

		[$none, $warned] = $this->capture(fn() => legacy_array_merge(['a'], false));
		$this->assertNull($none);
		$this->assertCount(1, $warned);
	}

	public function testLegacyImplodeAcceptsTheOldArgumentOrder(): void
	{
		$this->assertSame('a,b', legacy_implode(['a', 'b'], ','));
		$this->assertSame('a,b', legacy_implode(',', ['a', 'b']));
		$this->assertSame('ab', legacy_implode(['a', 'b']));
	}

	public function testLegacyArrayKeyExistsReadsAnObjectsPropertiesAsPhp7Did(): void
	{
		$object = new \stdClass();
		$object->name = 'x';

		[$found, $warned] = $this->capture(fn() => legacy_array_key_exists('name', $object));
		$this->assertTrue($found);
		$this->assertSame([], $warned);

		$this->assertFalse(legacy_array_key_exists('missing', $object));
	}

	public function testLegacyStreamFunctionsReturnNullForANonStreamWithAWarning(): void
	{
		[$row, $warned] = $this->capture(fn() => legacy_fgetcsv(false));
		$this->assertNull($row);
		$this->assertCount(1, $warned);

		[$closed, $warned] = $this->capture(fn() => legacy_fclose(null));
		$this->assertNull($closed);
		$this->assertCount(1, $warned);
	}

	public function testLegacyStreamFunctionsPassARealStreamThrough(): void
	{
		$stream = fopen('php://memory', 'w+');
		$this->assertSame(5, legacy_fwrite($stream, 'hello'));
		rewind($stream);
		$this->assertSame('hello', legacy_fread($stream, 5));
		$this->assertTrue(legacy_fclose($stream));
	}

	public function testLegacyPositionalDropsStringKeysAsPhp7Did(): void
	{
		$this->assertSame([1, 2], legacy_positional(['b' => 1, 'a' => 2]));
		$this->assertSame([1, 2], legacy_positional([1, 2]));
	}

	/**
	 * Every helper of the null-array family, with the arguments that put a null where PHP 8 refuses it.
	 *
	 * @return array<string, array{string, array<int, mixed>}>
	 */
	public static function nullArrayCalls(): array
	{
		$callback = static fn(mixed $value): mixed => $value;
		return [
			'array_filter' => ['legacy_array_filter', [null]],
			'array_map' => ['legacy_array_map', [$callback, null]],
			'array_reduce' => ['legacy_array_reduce', [null, $callback]],
			'array_walk' => ['legacy_array_walk', [null, $callback]],
			'array_walk_recursive' => ['legacy_array_walk_recursive', [null, $callback]],
			'array_diff' => ['legacy_array_diff', [null, []]],
			'array_diff_key' => ['legacy_array_diff_key', [null, []]],
			'array_diff_assoc' => ['legacy_array_diff_assoc', [null, []]],
			'array_intersect' => ['legacy_array_intersect', [null, []]],
			'array_intersect_key' => ['legacy_array_intersect_key', [null, []]],
			'array_unique' => ['legacy_array_unique', [null]],
			'array_slice' => ['legacy_array_slice', [null, 0]],
			'array_splice' => ['legacy_array_splice', [null, 0]],
			'array_reverse' => ['legacy_array_reverse', [null]],
			'array_search' => ['legacy_array_search', [1, null]],
			'array_flip' => ['legacy_array_flip', [null]],
			'array_sum' => ['legacy_array_sum', [null]],
			'array_product' => ['legacy_array_product', [null]],
			'array_pop' => ['legacy_array_pop', [null]],
			'array_shift' => ['legacy_array_shift', [null]],
			'array_push' => ['legacy_array_push', [null, 1]],
			'array_unshift' => ['legacy_array_unshift', [null, 1]],
			'array_column' => ['legacy_array_column', [null, 'a']],
			'array_combine' => ['legacy_array_combine', [null, []]],
			'array_fill_keys' => ['legacy_array_fill_keys', [null, 1]],
			'array_chunk' => ['legacy_array_chunk', [null, 1]],
			'array_key_first' => ['legacy_array_key_first', [null]],
			'array_key_last' => ['legacy_array_key_last', [null]],
			'array_count_values' => ['legacy_array_count_values', [null]],
			'array_pad' => ['legacy_array_pad', [null, 1, 0]],
			'array_rand' => ['legacy_array_rand', [null]],
			'array_replace' => ['legacy_array_replace', [null, []]],
			'array_merge_recursive' => ['legacy_array_merge_recursive', [null]],
			'array_replace_recursive' => ['legacy_array_replace_recursive', [null, []]],
			'array_is_list' => ['legacy_array_is_list', [null]],
			'shuffle' => ['legacy_shuffle', [null]],
			'sort' => ['legacy_sort', [null]],
			'rsort' => ['legacy_rsort', [null]],
			'usort' => ['legacy_usort', [null, $callback]],
			'uasort' => ['legacy_uasort', [null, $callback]],
			'uksort' => ['legacy_uksort', [null, $callback]],
			'asort' => ['legacy_asort', [null]],
			'arsort' => ['legacy_arsort', [null]],
			'ksort' => ['legacy_ksort', [null]],
			'krsort' => ['legacy_krsort', [null]],
			'natsort' => ['legacy_natsort', [null]],
			'natcasesort' => ['legacy_natcasesort', [null]],
			'end' => ['legacy_end', [null]],
			'reset' => ['legacy_reset', [null]],
			'next' => ['legacy_next', [null]],
			'prev' => ['legacy_prev', [null]],
			'current' => ['legacy_current', [null]],
			'key' => ['legacy_key', [null]],
			'max' => ['legacy_max', [null]],
			'min' => ['legacy_min', [null]],
		];
	}

	/**
	 * @param array<int, mixed> $values
	 *   The arguments; a null becomes a reference to one shared variable, so by-reference
	 *   parameters receive a variable as they do in a call.
	 */
	private function callWithNull(string $helper, array $values): array
	{
		$null = null;
		$args = [];
		foreach ($values as $value) {
			if ($value === null) {
				$args[] = &$null;
			} else {
				$args[] = $value;
			}
		}
		return $this->capture(fn() => $helper(...$args));
	}

	#[DataProvider('nullArrayCalls')]
	public function testNullArrayHelpersWarnAndReturnNull(string $helper, array $values): void
	{
		[$result, $warned] = $this->callWithNull($helper, $values);
		$this->assertNull($result);
		$this->assertCount(1, $warned, $helper);
	}

	public function testNullArrayHelpersKeepTheResultsPhpGivesForAnArray(): void
	{
		$this->assertSame([1 => 1, 2 => 2], legacy_array_filter([0, 1, 2]));
		$this->assertSame(['a', 'b'], legacy_array_map(null, ['a', 'b']));
		$this->assertSame([0 => 1, 2 => 2], legacy_array_unique([1, 1, 2]));
		$this->assertSame(['x' => 1], legacy_array_diff(['x' => 1, 'y' => 2], ['y' => 2]));
		$this->assertSame(1, legacy_array_search('b', ['a', 'b']));
		$this->assertSame(2, legacy_array_key_last([1, 2, 3]));
		$this->assertSame(2, legacy_array_sum([1, 1]));
	}

	public function testNullArrayPopReadsTheStackThroughTheReference(): void
	{
		$stack = [1, 2];
		$this->assertSame(2, legacy_array_pop($stack));
		$this->assertSame([1], $stack);
	}

	public function testSizeofCountsLikeCount(): void
	{
		[$zero, $warned] = $this->capture(fn() => legacy_sizeof(null));
		$this->assertSame(0, $zero);
		$this->assertCount(1, $warned);
		$this->assertSame(2, legacy_sizeof([1, 2]));
	}

	public function testNullArraySortsWriteThroughTheReference(): void
	{
		$values = [3, 1, 2];
		$this->assertTrue(legacy_sort($values));
		$this->assertSame([1, 2, 3], $values);

		$pairs = ['b' => 2, 'a' => 1];
		$this->assertTrue(legacy_ksort($pairs));
		$this->assertSame(['a' => 1, 'b' => 2], $pairs);
	}

	public function testMaxAndMinStillTakeScalarsAsNativePhpDoes(): void
	{
		$this->assertSame(5, legacy_max(1, 5));
		$this->assertSame(7, legacy_max([1, 7]));
		$this->assertSame(1, legacy_min(1, 5));
	}

	public function testCurrentAndKeyAcceptAnArrayOrAnObject(): void
	{
		$object = new \stdClass();
		$object->name = 'x';
		$this->assertSame('x', legacy_current($object));
		$this->assertSame(1, legacy_current(['a' => 1]));
		$this->assertSame('a', legacy_key(['a' => 1]));
	}

	/**
	 * Runs a callable and records each user warning it raises.
	 *
	 * @return array{0: mixed, 1: array<int, string>}
	 *   The result, and the message of each warning.
	 */
	private function capture(callable $call): array
	{
		$warned = [];
		set_error_handler(static function (int $number, string $message) use (&$warned): bool {
			if ($number === E_USER_WARNING) {
				$warned[] = $message;
			}
			return true;
		});
		try {
			$result = $call();
		} finally {
			restore_error_handler();
		}
		return [$result, $warned];
	}

	public function testAFailedSearchUsedAsAnOffsetIsZero(): void
	{
		$values = ['a', 'b'];

		self::assertSame(['a'], legacy_array_slice($values, false, 1));
		self::assertSame(['a'], legacy_array_splice($values, false, 1, ['c']));
		self::assertSame(['c', 'b'], $values);
	}

	public function testAHelperCoercesArgumentsAsItsCallerWould(): void
	{
		self::assertSame(['b'], legacy_array_slice(['a', 'b'], 1.0));
		self::assertSame(['a'], legacy_array_slice(['a', 'b'], '0', '1'));
	}

	public function testOnlyMarkupShapedObjectsReadAsStrings(): void
	{
		$markup = new class implements JsonSerializable, Stringable {
			public function __toString(): string
			{
				return 'x';
			}

			public function jsonSerialize(): string
			{
				return 'x';
			}
		};

		self::assertTrue(legacy_is_string($markup));
		self::assertFalse(legacy_is_string(new SimpleXMLElement('<a>x</a>')));
	}

	public function testAnErrorHandlerIsStillGivenTheFiveArgumentsPhpSevenPassed(): void
	{
		$seen = null;
		legacy_set_error_handler(static function ($level, $message, $file, $line, $context) use (
			&$seen,
		) {
			$seen = [$level, $message, $context];
		});
		try {
			trigger_error('probe', E_USER_NOTICE);
		} finally {
			restore_error_handler();
		}

		self::assertSame([E_USER_NOTICE, 'probe', []], $seen);
	}

	public function testAHelperCallsTheProtectedMethodItsCallerCouldCall(): void
	{
		$caller = new class {
			protected static function positive(int $n): bool
			{
				return $n > 0;
			}

			/**
			 * @return array<int, int>
			 */
			public function filtered(): array
			{
				return legacy_array_filter([-1, 2], [$this, 'positive']) ?? [];
			}
		};

		self::assertSame([1 => 2], $caller->filtered());
	}

	public function testAWarningThatPhpSevenRaisedAsANoticeDoesNotReachTheOldHandler(): void
	{
		$calls = 0;
		$previous = set_error_handler(static fn(): bool => true);
		legacy_set_error_handler(static function () use (&$calls): void {
			$calls++;
		});
		try {
			$empty = [];
			$value = @$empty['missing'];
			trigger_error('real', E_USER_WARNING);
		} finally {
			restore_error_handler();
			restore_error_handler();
			set_error_handler($previous);
			restore_error_handler();
		}

		self::assertNull($value);
		self::assertSame(1, $calls);
	}
}
