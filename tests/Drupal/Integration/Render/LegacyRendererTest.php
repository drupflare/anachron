<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Render;

use Drupal\Core\Security\UntrustedCallbackException;
use Drupflare\Anachron\Drupal\Render\LegacyRenderer;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyRendererTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'filter'];

	protected static function getTestModules(): array
	{
		return ['element_info_example', 'deferred_include_example'];
	}

	public function testTheRendererIsTheLegacyOne(): void
	{
		self::assertInstanceOf(LegacyRenderer::class, \Drupal::service('renderer'));
	}

	public function testAProceduralPreRenderOfADeliveredModuleRuns(): void
	{
		$build = ['#pre_render' => ['element_info_example_pre_render']];

		self::assertStringContainsString(
			'from a procedural callback',
			(string) \Drupal::service('renderer')->renderInIsolation($build),
		);
	}

	public function testACallbackDefinedByTheAlterIncludeRunsWhenTheAlterWasCached(): void
	{
		self::assertFalse(function_exists('deferred_include_example_pre_render'));
		$build = ['#pre_render' => ['deferred_include_example_pre_render']];

		self::assertStringContainsString(
			'from a deferred include',
			(string) \Drupal::service('renderer')->renderInIsolation($build),
		);
	}

	public function testAnInternalFunctionIsStillRefused(): void
	{
		$build = ['#markup' => 'x', '#post_render' => ['strtoupper']];

		$this->expectException(UntrustedCallbackException::class);
		\Drupal::service('renderer')->renderInIsolation($build);
	}

	public function testACoreFunctionIsStillRefused(): void
	{
		$build = ['#markup' => 'x', '#pre_render' => ['_drupal_exception_handler']];

		$this->expectException(UntrustedCallbackException::class);
		\Drupal::service('renderer')->renderInIsolation($build);
	}
}
