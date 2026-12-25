<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Entity;

use Drupal\Core\Entity\EntityInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class DrupalSevenFailureHookTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'node'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['system', 'node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		CompatibilityRecord::reset();
	}

	protected static function getTestModules(): array
	{
		return ['failing_hook_example', 'failing_typed_example'];
	}

	public function testADrupalSevenViewThrowIsRecordedWithItsPlaceAndTheRenderGoesOn(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'Hello']);
		$node->save();

		$this->renderEntity($node);

		$recorded = array_values(
			array_filter(
				CompatibilityRecord::all(),
				static fn(array $entry): bool => str_contains(
					$entry['detail'],
					'failing_hook_example node_view raised RuntimeException',
				),
			),
		);
		self::assertCount(1, $recorded);
		self::assertSame(CompatibilityRecord::REFUSED, $recorded[0]['outcome']);
		self::assertStringContainsString('failing_hook_example.module:', $recorded[0]['detail']);
		self::assertStringContainsString('node view broke', $recorded[0]['detail']);
	}

	public function testADrupalSevenAccessThrowDeniesRatherThanAllows(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'Hello']);
		$node->save();
		$results = \Drupal::moduleHandler()->invokeAll('node_access', [
			$node,
			'view',
			User::create(['name' => 'viewer']),
		]);

		$forbidden = array_filter(
			$results,
			static fn(mixed $result): bool => $result instanceof
				\Drupal\Core\Access\AccessResultInterface && $result->isForbidden(),
		);
		self::assertNotEmpty($forbidden);
	}

	public function testADrupalElevenViewThrowStillReachesTheCaller(): void
	{
		$account = User::create(['name' => 'viewer']);
		$account->save();

		self::expectException(\RuntimeException::class);
		self::expectExceptionMessage('typed broke');
		$this->renderEntity($account);
	}

	private function renderEntity(EntityInterface $entity): string
	{
		$build = \Drupal::entityTypeManager()
			->getViewBuilder($entity->getEntityTypeId())
			->view($entity, 'full');

		return (string) \Drupal::service('renderer')->renderInIsolation($build);
	}
}
