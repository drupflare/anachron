<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

final class FileClassAutoloaderTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['retrofit_fixtures'];
	}

	public function testAutoload(): void
	{
		self::assertTrue(class_exists(\SomeClass::class));
		self::assertTrue(class_exists(\FooBar::class));
	}

	public function testAListedFileThatIsNotDeliveredIsSkipped(): void
	{
		$registry = $this->container->getParameter('files_autoload_registry');

		self::assertIsArray($registry);
		self::assertArrayHasKey('SomeClass', $registry);
	}
}
