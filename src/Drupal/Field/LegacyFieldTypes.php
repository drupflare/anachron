<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;

/**
 * Describes field types, widgets and formatters in the arrays Drupal 7's `field_info_*_types()` gave.
 *
 * Plugins derived from a Drupal 7 module's `hook_field_info()` lose their `retrofit_field:`,
 * `retrofit_field_widget:` and `retrofit_field_formatter:` prefix, so a module asks for the type
 * name it declared. Every other plugin keeps its Drupal 11 id.
 */
final class LegacyFieldTypes
{
	private const PREFIXES = [
		'retrofit_field:',
		'retrofit_field_widget:',
		'retrofit_field_formatter:',
	];

	public function __construct(
		private readonly FieldTypePluginManagerInterface $types,
		private readonly DiscoveryInterface $widgets,
		private readonly DiscoveryInterface $formatters,
	) {}

	/**
	 * Describes one field type, or every one.
	 *
	 * @return array<string, mixed>
	 */
	public function fieldTypes(?string $type = null): array
	{
		$all = [];
		$added = [];
		$definitions = $this->types->getDefinitions();
		$real = [];
		foreach ($definitions as $id => $definition) {
			if (isset($definition['class'])) {
				$real[self::strip($id)] = true;
			}
		}
		foreach ($definitions as $id => $definition) {
			// a drupal 7 field_info alter keys by the drupal 7 name, which adds a classless entry
			if (!isset($definition['class']) && isset($real[self::strip($id)])) {
				$added[self::strip($id)] = $definition;
				continue;
			}
			$info = $definition['field_info'] ?? [];
			$all[self::strip($id)] =
				[
					'label' => self::text($definition['label'] ?? $id),
					'description' => self::text($definition['description'] ?? ''),
					'settings' => $info['settings'] ?? $this->types->getDefaultStorageSettings($id),
					'instance_settings' =>
						$info['instance_settings'] ?? $this->types->getDefaultFieldSettings($id),
					'default_widget' => self::strip((string) ($definition['default_widget'] ?? '')),
					'default_formatter' => self::strip(
						(string) ($definition['default_formatter'] ?? ''),
					),
					'module' => $definition['provider'] ?? '',
					// keys a module put in its own hook_field_info(), such as property_type
				] + $info;
		}
		foreach ($added as $name => $keys) {
			$all[$name] = $keys + $all[$name];
		}
		// drupal 7 code extends the types through this alter
		if (\Drupal::hasContainer()) {
			\Drupal::moduleHandler()->alter('field_info', $all);
		}
		return self::pick($all, $type);
	}

	/**
	 * Describes one widget type, or every one.
	 *
	 * @return array<string, mixed>
	 */
	public function widgetTypes(?string $type = null): array
	{
		return self::pick($this->plugins($this->widgets), $type);
	}

	/**
	 * Describes one formatter type, or every one.
	 *
	 * @return array<string, mixed>
	 */
	public function formatterTypes(?string $type = null): array
	{
		return self::pick($this->plugins($this->formatters), $type);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function plugins(DiscoveryInterface $discovery): array
	{
		$all = [];
		foreach ($discovery->getDefinitions() as $id => $definition) {
			$class = $definition['class'] ?? null;
			$all[self::strip($id)] = [
				'label' => self::text($definition['label'] ?? ''),
				'field types' => array_map(self::strip(...), $definition['field_types'] ?? []),
				'settings' =>
					is_string($class) && method_exists($class, 'defaultSettings')
						? $class::defaultSettings()
						: [],
				'module' => $definition['provider'] ?? null,
			];
		}
		return $all;
	}

	/**
	 * @param array<string, mixed> $all
	 * @return array<string, mixed>
	 */
	private static function pick(array $all, ?string $type): array
	{
		if ($type === null) {
			return $all;
		}
		return $all[$type] ?? [];
	}

	/**
	 * Core declares some descriptions as a list of sentences.
	 */
	private static function text(mixed $value): string
	{
		return is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
	}

	public static function strip(string $id): string
	{
		foreach (self::PREFIXES as $prefix) {
			if (str_starts_with($id, $prefix)) {
				return substr($id, strlen($prefix));
			}
		}
		return $id;
	}
}
