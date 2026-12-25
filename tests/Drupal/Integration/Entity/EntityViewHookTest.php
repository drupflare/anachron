<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Entity;

use Drupal\Core\Entity\EntityInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class EntityViewHookTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'node'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['system', 'node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
	}

	protected static function getTestModules(): array
	{
		return ['entity_view_example', 'entity_view_typed_example'];
	}

	public function testADrupalSevenUserViewAddsToContentAndTheBuildHasIt(): void
	{
		self::assertStringContainsString('user view full en', $this->renderEntity($this->viewer()));
	}

	public function testADrupalElevenUserViewIsCalledUnchanged(): void
	{
		self::assertStringContainsString('typed full', $this->renderEntity($this->viewer()));
	}

	public function testADrupalSevenNodeViewAddsToContentAndTheBuildHasIt(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'Hello']);
		$node->save();

		self::assertStringContainsString('node view full Hello', $this->renderEntity($node));
	}

	public function testADrupalSevenGenericEntityViewGetsTheEntityTypeAndAddsToContent(): void
	{
		self::assertStringContainsString('entity view user', $this->renderEntity($this->viewer()));
	}

	public function testADrupalSevenUserViewAlterChangesTheBuild(): void
	{
		self::assertStringContainsString('user alter', $this->renderEntity($this->viewer()));
	}

	public function testADrupalSevenEntityViewAlterGetsTheEntityTypeName(): void
	{
		self::assertStringContainsString('entity alter user', $this->renderEntity($this->viewer()));
	}

	private function renderEntity(EntityInterface $entity): string
	{
		$build = \Drupal::entityTypeManager()
			->getViewBuilder($entity->getEntityTypeId())
			->view($entity, 'full');

		return (string) \Drupal::service('renderer')->renderInIsolation($build);
	}

	private function viewer(): User
	{
		$account = User::create(['name' => 'viewer']);
		$account->save();

		return $account;
	}
}
