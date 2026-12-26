<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupflare\Anachron\Tests\Drupal\Utils\TestExtensionInstallStorage;
use Drupflare\Anachron\Tests\Drupal\Utils\TestModuleExtensionList;
use Drupflare\Anachron\Tests\Drupal\Utils\TestModuleHandler;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Reference;

abstract class IntegrationTestCase extends KernelTestBase
{
	/**
	 * @return string[]
	 */
	protected static function getTestModules(): array
	{
		return [];
	}

	protected function setUp(): void
	{
		parent::setUp();
		// core 11.5 keeps the text_with_summary schema in a module of that name
		if (
			\Drupal::moduleHandler()->moduleExists('text') &&
			\Drupal::service('extension.list.module')->exists('text_with_summary')
		) {
			$this->enableModules(['text_with_summary']);
		}
	}

	public function register(ContainerBuilder $container): void
	{
		parent::register($container);
		/** @var array<string, array{type: string, pathname: string, filename: string}> $modules */
		$modules = $container->getParameter('container.modules');
		foreach (static::getTestModules() as $module) {
			$modules[$module] = [
				'type' => 'module',
				'pathname' => "../../tests/fixtures/retrofit/$module/$module.info.yml",
				'filename' => "$module.module",
			];
		}
		$container->setParameter('container.modules', $modules);

		$container->setDefinition(
			TestModuleExtensionList::class,
			(new ChildDefinition('extension.list.module'))->setDecoratedService(
				'extension.list.module',
			),
		);

		$container
			->register('test_module_handler', TestModuleHandler::class)
			->setDecoratedService('module_handler')
			->addArgument(new Reference('test_module_handler.inner'));

		$container->setDefinition(
			TestExtensionInstallStorage::class,
			(new ChildDefinition('config.storage.schema'))->setDecoratedService(
				'config.storage.schema',
			),
		);
	}
}
