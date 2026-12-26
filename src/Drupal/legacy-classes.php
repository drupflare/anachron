<?php

declare(strict_types=1);

namespace Drupal\Component\Utility {
	use Drupal\Component\Render\FormattableMarkup;
	use Drupal\Component\Render\HtmlEscapedText;
	use Drupal\Component\Render\MarkupInterface;

	// removed in Drupal 9.0; the three methods Drupal 8.9 still had
	if (!class_exists(SafeMarkup::class)) {
		/**
		 * The three SafeMarkup methods that Drupal 8.9 still had.
		 */
		final class SafeMarkup
		{
			/**
			 * Tells whether a value is marked safe for output.
			 *
			 * @param mixed $string
			 *   The value to test.
			 * @param string $strategy
			 *   Ignored, kept for the Drupal 8 signature.
			 *
			 * @return bool
			 *   True when the value is markup.
			 */
			public static function isSafe($string, $strategy = 'html'): bool
			{
				return $string instanceof MarkupInterface;
			}

			/**
			 * Escapes text for HTML output.
			 *
			 * @param mixed $text
			 *   The text to escape.
			 *
			 * @return \Drupal\Component\Render\HtmlEscapedText
			 *   The escaped text.
			 */
			public static function checkPlain($text): HtmlEscapedText
			{
				return new HtmlEscapedText($text);
			}

			/**
			 * Formats a string with placeholders.
			 *
			 * @param string $string
			 *   The string with placeholders.
			 * @param array $args
			 *   The placeholder replacements.
			 *
			 * @return \Drupal\Component\Render\FormattableMarkup
			 *   The formatted markup.
			 */
			public static function format($string, array $args): FormattableMarkup
			{
				return new FormattableMarkup($string, $args);
			}
		}
	}
}

namespace Symfony\Component\DependencyInjection {
	// removed in Symfony 7, so Drupal 11 has neither; group and pathologic still use the trait
	if (!interface_exists(ContainerAwareInterface::class)) {
		/**
		 * The Symfony 5.4 interface for an object that is given the container.
		 */
		interface ContainerAwareInterface
		{
			/**
			 * Sets the container.
			 *
			 * @param \Symfony\Component\DependencyInjection\ContainerInterface|null $container
			 *   The container.
			 */
			public function setContainer(?ContainerInterface $container = null);
		}
	}

	if (!trait_exists(ContainerAwareTrait::class)) {
		/**
		 * The Symfony 5.4 trait that holds the container.
		 */
		trait ContainerAwareTrait
		{
			/**
			 * The container, untyped as it was before Symfony 6.
			 *
			 * @var \Symfony\Component\DependencyInjection\ContainerInterface|null
			 */
			protected $container;

			/**
			 * Sets the container.
			 *
			 * @param \Symfony\Component\DependencyInjection\ContainerInterface|null $container
			 *   The container.
			 */
			public function setContainer(?ContainerInterface $container = null)
			{
				$this->container = $container;
			}
		}
	}
}

namespace Drupal\field {
	use Drupflare\Anachron\Drupal\Field\LegacyFieldInfo;

	// the static entry point the Drupal 8 alpha releases had before the field info service moved
	if (!class_exists(Field::class)) {
		final class Field
		{
			public static function fieldInfo(): LegacyFieldInfo
			{
				return new LegacyFieldInfo();
			}
		}
	}
}

namespace {
	use Drupal\Core\Database\Database as CoreDatabase;
	use Drupflare\Anachron\Drupal\Entity\LegacyEntityFieldQuery;
	use Drupflare\Anachron\Drupal\Entity\LegacyEntityTypes;
	use Drupflare\Anachron\Drupal\Extension\LegacyInfoParser;
	use Drupflare\Anachron\Drupal\Extension\LegacyPsr0Autoloader;
	use Drupflare\Anachron\Drupal\File\FormFileUploader;
	use Drupflare\Anachron\Php\CompatibilityRecord;

