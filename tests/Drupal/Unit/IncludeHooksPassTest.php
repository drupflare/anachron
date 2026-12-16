<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\IncludeHooksPass;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class IncludeHooksPassTest extends TestCase
{
	private function container(): ContainerBuilder
	{
		$container = new ContainerBuilder();
		$container->setParameter('app.root', dirname(__DIR__, 2) . '/fixtures/retrofit');
		$container->setParameter('container.modules', [
			'include_hooks_example' => [
				'type' => 'module',
				'pathname' => 'include_hooks_example/include_hooks_example.info.yml',
				'filename' => 'include_hooks_example.module',
			],
			'node' => [
				'type' => 'module',
				'pathname' => 'core/modules/node/node.info.yml',
				'filename' => 'node.module',
			],
		]);
		$container->setDefinition(
			LegacyAlterModuleHandler::class,
			new Definition(LegacyAlterModuleHandler::class),
		);
		return $container;
	}

	public function testTheScanOfNonCoreModulesIsPassedToTheHandler(): void
	{
		$container = $this->container();

		(new IncludeHooksPass())->process($container);

		$calls = $container->getDefinition(LegacyAlterModuleHandler::class)->getMethodCalls();
		self::assertCount(1, $calls);
		self::assertSame('setIncludeHooks', $calls[0][0]);
		self::assertArrayHasKey('views_probe', $calls[0][1][0]);
	}

	public function testNothingHappensWithoutTheHandlerDefinition(): void
	{
		$container = new ContainerBuilder();

		(new IncludeHooksPass())->process($container);

		self::assertFalse($container->hasDefinition(LegacyAlterModuleHandler::class));
	}
}
