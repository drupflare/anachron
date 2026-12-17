<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyYamlRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class LegacyYamlRewriterTest extends TestCase
{
	/**
	 * @return array<string, array{string, string, list<array{line: int, reason: string}>, ?array}>
	 */
	public static function cases(): array
	{
		return [
			'ubercart shape' => [
				"zones:\n  AI: Aisen\n  MA: Maule\n  RM: Metropolitana\n  MA: Magallanes\n",
				"zones:\n  AI: Aisen\n  RM: Metropolitana\n  MA: Magallanes\n",
				[],
				[['zones' => ['AI' => 'Aisen', 'RM' => 'Metropolitana', 'MA' => 'Magallanes']]],
			],
			'three duplicates' => [
				"a: 1\nb: x\na: 2\nc: y\na: 3\n",
				"b: x\nc: y\na: 3\n",
				[],
				[['b' => 'x', 'c' => 'y', 'a' => 3]],
			],
			'nested block under the first' => [
				"top:\n  MA:\n    code: 1\n    name: Maule\n  MA: Magallanes\n",
				"top:\n  MA: Magallanes\n",
				[],
				[['top' => ['MA' => 'Magallanes']]],
			],
			'block scalar under the first' => [
				"MA: |\n  first line\n  second line\nMA: Magallanes\n",
				"MA: Magallanes\n",
				[],
				[['MA' => 'Magallanes']],
			],
			'quoted and unquoted spellings' => [
				"'MA': a\n\"MA\": b\nMA: c\n",
				"MA: c\n",
				[],
				[['MA' => 'c']],
			],
			'same key at different depths' => [
				"MA: top\nparent:\n  MA: nested\n",
				"MA: top\nparent:\n  MA: nested\n",
				[],
				[['MA' => 'top', 'parent' => ['MA' => 'nested']]],
			],
			'same key in two sibling parents' => [
				"one:\n  MA: a\ntwo:\n  MA: b\n",
				"one:\n  MA: a\ntwo:\n  MA: b\n",
				[],
				[['one' => ['MA' => 'a'], 'two' => ['MA' => 'b']]],
			],
			'same key in two sequence items' => [
				"items:\n  - MA: a\n  - MA: b\n",
				"items:\n  - MA: a\n  - MA: b\n",
				[],
				[['items' => [['MA' => 'a'], ['MA' => 'b']]]],
			],
			'comments and blank lines between' => [
				"MA: Maule\n\n# note about Magallanes\nMA: Magallanes\n",
				"\n# note about Magallanes\nMA: Magallanes\n",
				[],
				[['MA' => 'Magallanes']],
			],
			'flow mapping duplicate is refused' => [
				"zones: {MA: Maule, MA: Magallanes}\n",
				"zones: {MA: Maule, MA: Magallanes}\n",
				[['line' => 1, 'reason' => 'duplicate key "MA" in a flow mapping']],
				null,
			],
			'no duplicate is unchanged' => [
				"name: Chile\nzones:\n  AI: Aisen\n  RM: Metropolitana\n",
				"name: Chile\nzones:\n  AI: Aisen\n  RM: Metropolitana\n",
				[],
				[['name' => 'Chile', 'zones' => ['AI' => 'Aisen', 'RM' => 'Metropolitana']]],
			],
			'two documents reset the keys' => [
				"---\nMA: a\nMA: b\n---\nMA: c\nMA: d\n",
				"---\nMA: b\n---\nMA: d\n",
				[],
				[['MA' => 'b'], ['MA' => 'd']],
			],
			'windows line endings' => [
				"MA: a\r\nMA: b\r\nkeep: c\r\n",
				"MA: b\r\nkeep: c\r\n",
				[],
				[['MA' => 'b', 'keep' => 'c']],
			],
			'repeat that opens a sequence item' => [
				"top:\n  - a: 1\n    a: 2\n  - a: 3\n",
				"top:\n  - a: 1\n    a: 2\n  - a: 3\n",
				[['line' => 2, 'reason' => 'duplicate key "a" opens a sequence item']],
				null,
			],
			'tab indentation refuses the duplicate' => [
				"a:\n\tb: 1\na: 2\n",
				"a:\n\tb: 1\na: 2\n",
				[['line' => 1, 'reason' => 'duplicate key "a" in a document with tab indentation']],
				null,
			],
		];
	}

	/**
	 * @param array<int, array{line: int, reason: string}> $refused
	 */
	#[DataProvider('cases')]
	public function testRewriteLeavesTheRecordedSource(
		string $yaml,
		string $code,
		array $refused,
		?array $docs,
	): void {
		$found = [];
		$out = (new LegacyYamlRewriter())->rewrite($yaml, $found);

		$this->assertSame($code, $out);
		$this->assertSame($refused, $found);
	}

	/**
	 * @param array<int, mixed>|null $docs
	 */
	#[DataProvider('cases')]
	public function testRewrittenSourceParsesWithTheLastValueKept(
		string $yaml,
		string $code,
		array $refused,
		?array $docs,
	): void {
		if ($docs === null) {
			$this->markTestSkipped('the refused source stays as written');
		}
		$parts = preg_split('/^---\r?\n/m', $code, -1, PREG_SPLIT_NO_EMPTY) ?: [];

		$parsed = array_map(static fn(string $part): mixed => Yaml::parse($part), $parts);

		$this->assertSame($docs, $parsed);
	}

	public function testSymfonyRejectsTheUbercartShapeAsWritten(): void
	{
		$this->expectException(ParseException::class);
		$this->expectExceptionMessage('Duplicate key "MA"');

		Yaml::parse("zones:\n  AI: Aisen\n  MA: Maule\n  RM: Metropolitana\n  MA: Magallanes\n");
	}
}
