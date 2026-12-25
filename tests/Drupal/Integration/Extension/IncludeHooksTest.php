<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use Drupflare\Anachron\Tests\Drupal\Utils\TestModuleHandler;

final class IncludeHooksTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['include_hooks_example', 'include_hooks_entity'];
	}

	public function testARootCopyAndASubdirectoryCopyOfOneFunctionDoNotRedeclare(): void
	{
		self::assertSame(['file' => 'views'], module_invoke_all('views_data'));
	}

	public function testAHookInAGroupIncludeFileIsInvoked(): void
	{
		self::assertSame(['file' => 'views.inc'], module_invoke_all('views_probe'));
	}

	public function testAHookInAPlainIncludeFileIsInvoked(): void
	{
		self::assertSame(['file' => 'inc'], module_invoke_all('plain_probe'));
	}

	public function testAHookInTheModuleFileStillRuns(): void
	{
		self::assertSame(['file' => 'module'], module_invoke_all('include_probe'));
	}

	public function testTheCompilerPassGaveTheHandlerTheScan(): void
	{
		$wrapper = new \ReflectionProperty(TestModuleHandler::class, 'inner');
		$handler = $wrapper->getValue(\Drupal::service('module_handler'));
		self::assertInstanceOf(LegacyAlterModuleHandler::class, $handler);

		$index = (new \ReflectionProperty($handler, 'includeHooks'))->getValue($handler);

		self::assertArrayHasKey('views_probe', $index);
		self::assertSame(
			'include_hooks_example',
			$index['views_probe']['include_hooks_example_views_probe']['module'],
		);
	}
}
