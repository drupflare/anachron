<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupflare\Anachron\Drupal\CoreReturnTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoreReturnTypesTest extends TestCase
{
	/**
	 * Every method of every class in the table.
	 *
	 * @return array<string, array{string, string, string}>
	 *   Class, method and return type, keyed by "class::method".
	 */
	public static function rows(): array
	{
		$rows = [];
		foreach (CoreReturnTypes::TYPED as $class => $methods) {
			foreach ($methods as $method => $type) {
				$rows[$class . '::' . $method] = [$class, $method, $type];
			}
		}
		return $rows;
	}

	#[DataProvider('rows')]
	public function testEntryMatchesTheInstalledCore(
		string $class,
		string $method,
		string $type,
	): void {
		$reflection = new \ReflectionMethod($class, $method);

		$this->assertSame(ltrim($type, '\\'), (string) $reflection->getReturnType());
		$this->assertSame($class, $reflection->getDeclaringClass()->getName());
	}

	public function testParentEntriesDoNotRedeclareATableMethod(): void
	{
		foreach (CoreReturnTypes::PARENTS as $child => $parent) {
			foreach (CoreReturnTypes::TYPED as $class => $methods) {
				if (!is_a($child, $class, true)) {
					continue;
				}
				foreach (array_keys($methods) as $method) {
					$declaring = (new \ReflectionMethod($child, $method))
						->getDeclaringClass()
						->getName();

					$this->assertNotSame($child, $declaring, "$child redeclares $method");
				}
			}
		}
	}

	public function testParentEntriesAreRealSubclasses(): void
	{
		foreach (CoreReturnTypes::PARENTS as $child => $parent) {
			$this->assertSame($parent, get_parent_class($child), "$child does not extend $parent");
		}
	}
}