	// entity_get_info() names this class as every type's controller; see docs/claims.md
	if (!interface_exists('DrupalEntityControllerInterface', false)) {
		interface DrupalEntityControllerInterface
		{
			public function __construct($entityType);

			public function resetCache(?array $ids = null);

			public function load($ids = [], $conditions = []);
		}

		class DrupalDefaultEntityController implements DrupalEntityControllerInterface
		{
			protected $entityCache = [];
			protected $entityInfo;
			protected $hookLoadArguments = [];
			protected $idKey;
			protected $revisionKey = false;
			protected $revisionTable;
			protected $cache;

			public function __construct(protected $entityType)
			{
				$this->entityInfo = entity_get_info($entityType);
				$this->idKey = $this->entityInfo['entity keys']['id'] ?? 'id';
				if (!empty($this->entityInfo['entity keys']['revision'])) {
					$this->revisionKey = $this->entityInfo['entity keys']['revision'];
					$this->revisionTable = $this->entityInfo['revision table'] ?? null;
				}
				$this->cache = !empty($this->entityInfo['static cache']);
			}

			public function resetCache(?array $ids = null)
			{
				if ($ids === null) {
					$this->entityCache = [];
					return;
				}
				foreach ($ids as $id) {
					unset($this->entityCache[$id]);
				}
			}

			public function load($ids = [], $conditions = [])
			{
				$this->refuseADrupalElevenType(__FUNCTION__);
				$entities = [];
				$revision_id = false;
				if ($this->revisionKey && isset($conditions[$this->revisionKey])) {
					$revision_id = $conditions[$this->revisionKey];
					unset($conditions[$this->revisionKey]);
				}
				$passed_ids = !empty($ids) ? array_flip($ids) : false;
				if ($this->cache && !$revision_id) {
					$entities += $this->cacheGet($ids, $conditions);
					if ($passed_ids) {
						$ids = array_keys(array_diff_key($passed_ids, $entities));
					}
				}
				if ($ids === false || $ids || $revision_id || ($conditions && !$passed_ids)) {
					$queried_entities = $this->buildQuery($ids, $conditions, $revision_id)
						->execute()
						->fetchAllAssoc($this->idKey);
				}
				if (!empty($queried_entities)) {
					$this->attachLoad($queried_entities, $revision_id);
					$entities += $queried_entities;
					if ($this->cache && !$revision_id) {
						$this->cacheSet($queried_entities);
					}
				}
				if ($passed_ids) {
					$passed_ids = array_intersect_key($passed_ids, $entities);
					foreach ($entities as $entity) {
						$passed_ids[$entity->{$this->idKey}] = $entity;
					}
					$entities = $passed_ids;
				}
				return $entities;
			}

			protected function buildQuery($ids, $conditions = [], $revision_id = false)
			{
				$query = db_select($this->entityInfo['base table'], 'base');
				$query->addTag($this->entityType . '_load_multiple');
				if ($revision_id) {
					$query->join(
						$this->revisionTable,
						'revision',
						"revision.{$this->idKey} = base.{$this->idKey} AND revision.{$this->revisionKey} = :revisionId",
						[':revisionId' => $revision_id],
					);
				} elseif ($this->revisionKey) {
					$query->join(
						$this->revisionTable,
						'revision',
						"revision.{$this->revisionKey} = base.{$this->revisionKey}",
					);
				}
				$entity_fields = $this->entityInfo['schema_fields_sql']['base table'];
				if ($this->revisionKey) {
					$revision_fields = drupal_map_assoc(
						$this->entityInfo['schema_fields_sql']['revision table'],
					);
					unset($revision_fields[$this->idKey]);
					$field_keys = array_flip($entity_fields);
					foreach ($revision_fields as $name) {
						if (isset($field_keys[$name])) {
							unset($entity_fields[$field_keys[$name]]);
						}
					}
					$query->fields('revision', $revision_fields);
				}
				$query->fields('base', $entity_fields);
				if ($ids) {
					$query->condition("base.{$this->idKey}", $ids, 'IN');
				}
				foreach ($conditions as $field => $value) {
					$query->condition('base.' . $field, $value);
				}
				return $query;
			}

			protected function attachLoad(&$queried_entities, $revision_id = false)
			{
				if (!empty($this->entityInfo['fieldable'])) {
					// the field tables of a declared type hold the current values only
					field_attach_load($this->entityType, $queried_entities);
				}
				foreach (module_implements('entity_load') as $module) {
					$function = $module . '_entity_load';
					$function($queried_entities, $this->entityType);
				}
				$args = array_merge([$queried_entities], $this->hookLoadArguments);
				foreach (module_implements($this->entityInfo['load hook']) as $module) {
					call_user_func_array($module . '_' . $this->entityInfo['load hook'], $args);
				}
			}

			protected function cacheGet($ids, $conditions = [])
			{
				$entities = [];
				if (!empty($this->entityCache)) {
					if ($ids) {
						$entities += array_intersect_key($this->entityCache, array_flip($ids));
					} elseif ($conditions) {
						$entities = $this->entityCache;
					}
				}
				if ($conditions) {
					foreach ($entities as $entity) {
						if (array_diff_assoc($conditions, (array) $entity)) {
							unset($entities[$entity->{$this->idKey}]);
						}
					}
				}
				return $entities;
			}

			protected function cacheSet($entities)
			{
				$this->entityCache += $entities;
			}

			private function refuseADrupalElevenType(string $method): void
			{
				if (LegacyEntityTypes::isCore($this->entityType)) {
					throw new LogicException(
						"DrupalDefaultEntityController::$method() is refused for $this->entityType: " .
							'Drupal 11 entities load through the entity storage, which ' .
							'entity_get_controller() returns.',
					);
				}
			}
		}
	}

	if (!class_exists('DrupalQueue', false)) {
		class DrupalQueue
		{
			public static function get($name, $reliable = false)
			{
				return \Drupal::queue((string) $name, (bool) $reliable);
			}
		}
	}

