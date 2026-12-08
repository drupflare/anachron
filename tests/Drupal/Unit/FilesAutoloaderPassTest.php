<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\FilesAutoloaderPass;
use PHPUnit\Framework\TestCase;

final class FilesAutoloaderPassTest extends TestCase
{
	/**
	 * @return array<string, mixed>
	 */
	private function registryFor(string $source): array
	{
		$root = sys_get_temp_dir() . '/anachron-pass-' . bin2hex(random_bytes(4));
		mkdir("$root/modules/legacy_example", 0777, true);
		file_put_contents(
			"$root/modules/legacy_example/legacy_example.info.yml",
			"name: Legacy example\ntype: module\ncore_version_requirement: ^11\nfiles:\n  - classes.inc\n",
		);
		file_put_contents("$root/modules/legacy_example/classes.inc", $source);
		$container = new ContainerBuilder();
		$container->setParameter('app.root', $root);
		$container->setParameter('container.modules', [
			'legacy_example' => [
				'type' => 'module',
				'pathname' => "$root/modules/legacy_example/legacy_example.info.yml",
				'filename' => 'legacy_example.module',
			],
		]);

		(new FilesAutoloaderPass())->process($container);

		$registry = $container->getParameter('files_autoload_registry');
		unlink("$root/modules/legacy_example/classes.inc");
		unlink("$root/modules/legacy_example/legacy_example.info.yml");
		rmdir("$root/modules/legacy_example");
		rmdir("$root/modules");
		rmdir($root);
		return $registry;
	}

	public function testEachDeclarationFormIsRegistered(): void
	{
		$registry = $this->registryFor(
			"<?php\n" .
				"class PlainOne {}\n" .
				"abstract class AbstractOne {}\n" .
				"final class FinalOne {}\n" .
				"interface InterfaceOne {}\n" .
				"trait TraitOne {}\n",
		);

		self::assertSame(
			['PlainOne', 'AbstractOne', 'FinalOne', 'InterfaceOne', 'TraitOne'],
			array_keys($registry),
		);
	}

	public function testAClassWithAnAttributeOnTheSameLineIsRegistered(): void
	{
		$registry = $this->registryFor(
			"<?php\n" .
				"#[\\AllowDynamicProperties] class DynamicOne extends stdClass {}\n" .
				"#[\\AllowDynamicProperties] final class DynamicTwo {}\n" .
				"#[\\Attribute]\n" .
				"class OnItsOwnLine {}\n" .
				"final readonly class ReadonlyOne {}\n",
		);

		self::assertSame(
			['DynamicOne', 'DynamicTwo', 'OnItsOwnLine', 'ReadonlyOne'],
			array_keys($registry),
		);
	}

	public function testAWordInsideACommentIsNotAClass(): void
	{
		$registry = $this->registryFor(
			"<?php\n/**\n * class NotAClass is described here\n */\nclass Real {}\n",
		);

		self::assertSame(['Real'], array_keys($registry));
	}
}
