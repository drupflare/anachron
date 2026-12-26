<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Entity;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use EntityFieldQuery;

final class LegacyEntityQueryTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected static function getTestModules(): array
	{
		return ['efq_alter_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installSchema('node', ['node_access']);
		$this->installConfig(['node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		// uid 1 is a superuser, so the reader must not be the first account
		User::create(['name' => 'owner', 'status' => 1])->save();
	}

	public function testAContentEntityQueryThatNeverStatesAccessCheckRuns(): void
	{
		$ids = \Drupal::entityQuery('node')->condition('type', 'page')->execute();

		self::assertSame([], $ids);
	}

	public function testAConfigEntityQueryStillRuns(): void
	{
		$ids = \Drupal::entityQuery('node_type')->execute();

		self::assertSame(['page' => 'page'], $ids);
	}

	public function testAnEntityFieldQueryFiltersByBundleAndPropertyAndKeysTheResultByType(): void
	{
		$this->actAs(['access content']);
		$published = $this->makeNode('Published', 1);
		$this->makeNode('Draft', 0);

		$result = (new EntityFieldQuery())
			->entityCondition('entity_type', 'node')
			->propertyCondition('type', 'page')
			->propertyCondition('status', 1)
			->execute();

		self::assertEquals(
			['node' => [$published->id() => (object) ['nid' => $published->id()]]],
			$result,
		);
	}

	public function testAnEntityFieldQueryCountsAndRanges(): void
	{
		$this->actAs(['access content']);
		$this->makeNode('One', 1);
		$this->makeNode('Two', 1);
		$this->makeNode('Three', 1);

		$query = (new EntityFieldQuery())->entityCondition('entity_type', 'node');
		self::assertSame(3, (clone $query)->count()->execute());
		self::assertCount(2, $query->range(0, 2)->execute()['node']);
	}

	public function testAnEntityFieldQueryFieldConditionMatchesTheMainPropertyOfAField(): void
	{
		$this->actAs(['access content']);
		FieldStorageConfig::create([
			'field_name' => 'field_text',
			'entity_type' => 'node',
			'type' => 'string',
		])->save();
		FieldConfig::create([
			'field_name' => 'field_text',
			'entity_type' => 'node',
			'bundle' => 'page',
			'label' => 'Text',
		])->save();
		$match = $this->makeNode('Match', 1, 'hello from the body');
		$this->makeNode('Other', 1, 'nothing here');

		$result = (new EntityFieldQuery())
			->entityCondition('entity_type', 'node')
			->fieldCondition('field_text', 'value', 'hello', 'CONTAINS')
			->execute();

		self::assertSame([(int) $match->id()], array_keys($result['node']));
	}

	public function testAnEntityFieldQueryReturnsNothingForACondition(): void
	{
		$this->actAs(['access content']);
		$this->makeNode('Any', 1);
		CompatibilityRecord::reset();

		$result = (new EntityFieldQuery())
			->entityCondition('entity_type', 'node')
			->propertyCondition('no_such_property', 1)
			->execute();

		self::assertSame([], $result);
		self::assertSame(
			[CompatibilityRecord::REFUSED],
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testAnEntityFieldQueryChecksNodeAccessUnlessItIsTaggedToOptOut(): void
	{
		$this->actAs(['access content']);
		$draft = $this->makeNode('Draft', 0);

		$checked = (new EntityFieldQuery())->entityCondition('entity_type', 'node')->execute();
		self::assertSame([], $checked);

		$unchecked = (new EntityFieldQuery())
			->entityCondition('entity_type', 'node')
			->addTag('DANGEROUS_ACCESS_CHECK_OPT_OUT')
			->execute();
		self::assertSame([(int) $draft->id()], array_keys($unchecked['node']));
	}

	public function testADrupalSevenAlterOfAnEntityFieldQueryChangesTheResult(): void
	{
		$this->actAs(['access content']);
		$this->makeNode('Published', 1);
		$this->makeNode('Draft', 0);
		\Drupal::state()->set('efq_alter_example', true);

		$result = (new EntityFieldQuery())->entityCondition('entity_type', 'node')->execute();

		\Drupal::state()->delete('efq_alter_example');
		self::assertCount(1, $result['node']);
	}

	public function testAnEntityFieldQueryKeepsItsConditionsAsDrupalSevenAltersReadThem(): void
	{
		$query = (new EntityFieldQuery())
			->entityCondition('entity_type', 'node')
			->fieldCondition('field_absent', 'value', 1)
			->propertyOrderBy('title', 'DESC')
			->range(0, 5);

		self::assertSame('node', $query->entityConditions['entity_type']['value']);
		self::assertSame('field_absent', $query->fieldConditions[0]['field']['field_name']);
		self::assertSame('title', $query->order[0]['specifier']);
		self::assertSame(['start' => 0, 'length' => 5], $query->range);
	}

	/**
	 * @param string[] $permissions
	 */
	private function actAs(array $permissions): void
	{
		$role = Role::create(['id' => 'efq_reader', 'label' => 'EFQ reader']);
		foreach ($permissions as $permission) {
			$role->grantPermission($permission);
		}
		$role->save();
		$account = User::create(['name' => 'reader', 'status' => 1, 'roles' => ['efq_reader']]);
		$account->save();
		\Drupal::service('current_user')->setAccount($account);
	}

	private function makeNode(string $title, int $status, string $body = ''): Node
	{
		$values = ['type' => 'page', 'title' => $title, 'status' => $status, 'uid' => 0];
		if ($body !== '') {
			$values['field_text'] = $body;
		}
		$node = Node::create($values);
		$node->save();
		return $node;
	}
}