	// Drupal 7 named its database classes without a namespace, and modules type their parameters
	// with them (`file_entity_query_file_access_alter(QueryAlterableInterface $query)`). PHP does not
	// autoload a name used only as a type, so the aliases exist from the start.
	foreach (
		[
			'QueryAlterableInterface' => 'Drupal\Core\Database\Query\AlterableInterface',
			'SelectQueryInterface' => 'Drupal\Core\Database\Query\SelectInterface',
			'QueryConditionInterface' => 'Drupal\Core\Database\Query\ConditionInterface',
			'QueryExtendableInterface' => 'Drupal\Core\Database\Query\ExtendableInterface',
			'QueryPlaceholderInterface' => 'Drupal\Core\Database\Query\PlaceholderInterface',
			'DatabaseCondition' => 'Drupal\Core\Database\Query\Condition',
			'DatabaseConnection' => 'Drupal\Core\Database\Connection',
			'DatabaseStatementInterface' => 'Drupal\Core\Database\StatementInterface',
			'DatabaseTransaction' => 'Drupal\Core\Database\Transaction',
			'InsertQuery' => 'Drupal\Core\Database\Query\Insert',
			'UpdateQuery' => 'Drupal\Core\Database\Query\Update',
			'DeleteQuery' => 'Drupal\Core\Database\Query\Delete',
			'MergeQuery' => 'Drupal\Core\Database\Query\Merge',
			'SelectQuery' => 'Drupal\Core\Database\Query\Select',
			'SelectQueryExtender' => 'Drupal\Core\Database\Query\SelectExtender',
			'PagerDefault' => 'Drupal\Core\Database\Query\PagerSelectExtender',
			'TableSort' => 'Drupal\Core\Database\Query\TableSortExtender',
			'DrupalStreamWrapperInterface' => 'Drupal\Core\StreamWrapper\StreamWrapperInterface',
			'DrupalPublicStreamWrapper' => 'Drupal\Core\StreamWrapper\PublicStream',
			'DrupalPrivateStreamWrapper' => 'Drupal\Core\StreamWrapper\PrivateStream',
			'DrupalTemporaryStreamWrapper' => 'Drupal\Core\StreamWrapper\TemporaryStream',
		]
		as $legacy => $current
	) {
		if (
			!class_exists($legacy, false) &&
			!interface_exists($legacy, false) &&
			(class_exists($current) || interface_exists($current))
		) {
			class_alias($current, $legacy);
		}
	}

	// A Drupal 7 stream wrapper extends this and defines getDirectoryPath() and getExternalUrl();
	// Drupal 11 also wants a name and a description, which Drupal 7 took from hook_stream_wrappers().
	if (!class_exists('DrupalLocalStreamWrapper', false)) {
		abstract class DrupalLocalStreamWrapper extends \Drupal\Core\StreamWrapper\LocalStream
		{
			public function getName()
			{
				return static::class;
			}

			public function getDescription()
			{
				return '';
			}
		}
	}

	// Drupal 7 code calls Database::getConnection() by the global name
	if (!class_exists('Database', false)) {
		class_alias(CoreDatabase::class, 'Database');
	}

	// Drupal 7 code calls new EntityFieldQuery by the global name; the handler tests for it by that name too
	if (!class_exists('EntityFieldQuery', false)) {
		class_alias(LegacyEntityFieldQuery::class, 'EntityFieldQuery');
	}

	// Drupal 8 to 10 type their parameters with a dispatcher class Drupal 11 no longer has; the
	// service is Symfony's dispatcher now
	if (!class_exists('Drupal\Component\EventDispatcher\ContainerAwareEventDispatcher')) {
		class_alias(
			\Symfony\Component\EventDispatcher\EventDispatcher::class,
			'Drupal\Component\EventDispatcher\ContainerAwareEventDispatcher',
		);
	}

	// the new class is aliased only when the old name is first asked for, so node is not autoloaded
	// a catch never autoloads, so a name drupal 7 code catches is aliased up front
	if (
		!class_exists('FieldException', false) &&
		class_exists('Drupal\Core\Field\FieldException')
	) {
		class_alias('Drupal\Core\Field\FieldException', 'FieldException');
	}

	spl_autoload_register(static function (string $class): void {
		static $moved = [
			'Drupal\node\NodeForm' => 'Drupal\node\Form\NodeForm',
			'SearchQuery' => 'Drupal\search\SearchQuery',
		];
		if (isset($moved[$class]) && class_exists($moved[$class])) {
			class_alias($moved[$class], $class);
		}
		// added in drupal 11.5; a newer core has its own, which this must never stand in for
		if (
			$class === 'Drupal\file\Upload\FormFileUploader' &&
			version_compare(\Drupal::VERSION, '11.5', '<')
		) {
			class_alias(FormFileUploader::class, $class);
		}
	});

	// PSR-0 classes in lib/ are missed by Drupal 11's module psr-4 entry; this loader runs last
	LegacyPsr0Autoloader::register();

	// Core's extension discovery builds its own InfoParser before any container exists, so a
	// decorator cannot reach it and it refuses an info file with no core_version_requirement
	// anywhere in the tree. The legacy parser takes that class name first and reads the switch when
	// it parses, so a switch set in settings.php counts.
	if (!class_exists('Drupal\Core\Extension\InfoParser', false)) {
		class_alias(LegacyInfoParser::class, 'Drupal\Core\Extension\InfoParser');
	}
}
