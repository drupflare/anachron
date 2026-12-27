<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuntimeFunctionTest extends TestCase
{
	/**
	 * The body a gettext reader builds, with the expression as it parenthesizes a header's rule.
	 */
	private static function pluralBody(string $expression, int $forms): string
	{
		return "
			\$index = (int)($expression);
			return (\$index < $forms)? \$index : $forms - 1;";
	}

	/**
	 * @return array<string, array{string, int, array<int, int>}>
	 */
	public static function plurals(): array
	{
		return [
			'english' => ['$n != 1', 2, [0 => 1, 1 => 0, 2 => 1]],
			'french' => ['($n > 1)', 2, [0 => 0, 1 => 0, 2 => 1]],
			'japanese' => ['0', 1, [0 => 0, 1 => 0, 7 => 0]],
			'russian' => [
				'($n%10==1 && $n%100!=11 ? (0) : ($n%10>=2 && $n%10<=4 && ($n%100<10 || $n%100>=20) ? (1) : (2)))',
				3,
				[1 => 0, 2 => 1, 5 => 2, 11 => 2, 21 => 0, 22 => 1, 111 => 2],
			],
			'arabic' => [
				'$n==0 ? (0) : ($n==1 ? (1) : ($n==2 ? (2) : ($n%100>=3 && $n%100<=10 ? (3) : ($n%100>=11 ? (4) : (5)))))',
				6,
				[0 => 0, 1 => 1, 2 => 2, 3 => 3, 11 => 4, 100 => 5],
			],
			'an index past the forms' => ['$n + 5', 2, [0 => 1]],
		];
	}

	/**
	 * @param array<int, int> $expected
	 */
	#[DataProvider('plurals')]
	public function testAPluralRuleRunsWithoutEval(
		string $expression,
		int $forms,
		array $expected,
	): void {
		$rule = legacy_create_function('$n', self::pluralBody($expression, $forms));

		foreach ($expected as $count => $index) {
			self::assertSame($index, $rule($count), "count $count");
		}
	}

	public function testALiteralIsPutInFrontOfTheArgument(): void
	{
		$prefix = "#. it's a \\ test ";
		$join = legacy_create_function('$x', 'return ' . var_export($prefix, true) . '.$x;');

		self::assertSame($prefix . 'line', $join('line'));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function refused(): array
	{
		return [
			'another body' => ['$a', 'return system($a);'],
			'a call inside a plural rule' => ['$n', self::pluralBody('system("id")', 2)],
			'a variable other than n' => ['$n', self::pluralBody('$m != 1', 2)],
			'an unfinished rule' => ['$n', self::pluralBody('($n != 1', 2)],
			'a rule longer than any header' => ['$n', self::pluralBody(str_repeat('(', 2000), 2)],
			'an interpolating literal' => ['$x', 'return "a$b".$x;'],
		];
	}

	#[DataProvider('refused')]
	public function testOtherCodeIsAnError(string $args, string $code): void
	{
		$this->expectException(Error::class);

		legacy_create_function($args, $code);
	}
}
