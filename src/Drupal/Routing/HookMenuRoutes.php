<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Routing;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupflare\Anachron\Drupal\Access\CustomControllerAccessCallback;
use Drupflare\Anachron\Drupal\Controller\DrupalGetFormController;
use Drupflare\Anachron\Drupal\Controller\PageCallbackController;
use Drupflare\Anachron\Drupal\ParamConverter\PageArgumentsConverter;
use Drupflare\Anachron\Php\PhaseTrace;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class HookMenuRoutes extends RouteSubscriberBase
{
	// the walk's deepest views UI dialog is nojs/config-item/{view}/{display}/{type}/{id}
	private const TRAILING_SEGMENTS = 3;

	public function __construct(
		private readonly ModuleHandlerInterface $moduleHandler,
		private readonly HookMenuRegistry $hookMenuRegistry,
	) {}

	protected function alterRoutes(RouteCollection $collection)
	{
		PhaseTrace::around(
			'hook_menu routes',
			function () use ($collection): void {
				$this->hookMenuRegistry->reset();
				$registry = $this->hookMenuRegistry->get();
				foreach ($registry as $module => $routes) {
					foreach ($routes as $path => $definition) {
						$pageCallback = $definition['page callback'] ?? '';
						if ($pageCallback === '') {
							if (($definition['type'] ?? 0) === MENU_DEFAULT_LOCAL_TASK) {
								$this->addDefaultLocalTask(
									$collection,
									$registry,
									$module,
									$path,
									$definition,
								);
							}
							continue;
						}
						$route = $this->convertToRoute($module, $path, $definition);
						$collection->add($definition['route_name'], $route);
						if ($module === 'anachron_views_ui' && str_contains($path, '%')) {
							foreach (range(1, self::TRAILING_SEGMENTS) as $count) {
								$collection->add(
									$definition['route_name'] . ".trailing$count",
									self::withTrailingArguments($route, $count),
								);
							}
						}
					}
				}
			},
			true,
		);
	}

	/**
	 * Drupal 7 matched a wildcard item by its leading segments and read the rest with arg(). A Drupal
	 * 11 route matches one segment count only, so each count gets its own copy of the route.
	 */
	private static function withTrailingArguments(Route $route, int $count): Route
	{
		$placeholders = array_map(
			static fn(int $index): string => '{anachron_trailing' . $index . '}',
			range(1, $count),
		);
		$trailing = clone $route;
		$trailing->setPath($route->getPath() . '/' . implode('/', $placeholders));
		$trailing->setDefault('_custom_page_arguments', [
			...$route->getDefault('_custom_page_arguments'),
			...$placeholders,
		]);
		return $trailing;
	}

	/**
	 * Routes the path of a default local task, which Drupal 7 served with its parent's page.
	 *
	 * The parent is a hook_menu() item, whose page and access settings the task inherits where it
	 * sets none, or a route another module already declared, which is copied to the task's path.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $registry
	 *   Every hook_menu() definition, by module and path.
	 * @param array<string, mixed> $definition
	 *   The task's definition.
	 */
	private function addDefaultLocalTask(
		RouteCollection $collection,
		array $registry,
		string $module,
		string $path,
		array $definition,
	): void {
		$cut = strrpos($path, '/');
		if ($cut === false) {
			return;
		}
		$parentPath = substr($path, 0, $cut);
		foreach ($registry as $parentModule => $routes) {
			$parent = $routes[$parentPath] ?? null;
			if ($parent === null || ($parent['page callback'] ?? '') === '') {
				continue;
			}
			$inherited = array_intersect_key(
				$parent,
				array_flip([
					'page callback',
					'page arguments',
					'file',
					'file path',
					'load arguments',
				]),
			);
			if (!isset($definition['access callback']) && !isset($definition['access arguments'])) {
				$inherited += array_intersect_key(
					$parent,
					array_flip(['access callback', 'access arguments']),
				);
			}
			if (isset($inherited['file']) && !isset($inherited['file path'])) {
				$inherited['file path'] = $this->moduleHandler->getModule($parentModule)->getPath();
			}
			$collection->add(
				$definition['route_name'],
				$this->convertToRoute($module, $path, $definition + $inherited),
			);
			return;
		}
		foreach ($collection->all() as $route) {
			if ($route->getPath() === '/' . $parentPath) {
				$copy = clone $route;
				$copy->setPath('/' . $path);
				$collection->add($definition['route_name'], $copy);
				return;
			}
		}
	}

	/**
	 * @param array{
	 *   'page callback': string|string[],
	 *   'page arguments'?: array<int|string>,
	 *   'load arguments'?: array<int|string>,
	 *   title?: string,
	 *   'title callback'?: string|string[],
	 *   'title arguments'?: array<int|string>,
	 *   'access callback'?: string|string[]|bool,
	 *   'access arguments'?: array<int|string>,
	 *   file?: string,
	 *   'file path'?: string
	 * } $definition
	 */
	private function convertToRoute(string $module, string $path, array $definition): Route
	{
		$definition += [
			'page arguments' => [],
			'load arguments' => [],
			'title' => '',
			'title callback' => '',
			'title arguments' => [],
			'access callback' => '',
			'access arguments' => [],
			'file path' => '',
		];

		$loadArguments = $definition['load arguments'];
		$pathParts = [];
		$parameters = [];
		$key = 0;
		$segments = count(explode('/', $path));
		foreach (explode('/', $path) as $item) {
			if (!str_starts_with($item, '%')) {
				$pathParts[] = $item;
			} else {
				$parameter = ['converter' => PageArgumentsConverter::class];
				$placeholder = substr($item, 1);
				if ($placeholder === '') {
					$placeholder = "arg$key";
				} else {
					$parameter += [
						'load arguments' => &$loadArguments,
						'index' => $key,
					];
				}
				$parameters[$placeholder] = $parameter;
				$pathParts[] = '{' . $placeholder . '}';
			}
			++$key;
		}

		foreach ($loadArguments as &$loadArgument) {
			switch ($loadArgument) {
				case 'map':
					$loadArgument = &$pathParts;
					break;

				default:
					$loadArgument = $this->ensureArgument($loadArgument, $pathParts, $parameters);
			}
		}
		$pageArguments = $definition['page arguments'];
		foreach ($pageArguments as &$pageArgument) {
			$pageArgument = $this->ensureArgument($pageArgument, $pathParts, $parameters);
		}
		$titleArguments = $definition['title arguments'];
		foreach ($titleArguments as &$titleArgument) {
			$titleArgument = $this->ensureArgument($titleArgument, $pathParts, $parameters);
		}
		$accessArguments = $definition['access arguments'];
		foreach ($accessArguments as &$accessArgument) {
			$accessArgument = $this->ensureArgument($accessArgument, $pathParts, $parameters);
		}

		$defaults = [];
		$pageCallback = match ($definition['page callback']) {
			'drupal_get_form' => array_shift($pageArguments),
			default => $definition['page callback'],
		};
		if (isset($definition['file'])) {
			$filePath =
				$definition['file path'] ?: $this->moduleHandler->getModule($module)->getPath();
			$definition['include file'] = $filePath . '/' . $definition['file'];
			if (file_exists($definition['include file'])) {
				PhaseTrace::around(
					'hook_menu include ' . $definition['include file'],
					static function () use ($definition): void {
						require_once $definition['include file'];
					},
					true,
				);
			}
		}
		if (is_callable($pageCallback)) {
			$skip = $definition['page callback'] === 'drupal_get_form' ? 2 : 0;
			$reflectedPageCallback = match (true) {
				is_array($pageCallback) => new \ReflectionMethod(...$pageCallback),
				strpos($pageCallback, '::') !== false => new \ReflectionMethod(
					...explode('::', $pageCallback, 2),
				),
				default => new \ReflectionFunction($pageCallback),
			};
			$position = 0;
			foreach (
				array_slice(
					$reflectedPageCallback->getParameters(),
					count($pageArguments) + $skip,
					null,
					true,
				)
				as $arg
			) {
				$placeholder = 'arg' . ($segments + $position++);
				if ($arg->isOptional()) {
					$default = $arg->getDefaultValue();
					switch (gettype($default)) {
						case 'boolean':
						case 'integer':
						case 'double':
						case 'string':
						case 'NULL':
							$defaults[$placeholder] = $default;
							break;

						case 'object':
							if ($default instanceof \Stringable) {
								$defaults[$placeholder] = $default;
								break;
							}
						// No more placeholders.
						default:
							break 2;
					}
				}
				// an access or title argument can already have added this part
				if (!isset($parameters[$placeholder])) {
					$parameters[$placeholder] = ['converter' => PageArgumentsConverter::class];
					$pathParts[] = '{' . $placeholder . '}';
				}
				$pageArguments[] = '{' . $placeholder . '}';
			}
		}

		$route = new Route('/' . implode('/', $pathParts), $defaults);
		$route->setOption('module', $module);
		if (isset($definition['include file'])) {
			$route->setOption('include file', $definition['include file']);
		}
		if (count($parameters) > 0) {
			$route->setOption('parameters', $parameters);
		}

		if ($definition['page callback'] === 'drupal_get_form') {
			$route->setDefault('_controller', DrupalGetFormController::class . '::getForm');
			$route->setDefault('_form_id', $pageCallback);
		} else {
			$route->setDefault('_controller', PageCallbackController::class . '::getPage');
			$route->setDefault('_menu_callback', $definition['page callback']);
		}
		$route->setDefault('_custom_page_arguments', $pageArguments);

		$route->setDefault('_title', $definition['title']);
		if ($definition['title callback'] !== '') {
			$route->setDefault('_title_callback', PageCallbackController::class . '::getTitle');
			$route->setDefault('_custom_title_callback', $definition['title callback']);
			$route->setDefault('_custom_title_arguments', $titleArguments);
		}

		if (
			$definition['access callback'] === '' ||
			$definition['access callback'] === 'user_access'
		) {
			// drupal 7 denied an empty permission to everyone but user 1; drupal 11 throws on it
			$permission = (string) reset($accessArguments);
			$route->setRequirement('_permission', $permission ?: 'anachron empty permission');
		} elseif (is_bool($definition['access callback'])) {
			$route->setRequirement('_access', $definition['access callback'] ? 'TRUE' : 'FALSE');
		} else {
			$route->setRequirement(
				'_custom_access',
				CustomControllerAccessCallback::class . '::check',
			);
			$route->setDefault('_custom_access_callback', $definition['access callback']);
			$route->setDefault('_custom_access_arguments', $accessArguments);
		}

		return $route;
	}

	/**
	 * @param array<int, string> $pathParts
	 * @param array<string, array{
	 *   converter: string,
	 *   'load arguments'?: int[]|string[],
	 *   index?: int
	 * }> $parameters
	 */
	private function ensureArgument(mixed $argument, array &$pathParts, array &$parameters): mixed
	{
		if (is_int($argument)) {
			if ($argument >= count($pathParts)) {
				foreach (range(count($pathParts), $argument) as $key) {
					$placeholder = "arg$key";
					$parameters[$placeholder] = ['converter' => PageArgumentsConverter::class];
					$pathParts[] = '{' . $placeholder . '}';
				}
			}
			$argument = $pathParts[$argument];
		}
		return $argument;
	}
}
