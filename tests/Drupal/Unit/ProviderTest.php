<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Extension\CompatibilityLog;
use Drupflare\Anachron\Drupal\Extension\LegacyModuleExtensionList;
use Drupflare\Anachron\Drupal\Provider;
use Drupflare\Anachron\Drupal\Translation\LegacyTranslationManager;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;

final class ProviderTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/anachron-provider-' . bin2hex(random_bytes(4));
		mkdir("$this->root/modules/custom/ctools", 0777, true);
		file_put_contents("$this->root/modules/custom/ctools/ctools.info.yml", "name: ctools\n");
	}

	protected function tearDown(): void
	{
		unlink("$this->root/modules/custom/ctools/ctools.info.yml");
		rmdir("$this->root/modules/custom/ctools");
		rmdir("$this->root/modules/custom");
		rmdir("$this->root/modules");
		rmdir($this->root);
		BuildModules::reset();
		CompatibilityRecord::listen(null);
		CompatibilityLog::forget();
	}

	public function testTheDeliveredCopyIsPutInTheContainerModuleList(): void
	{
		$container = $this->container();

		(new Provider())->register($container);

		$modules = $container->getParameter('container.modules');
		self::assertSame('modules/custom/ctools/ctools.info.yml', $modules['ctools']['pathname']);
		self::assertSame('core/modules/node/node.info.yml', $modules['node']['pathname']);
		self::assertContains('ctools', BuildModules::names() ?? []);
	}

	public function testTheTranslationAndModuleListServicesGetTheLegacyClasses(): void
	{
		$container = $this->container();
		$provider = new Provider();
		$provider->register($container);

		$provider->alter($container);

		self::assertSame(
			LegacyTranslationManager::class,
			$container->getDefinition('string_translation')->getClass(),
		);
		self::assertSame(
			LegacyModuleExtensionList::class,
			$container->getDefinition('extension.list.module')->getClass(),
		);
	}

	public function testTheUploaderServiceIsAddedOnlyWhereFileIsOnAndCoreHasNone(): void
	{
		$without = $this->container();
		(new Provider())->register($without);
		self::assertFalse($without->has('Drupal\file\Upload\FormFileUploader'));

		$older = $this->container();
		$older->register('file.upload_handler');
		(new Provider())->register($older);
		self::assertTrue($older->has('Drupal\file\Upload\FormFileUploader'));

		$newer = $this->container();
		$newer->register('file.upload_handler');
		$newer->register('Drupal\file\Upload\FormFileUploader', \stdClass::class);
		(new Provider())->register($newer);
		self::assertSame(
			\stdClass::class,
			$newer->getDefinition('Drupal\file\Upload\FormFileUploader')->getClass(),
		);
	}

	private function container(): ContainerBuilder
	{
		$container = new ContainerBuilder();
		$container->setParameter('container.namespaces', []);
		$container->setParameter('app.root', $this->root);
		$container->setParameter('container.modules', [
			'ctools' => [
				'type' => 'module',
				'pathname' => 'modules/contrib/ctools/ctools.info.yml',
				'filename' => 'ctools.module',
			],
			'node' => [
				'type' => 'module',
				'pathname' => 'core/modules/node/node.info.yml',
				'filename' => 'node.module',
			],
		]);
		$container->register('string_translation', TranslationManager::class);
		$container->register('extension.list.module', ModuleExtensionList::class);
		return $container;
	}
}
