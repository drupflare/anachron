<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class BodyStorageInstallTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected static function getTestModules(): array
	{
		return ['anachron_needs_body', 'anachron_adds_body'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['node']);
	}

	public function testAModuleWhoseConfigNeedsTheNodeBodyStorageGetsIt(): void
	{
		self::assertNull(FieldStorageConfig::loadByName('node', 'body'));

		$this->container->get('module_installer')->install(['anachron_needs_body']);

		self::assertNotNull(FieldStorageConfig::loadByName('node', 'body'));
		self::assertNotNull(FieldConfig::load('node.note.body'));
	}

	public function testAnInstallHookThatAddsABodyFieldFindsTheStorage(): void
	{
		$this->container->get('module_installer')->install(['anachron_adds_body']);

		self::assertNotNull(FieldConfig::load('node.memo.body'));
	}

	public function testAnInstallRunsHookEnableThenHookModulesEnabled(): void
	{
		$GLOBALS['anachron_adds_body_hooks'] = [];

		$this->container->get('module_installer')->install(['anachron_adds_body']);

		self::assertSame(['enable', 'anachron_adds_body'], $GLOBALS['anachron_adds_body_hooks']);
	}

	#[RunInSeparateProcess]
	public function testACoreModuleOfALaterBatchKeepsItsSchemaForTheInstaller(): void
	{
		define('MAINTENANCE_MODE', 'install');
		require_once $this->root . '/core/includes/install.inc';
		require_once $this->root . '/core/modules/dblog/dblog.install';
		$installer = $this->container->get('module_installer');

		(new \ReflectionMethod($installer, 'createLaterProfileSchemas'))->invoke($installer, []);

		self::assertFalse(\Drupal::database()->schema()->tableExists('watchdog'));
	}

	public function register(ContainerBuilder $container): void
	{
		parent::register($container);
		$container->setParameter('install_profile', 'standard');
	}
}
