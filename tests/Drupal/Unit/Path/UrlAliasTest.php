<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Path;

use Drupflare\Anachron\Drupal\Path\UrlAlias;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlAliasTest extends TestCase
{
	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function queries(): array
	{
		return [
			'no alias' => [
				'FROM {url_alias} WHERE source = :s',
				') AS url_alias WHERE source = :s',
			],
			'bare alias' => ['FROM {url_alias} ua WHERE ua.pid = 1', ') AS ua WHERE ua.pid = 1'],
			'as alias' => ['FROM {url_alias} AS ua', ') AS ua'],
			'join' => ['LEFT JOIN {url_alias} ua ON ua.pid = n.nid', ') AS ua ON ua.pid = n.nid'],
			'ends the query' => ['SELECT COUNT(*) FROM {url_alias}', ') AS url_alias'],
			'before order' => ['FROM {url_alias} ORDER BY pid', ') AS url_alias ORDER BY pid'],
		];
	}

	#[DataProvider('queries')]
	public function testTheTableBecomesASubqueryThatKeepsItsAlias(
		string $query,
		string $expected,
	): void {
		$rewritten = UrlAlias::rewrite($query);

		self::assertStringContainsString($expected, $rewritten);
		self::assertStringNotContainsString('{url_alias}', $rewritten);
		self::assertStringContainsString('{path_alias}', $rewritten);
	}

	public function testAQueryThatNamesAnotherTableIsLeftAlone(): void
	{
		$query = 'SELECT * FROM {node} WHERE nid = 1';

		self::assertSame($query, UrlAlias::rewrite($query));
	}
}
