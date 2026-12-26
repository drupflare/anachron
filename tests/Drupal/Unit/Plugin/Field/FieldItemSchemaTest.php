<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Plugin\Field;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupflare\Anachron\Drupal\Plugin\Field\FieldType\FieldItem;
use PHPUnit\Framework\TestCase;

final class FieldItemSchemaTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testAFieldSchemaHookReadsTheDrupalSevenFieldArray(): void
	{
		$definition = $this->createStub(FieldStorageConfigInterface::class);
		$definition->method('getTypeProvider')->willReturn('anachron_schema_probe');
		$definition->method('getName')->willReturn('field_spot');
		$definition->method('getType')->willReturn('retrofit_field:spotlight');
		$definition->method('getSettings')->willReturn([]);
		$definition->method('getCardinality')->willReturn(1);
		$container = new ContainerBuilder();
		$container->set('module_handler', $this->createStub(ModuleHandlerInterface::class));
		\Drupal::setContainer($container);
		// the hook is a global function, so it is declared from a file outside this namespace
		$file = tempnam(sys_get_temp_dir(), 'anachron-hook-');
		file_put_contents(
			$file,
			'<?php function anachron_schema_probe_field_schema($field) {' .
				' return ["columns" => [$field["type"] => ["type" => "int"]]]; }',
		);
		require_once $file;
		unlink($file);

		self::assertSame(['spotlight'], array_keys(FieldItem::schema($definition)['columns']));
		self::assertFalse(FieldItem::propertyDefinitions($definition)['spotlight']->isRequired());
	}
}
