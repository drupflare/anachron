<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\ParamConverter;

use Drupal\Core\ParamConverter\ParamConverterInterface;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Routing\Route;

final class PageArgumentsConverter implements ParamConverterInterface
{
	/**
	 * @param string $value
	 * @param mixed[] $definition
	 * @param string $name
	 * @param array{_raw_variables: InputBag} $defaults
	 */
	public function convert($value, $definition, $name, array $defaults): mixed
	{
		if (str_starts_with($name, 'arg')) {
			return $value;
		}
		$loader = $name . '_load';
		if (!function_exists($loader)) {
			$loader = ModuleAliases::renamedFunction($loader);
		}
		if ($loader !== null) {
			$fill = static fn(mixed $argument): mixed => is_string($argument) &&
			($placeholder = preg_filter('/(^{)(.*)(}$)/', '$2', $argument))
				? $defaults['_raw_variables']->get($placeholder)
				: $argument;
			$arguments = [];
			foreach ((array) $definition['load arguments'] as $argument) {
				$arguments[] = match (true) {
					$argument === '%index' => $definition['index'],
					is_array($argument) => array_map($fill, $argument),
					default => $fill($argument),
				};
			}
			$value = $loader($value, ...$arguments);
			// a load function that finds nothing returns false; null makes core answer not found
			if ($value === false) {
				return null;
			}
		}
		return $value;
	}

	public function applies($definition, $name, Route $route)
	{
		return $route->hasDefault('_menu_callback');
	}
}
