<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\DependencyInjection\Compiler;

use Drupflare\Anachron\Drupal\Cache\MemoryCacheFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Swaps the memory cache factory Group 1.x declares for one that passes the time service.
 *
 * Group's own factory builds `new MemoryCache()`, a fatal on Drupal 11.4. The service keeps its id
 * and its tags, so the bins declared on top of it are untouched.
 */
final class MemoryCacheFactoryPass implements CompilerPassInterface
{
	/**
	 * The class Group declares; named as text because the module may not be present.
	 */
	public const GROUP_FACTORY = 'Drupal\group\CoreFix\Cache\MemoryCacheFactory';

	/**
	 * Replaces the class of every definition that names Group's factory.
	 */
	public function process(ContainerBuilder $container): void
	{
		foreach ($container->getDefinitions() as $definition) {
			if ($definition->getClass() !== self::GROUP_FACTORY) {
				continue;
			}
			$definition->setClass(MemoryCacheFactory::class);
			$definition->setArguments([new Reference('datetime.time')]);
		}
	}
}
