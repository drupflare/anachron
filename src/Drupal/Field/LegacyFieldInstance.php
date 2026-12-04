<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use ArrayAccess;
use ArrayIterator;
use Countable;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\FieldConfigInterface;
use IteratorAggregate;
use Traversable;

/**
 * A Drupal 11 field config read and written the way Drupal 7 module code uses an instance.
 *
 * Drupal 7 handed out instances as arrays, so a module writes `$instance['widget']['type']`. The
 * keys are mapped from the entity on each read. The first read by reference, write or unset copies
 * the whole array; later reads and writes change the copy, and `toArray()` gives it to
 * `field_update_instance()`, which persists it. A key outside `KEYS` lives in the config's
 * third-party settings under `THIRD_PARTY`. A key with no value answers null and is listed in
 * `unmappedReads()`. Widget and formatter types are Drupal 11 plugin ids, not Drupal 7 type names.
 * `id` and `field_id` are the integers from `LegacyFieldIds`.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
final class LegacyFieldInstance implements ArrayAccess, IteratorAggregate, Countable
{
	public const THIRD_PARTY = 'anachron_legacy';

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
	 * The Drupal 7 array once the caller has read it by reference, written or unset a key.
	 *
	 * @var array<int|string, mixed>|null
	 */
	private ?array $copy = null;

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
	 * Forgets the recorded reads.
	 */
	public static function resetGaps(): void
	{
		self::$unmapped = [];
	}

	/**
	 * Builds the whole Drupal 7 array, with the caller's changes if there are any.
	 *
	 * @return array<int|string, mixed>
	 */
	public function toArray(): array
	{
		return $this->copy ?? $this->fromEntity();
	}

	/**
	 * @return array<int|string, mixed>
	 */
	private function fromEntity(): array
	{
		$all = [];
		foreach (self::KEYS as $key) {
			$all[$key] = $this->value($key);
		}
		return $all + $this->entity->getThirdPartySettings(self::THIRD_PARTY);
	}

	public function offsetExists(mixed $offset): bool
	{
		$key = $this->key($offset);
		$this->copy ??= $this->fromEntity();
		if (!array_key_exists($key, $this->copy) && !in_array($key, self::KEYS, true)) {
			$this->recordUnmapped($key);
		}
		return isset($this->copy[$key]);
	}

	/**
	 * Returns a reference, so `$instance['widget']['weight'] = 5` changes the copy.
	 */
	public function &offsetGet(mixed $offset): mixed
	{
		$key = $this->key($offset);
		$this->copy ??= $this->fromEntity();
		if (!array_key_exists($key, $this->copy)) {
			if (!in_array($key, self::KEYS, true)) {
				$this->recordUnmapped($key);
			}
			$none = null;
			return $none;
		}
		return $this->copy[$key];
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		$this->copy ??= $this->fromEntity();
		if ($offset === null) {
			$this->copy[] = $value;
			return;
		}
		$this->copy[$this->key($offset)] = $value;
	}

	public function offsetUnset(mixed $offset): void
	{
		$this->copy ??= $this->fromEntity();
		unset($this->copy[$this->key($offset)]);
	}

	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->toArray());
	}

	public function count(): int
	{
		return count($this->toArray());
	}

	private function value(string $key): mixed
	{
		return match ($key) {
			'id' => LegacyFieldIds::instanceId((string) $this->entity->id()),
			'field_id' => LegacyFieldIds::storageId($this->entity->getName()),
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

	private function key(mixed $offset): string
	{
		return is_scalar($offset) ? (string) $offset : get_debug_type($offset);
	}

	private function recordUnmapped(string $name): void
	{
		$entry =
			"{$this->entity->getTargetEntityTypeId()}.{$this->entity->getTargetBundle()}.$name by " .
			self::caller();
		self::$unmapped[$entry] = (self::$unmapped[$entry] ?? 0) + 1;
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
