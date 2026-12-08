<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Views;

use Drupal\views\ViewExecutable;

/**
 * Shows a Drupal 11 view to a Drupal 7 hook the way a Drupal 7 view object read.
 *
 * Drupal 7 kept `name`, `base_table`, `human_name` and the display objects on the view itself.
 * Drupal 11 keeps them on its config entity. Every other property and method goes to the
 * executable, with a Drupal 7 snake case method name mapped to its camel case one.
 */
final class LegacyViewObject
{
	/**
	 * Properties a hook set that the executable does not define.
	 *
	 * @var array<string, mixed>
	 */
	private array $overlay = [];

	/**
	 * Wraps an executable.
	 *
	 * @param \Drupal\views\ViewExecutable $view
	 *   The executable the object stands for.
	 */
	public function __construct(private readonly ViewExecutable $view) {}

	/**
	 * Returns the executable the object stands for.
	 */
	public function executable(): ViewExecutable
	{
		return $this->view;
	}

	/**
	 * Reads a Drupal 7 view property.
	 *
	 * @param string $name
	 *   The property name.
	 */
	public function __get(string $name): mixed
	{
		if (array_key_exists($name, $this->overlay)) {
			return $this->overlay[$name];
		}
		$storage = $this->view->storage;
		return match ($name) {
			'name' => $storage->id(),
			'human_name' => $storage->label(),
			'base_table' => $storage->get('base_table'),
			'base_field' => $storage->get('base_field'),
			'tag' => $storage->get('tag'),
			'description' => $storage->get('description'),
			'disabled' => !$storage->status(),
			'display' => self::displays($storage->get('display') ?? []),
			default => property_exists($this->view, $name) ? $this->view->$name : null,
		};
	}

	/**
	 * Writes a property to the executable, or keeps it here when the executable has none.
	 *
	 * @param string $name
	 *   The property name.
	 * @param mixed $value
	 *   The value.
	 */
	public function __set(string $name, mixed $value): void
	{
		if (property_exists($this->view, $name)) {
			$this->view->$name = $value;
			return;
		}
		$this->overlay[$name] = $value;
	}

	/**
	 * Tells whether a property reads as set.
	 *
	 * @param string $name
	 *   The property name.
	 */
	public function __isset(string $name): bool
	{
		return $this->__get($name) !== null;
	}

	/**
	 * Calls a method of the executable, mapping a snake case name to a camel case one.
	 *
	 * @param string $method
	 *   The method name.
	 * @param array<mixed> $arguments
	 *   The arguments.
	 */
	public function __call(string $method, array $arguments): mixed
	{
		if (!method_exists($this->view, $method)) {
			$method = lcfirst(str_replace('_', '', ucwords($method, '_')));
		}
		return $this->view->$method(...$arguments);
	}

	/**
	 * Gives each display the object Drupal 7 held, with its options under `display_options`.
	 *
	 * @param array<string, array<string, mixed>> $displays
	 *   The displays of the config entity.
	 *
	 * @return array<string, \stdClass>
	 *   The displays as objects.
	 */
	private static function displays(array $displays): array
	{
		return array_map(static fn(array $display): \stdClass => (object) $display, $displays);
	}
}
