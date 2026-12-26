<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Theme;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class CoreTemplateTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user'];

	public function testACoreTableKeepsItsTemplateAndADrupalSevenCallRendersThroughIt(): void
	{
		$build = ['#type' => 'table', '#header' => ['Name'], '#rows' => [['b']]];
		$core = (string) \Drupal::service('renderer')->renderInIsolation($build);
		$legacy = theme('table', [
			'header' => ['Name'],
			'rows' => [['b', ['data' => 'c', 'colspan' => 2]]],
		]);

		self::assertStringContainsString('<th>Name</th>', $core);
		self::assertStringContainsString('<th>Name</th>', $legacy);
		self::assertStringContainsString('<td colspan="2">c</td>', $legacy);
	}
}
