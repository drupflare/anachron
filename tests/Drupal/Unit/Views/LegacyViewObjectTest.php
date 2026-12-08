<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Views;

use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use Drupflare\Anachron\Drupal\Views\LegacyViewObject;
use Drupflare\Anachron\Tests\Drupal\Utils\LoadsViewsTrait;
use PHPUnit\Framework\TestCase;

final class LegacyViewObjectTest extends TestCase
{
	use LoadsViewsTrait;

	protected function setUp(): void
	{
		self::loadViews();
	}

	private function view(): ViewExecutable
	{
		$storage = $this->createStub(View::class);
		$storage->method('id')->willReturn('panopoly_widgets_list');
		$storage->method('label')->willReturn('Widgets list');
		$storage->method('status')->willReturn(true);
		$storage->method('get')->willReturnCallback(
			static fn(string $key): mixed => [
				'base_table' => 'node_field_data',
				'base_field' => 'nid',
				'tag' => 'panopoly',
				'description' => '',
				'display' => [
					'default' => [
						'id' => 'default',
						'display_plugin' => 'default',
						'display_options' => ['items_per_page' => 5],
					],
				],
			][$key] ?? null,
		);
		$view = $this->createStub(ViewExecutable::class);
		$view->storage = $storage;
		$view->current_display = 'default';
		return $view;
	}

	public function testTheDrupalSevenNamesComeFromTheConfigEntity(): void
	{
		$object = new LegacyViewObject($this->view());

		self::assertSame('panopoly_widgets_list', $object->name);
		self::assertSame('Widgets list', $object->human_name);
		self::assertSame('node_field_data', $object->base_table);
		self::assertSame('nid', $object->base_field);
		self::assertSame('panopoly', $object->tag);
		self::assertFalse($object->disabled);
		self::assertSame(5, $object->display['default']->display_options['items_per_page']);
	}

	public function testOtherPropertiesComeFromTheExecutableAndAnUnknownOneIsNull(): void
	{
		$object = new LegacyViewObject($this->view());

		self::assertSame('default', $object->current_display);
		self::assertNull($object->no_such_property);
		self::assertTrue(isset($object->name));
		self::assertFalse(isset($object->no_such_property));
	}

	public function testAPropertyTheExecutableDoesNotDefineIsKeptOnTheObject(): void
	{
		$object = new LegacyViewObject($this->view());
		$object->custom_flag = 7;

		self::assertSame(7, $object->custom_flag);
	}

	public function testASnakeCaseMethodReachesTheCamelCaseOne(): void
	{
		$view = $this->createMock(ViewExecutable::class);
		$view->expects(self::once())->method('setItemsPerPage')->with(3);
		$object = new LegacyViewObject($view);

		$object->set_items_per_page(3);
	}
}
