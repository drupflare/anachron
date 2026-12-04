<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Entity;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class EntityAPIControllerFallbackTest extends TestCase
{
	private const LOADER = __DIR__ . '/../../../../src/Drupal/legacy-entity-api.php';

	private const CONTRIB =
		__DIR__ . '/../../../fixtures/entity-api/contrib/EntityAPIController.php';

	private function useModules(bool $entityEnabled): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('moduleExists')->with('entity')->willReturn($entityEnabled);
		$container = new ContainerBuilder();
		$container->set('module_handler', $handler);
		\Drupal::setContainer($container);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTheFallbackLoadsWhenTheEntityModuleIsNotEnabled(): void
	{
		$this->useModules(false);
		require_once __DIR__ . '/../../../../src/Drupal/legacy-classes.php';
		require_once self::LOADER;

		self::assertTrue(class_exists('EntityAPIController'));
		$controller = (new \ReflectionClass(
			'EntityAPIController',
		))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(\DrupalDefaultEntityController::class, 'entityType'))->setValue(
			$controller,
			'node_like',
		);
		(new \ReflectionProperty(\DrupalDefaultEntityController::class, 'entityInfo'))->setValue(
			$controller,
			[],
		);
		$created = $controller->create(['title' => 'x']);
		self::assertSame('x', $created->title);
		self::assertTrue($created->is_new);

		CompatibilityRecord::reset();
		self::assertNull($controller->view([]));
		$entry = CompatibilityRecord::all()[0];
		self::assertSame(CompatibilityRecord::REFUSED, $entry['outcome']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTheFallbackYieldsWhenTheEntityModuleIsEnabled(): void
	{
		$this->useModules(true);
		require_once __DIR__ . '/../../../../src/Drupal/legacy-classes.php';
		require_once self::LOADER;

		self::assertFalse(class_exists('EntityAPIController'));
		require_once self::CONTRIB;
		self::assertSame('contrib', \EntityAPIController::FROM);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTheContribDefinitionLoadedFirstIsNotReplaced(): void
	{
		$this->useModules(false);
		require_once __DIR__ . '/../../../../src/Drupal/legacy-classes.php';
		require_once self::CONTRIB;
		require_once self::LOADER;

		self::assertTrue(class_exists('EntityAPIController', false));
		self::assertSame('contrib', \EntityAPIController::FROM);
	}
}
