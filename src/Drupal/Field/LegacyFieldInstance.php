<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use ArrayAccess;
use ArrayIterator;
use Countable;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\FieldConfigInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use IteratorAggregate;
use LogicException;
use Traversable;

/**
 * A Drupal 11 field config entity read the way Drupal 7 module code reads a field instance.
 *
 * Drupal 7 handed out instances as arrays, so a module writes `$instance['widget']['type']`. The
 * keys are mapped from the entity on each read. A key with no counterpart answers null and is
 * listed in `unmappedReads()`; a write throws, because no write mapping exists until a module
 * needs one. Widget and formatter types are Drupal 11 plugin ids, not Drupal 7 type names, and
 * `id` and `field_id` are strings.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
final class LegacyFieldInstance implements ArrayAccess, IteratorAggregate, Countable
{
	public const KEYS = [
		'id',
		'field_id',
		'field_name',
		'entity_type',
		'bundle',
		'label',
		'description',
		'required',
		'deleted',
		'settings',
		'default_value',
		'widget',
		'display',
	];

	/**
	 * Unmapped keys read so far, as "entity_type.bundle.key by module" to a count.
	 *
	 * @var array<string, int>
	 */
	private static array $unmapped = [];

	/**
	 * Writes refused so far, as "key by module" to a count.
	 *
	 * @var array<string, int>
	 */
	private static array $refusals = [];

	public function __construct(private readonly FieldConfigInterface $entity) {}

	/**
	 * Gives the Drupal 11 entity back, for code that wants its methods.
	 */
	public function entity(): FieldConfigInterface
	{
		return $this->entity;
	}

	/**
	 * Lists the unmapped keys read since the last reset.
	 *
	 * @return array<string, int>
	 */
	public static function unmappedReads(): array
	{
		return self::$unmapped;
	}

	/**
	 * Lists the writes refused since the last reset.
	 *
	 * @return array<string, int>
	 */
	public static function refusedWrites(): array
	{
		return self::$refusals;
	}

	/**
	 * Forgets the recorded reads and refusals.
	 */
	public static function resetGaps(): void
	{
		self::$unmapped = [];
		self::$refusals = [];
	}

	/**
	 * Builds the whole Drupal 7 array.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$all = [];
		foreach (self::KEYS as $key) {
			$all[$key] = $this->value($key);
		}
		return $all;
	}

	public function offsetExists(mixed $offset): bool
	{
		if (!is_string($offset) || !in_array($offset, self::KEYS, true)) {
			$this->recordUnmapped($offset);
			return false;
		}
		return $this->value($offset) !== null;
	}

	public function offsetGet(mixed $offset): mixed
	{
		if (!is_string($offset) || !in_array($offset, self::KEYS, true)) {
			$this->recordUnmapped($offset);
			return null;
		}
		return $this->value($offset);
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		$this->refuse('write', $offset);
	}

	public function offsetUnset(mixed $offset): void
	{
		$this->refuse('unset', $offset);
	}

	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->toArray());
	}

	public function count(): int
	{
		return count(self::KEYS);
	}

	private function value(string $key): mixed
	{
		return match ($key) {
			'id' => $this->entity->id(),
			'field_id' => $this->entity->getTargetEntityTypeId() . '.' . $this->entity->getName(),
			'field_name' => $this->entity->getName(),
			'entity_type' => $this->entity->getTargetEntityTypeId(),
			'bundle' => $this->entity->getTargetBundle(),
			'label' => (string) $this->entity->getLabel(),
			'description' => $this->entity->getDescription(),
			'required' => $this->entity->isRequired(),
			'deleted' => false,
			'settings' => $this->entity->getSettings(),
			'default_value' => $this->entity->getDefaultValueLiteral() ?: null,
			'widget' => $this->widget(),
			'display' => $this->display(),
			default => null,
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function widget(): array
	{
		$form = \Drupal::service('entity_display.repository')->getFormDisplay(
			$this->entity->getTargetEntityTypeId(),
			$this->entity->getTargetBundle(),
		);
		$component = $form->getComponent($this->entity->getName()) ?? [];
		$type = $component['type'] ?? 'hidden';
		return [
			'type' => $type,
			'module' => $this->provider('field.widget', $type),
			'settings' => $component['settings'] ?? [],
			'weight' => $component['weight'] ?? 0,
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function display(): array
	{
		/** @var EntityDisplayRepositoryInterface $repository */
		$repository = \Drupal::service('entity_display.repository');
		$entity_type = $this->entity->getTargetEntityTypeId();
		$bundle = $this->entity->getTargetBundle();
		$modes = ['default' => 'default'];
		foreach (
			array_keys($repository->getViewModeOptionsByBundle($entity_type, $bundle))
			as $mode
		) {
			$modes[$mode] = $mode;
		}
		$display = [];
		foreach ($modes as $mode) {
			$component = $repository
				->getViewDisplay($entity_type, $bundle, $mode)
				->getComponent($this->entity->getName());
			$type = $component['type'] ?? 'hidden';
			$display[$mode] = [
				'label' => $component['label'] ?? 'hidden',
				'type' => $type,
				'module' => $this->provider('field.formatter', $type),
				'settings' => $component['settings'] ?? [],
				'weight' => $component['weight'] ?? 0,
			];
		}
		return $display;
	}

	private function provider(string $manager, string $type): ?string
	{
		if ($type === 'hidden') {
			return null;
		}
		$definition = \Drupal::service("plugin.manager.$manager")->getDefinition($type, false);
		return $definition['provider'] ?? null;
	}

	private function recordUnmapped(mixed $key): void
	{
		$name = is_scalar($key) ? (string) $key : get_debug_type($key);
		$entry =
			"{$this->entity->getTargetEntityTypeId()}.{$this->entity->getTargetBundle()}.$name by " .
			self::caller();
		self::$unmapped[$entry] = (self::$unmapped[$entry] ?? 0) + 1;
	}

	private function refuse(string $action, mixed $key): never
	{
		$name = is_scalar($key) ? (string) $key : get_debug_type($key);
		$caller = self::caller();
		$entry = "$action $name by $caller";
		self::$refusals[$entry] = (self::$refusals[$entry] ?? 0) + 1;
		CompatibilityRecord::note('field instance array', CompatibilityRecord::REFUSED, $entry);
		throw new LogicException(
			"Field instance '{$this->entity->id()}' is read-only through array access: $action of " .
				"'$name' by $caller is refused. Use the field config entity to change an instance.",
		);
	}

	/**
	 * Names the module whose file is the nearest caller outside anachron, or the file itself.
	 */
	private static function caller(): string
	{
		$own = dirname(__DIR__);
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
			$file = $frame['file'] ?? null;
			if ($file === null || str_starts_with($file, $own)) {
				continue;
			}
			if (\Drupal::hasContainer()) {
				foreach (\Drupal::moduleHandler()->getModuleList() as $name => $extension) {
					$root = realpath(\Drupal::root() . '/' . $extension->getPath());
					if ($root !== false && str_starts_with($file, $root . '/')) {
						return $name;
					}
				}
			}
			return basename($file);
		}
		return 'unknown';
	}
}
