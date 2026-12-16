<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\DependencyInjection\Compiler;

use Drupflare\Anachron\Drupal\Extension\IncludeHooks;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Hands the module handler the hooks found in the include files of non-core modules.
 *
 * Core's own scan stops reading include files in Drupal 12, and this pass runs when the container
 * compiles, as core's does, so the scan is paid once and kept with the compiled container.
 */
final class IncludeHooksPass implements CompilerPassInterface
{
	/**
	 * Adds the scan result to the module handler definition.
	 */
	public function process(ContainerBuilder $container): void
	{
		if (
			!$container->hasDefinition(LegacyAlterModuleHandler::class) ||
			!$container->hasParameter('container.modules')
		) {
			return;
		}
		$modules = [];
		/** @var array<string, array{pathname: string}> $list */
		$list = $container->getParameter('container.modules');
		foreach ($list as $name => $module) {
			if (!str_starts_with($module['pathname'], 'core/')) {
				$modules[$name] = dirname($module['pathname']);
			}
		}
		$root = (string) $container->getParameter('app.root');
		$container
			->getDefinition(LegacyAlterModuleHandler::class)
			->addMethodCall('setIncludeHooks', [IncludeHooks::scan($modules, $root)]);
	}
}
