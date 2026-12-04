<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class MenuLinkTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'link', 'menu_link_content'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('menu_link_content');
	}

	public function testMenuLinkSaveReturnsTheLinkIdAsAnInteger(): void
	{
		$item = [
			'menu_name' => 'main-menu',
			'link_path' => 'node/1',
			'link_title' => 'Home',
		];
		$mlid = menu_link_save($item);

		self::assertIsInt($mlid);
		self::assertGreaterThan(0, $mlid);
	}

	public function testMenuLinkSaveOfALinkWithAStringIdReturnsAnInteger(): void
	{
		$item = ['menu_name' => 'main-menu', 'link_path' => 'node/1', 'link_title' => 'Home'];
		$mlid = menu_link_save($item);
		$loaded = ['mlid' => (string) $mlid, 'link_title' => 'Start'] + $item;

		self::assertSame($mlid, menu_link_save($loaded));
	}
}
