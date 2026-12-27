<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Legacy\WordPress;

use PHPUnit\Framework\TestCase;

final class FixturePluginTest extends TestCase
{
	private string $copy = '';

	protected function tearDown(): void
	{
		PluginRunner::remove($this->copy);
		parent::tearDown();
	}

	public function testRewrittenFixtureRunsWithoutDiagnostics(): void
	{
		$rewrite = PluginRunner::rewrite(self::fixture());
		$this->copy = $rewrite['path'];
		$this->assertSame([], $rewrite['report']['refused']);
		$this->assertContains('anachron-wp-legacy.php', $rewrite['report']['changed']);

		$run = PluginRunner::run($this->copy . '/anachron-wp-legacy.php');

		$this->assertSame(0, $run['code'], $run['output']);
		// legacy_count() keeps the warning php 7 raised for count(null)
		$this->assertSame(
			[],
			array_values(
				array_filter(
					PluginRunner::diagnostics($run['output']),
					static fn(string $line): bool => !str_contains(
						$line,
						'count(): Parameter must be',
					),
				),
			),
		);
		$this->assertStringContainsString(
			'body' . "\n" . '<!-- anachron-wp-legacy content -->',
			$run['output'],
		);
		$this->assertStringContainsString(
			'<!-- anachron-wp-legacy footer sum=6 count=0 magic=off -->',
			$run['output'],
		);
		$this->assertStringContainsString('<h1>Anachron WP Legacy</h1>', $run['output']);
	}

	public function testUnrewrittenFixtureFailsOnCurrentPhp(): void
	{
		$run = PluginRunner::run(self::fixture() . '/anachron-wp-legacy.php');

		$this->assertNotSame(0, $run['code']);
		$this->assertStringContainsString('count(): Argument #1', $run['output']);
	}

	private static function fixture(): string
	{
		return PluginRunner::root() . '/tests/fixtures/wordpress/anachron-wp-legacy';
	}
}
