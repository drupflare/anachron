<?php

declare(strict_types=1);

use Drupal\Core\Extension\ExtensionList;

/**
 * @return mixed[]
 */
function system_get_info(string $type, ?string $name = null): array
{
	$service = \Drupal::service("extension.list.$type");
	assert($service instanceof ExtensionList);
	$info = $service->getAllInstalledInfo();
	if (isset($name)) {
		return $info[$name] ?? [];
	}
	return $info;
}

/**
 * Lists every discovered module as Drupal 7 did, keyed by name.
 *
 * Each value is an object with `name`, `type`, `filename`, `uri`, `status`, `info`, `requires` and
 * `required_by`. The `uri` is the path of the `.module` file, whether or not the module has one. The
 * `info` array is Drupal 11's with `dependencies` as plain module names.
 * Keys Drupal 11 has no source for (`schema_version`, `weight`, `bootstrap`) are not set.
 *
 * @return array<string, \stdClass>
 */
function system_rebuild_module_data(): array
{
	$list = \Drupal::service('extension.list.module');
	assert($list instanceof ExtensionList);
	$enabled = \Drupal::moduleHandler()->getModuleList();
	$infos = $list->getAllAvailableInfo();
	$modules = [];
	foreach ($list->getList() as $name => $extension) {
		$info = $infos[$name] ?? [];
		// a drupal 11 `features: true` marker is not the component map drupal 7 code walks
		if (!is_array($info['features'] ?? [])) {
			unset($info['features']);
		}
		$info['dependencies'] = array_map(
			static fn(string $dependency): string => (string) preg_replace(
				'/^[^:\s(]+:/',
				'',
				$dependency,
			),
			$info['dependencies'] ?? [],
		);
		$module = new \stdClass();
		$module->name = (string) $name;
		$module->type = 'module';
		$module->filename = $extension->getPathname();
		$module->uri = $extension->getPath() . '/' . $name . '.module';
		$module->status = isset($enabled[$name]) ? 1 : 0;
		$module->info = $info;
		$module->requires = [];
		$module->required_by = [];
		$modules[(string) $name] = $module;
	}
	foreach ($modules as $name => $module) {
		foreach ($module->info['dependencies'] as $dependency) {
			$dependency = trim((string) preg_replace('/\s*\(.*$/', '', $dependency));
			$module->requires[$dependency] = ['name' => $dependency];
			if (isset($modules[$dependency])) {
				$modules[$dependency]->required_by[$name] = ['name' => $name];
			}
		}
	}
	return $modules;
}
