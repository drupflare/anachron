<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Compat;

use Drupflare\Anachron\Drupal\Compat\Unicode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnicodeTest extends TestCase
{
	/**
	 * @return array<string, array{int, string}>
	 */
	public static function lengths(): array
	{
		return [
			'ascii' => [3, 'abc'],
			'multibyte' => [5, 'héllo'],
		];
	}

	#[DataProvider('lengths')]
	public function testStrlenCountsCharacters(int $expected, string $text): void
	{
		$this->assertSame($expected, Unicode::strlen($text));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function upper(): array
	{
		return [
			'ascii' => ['ABC', 'abc'],
			'multibyte' => ['ÀÉ', 'àé'],
		];
	}

	#[DataProvider('upper')]
	public function testStrtoupper(string $expected, string $text): void
	{
		$this->assertSame($expected, Unicode::strtoupper($text));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function lower(): array
	{
		return [
			'ascii' => ['abc', 'ABC'],
			'multibyte' => ['àé', 'ÀÉ'],
		];
	}

	#[DataProvider('lower')]
	public function testStrtolower(string $expected, string $text): void
	{
		$this->assertSame($expected, Unicode::strtolower($text));
	}

	/**
	 * @return array<string, array{string, string, int, ?int}>
	 */
	public static function slices(): array
	{
		return [
			'ascii with length' => ['bc', 'abcd', 1, 2],
			'multibyte to end' => ['éllo', 'héllo', 1, null],
		];
	}

	#[DataProvider('slices')]
	public function testSubstrCountsCharacters(
		string $expected,
		string $text,
		int $start,
		?int $length,
	): void {
		$this->assertSame($expected, Unicode::substr($text, $start, $length));
	}

	public function testCoreMethodsAreInherited(): void
	{
		$this->assertSame('abc', Unicode::truncate('abcdef', 3));
		$this->assertSame('Élan', Unicode::ucfirst('élan'));
	}
}
