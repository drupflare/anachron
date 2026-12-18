<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class BodyStorageInstallTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected static function getTestModules(): array
	{
		return ['anachron_needs_body'];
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
}
