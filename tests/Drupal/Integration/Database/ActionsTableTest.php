<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\system\Entity\Action;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ActionsTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user'];

	public function testARawQueryReadsTheConfiguredActions(): void
	{
		Action::create([
			'id' => 'anachron_goto',
			'label' => 'Go',
			'type' => 'system',
			'plugin' => 'action_goto_action',
			'configuration' => ['url' => '/x'],
		])->save();

		$rows = db_query("SELECT aid, label FROM {actions} WHERE parameters > ''")->fetchAllKeyed();

		self::assertSame(['anachron_goto' => 'Go'], $rows);
	}
}
