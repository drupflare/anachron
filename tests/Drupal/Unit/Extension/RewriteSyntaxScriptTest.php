<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use PHPUnit\Framework\TestCase;

final class RewriteSyntaxScriptTest extends TestCase
{
	public function testTheScriptDropsADrupalSevenIncludeAndSwapsARemovedImport(): void
	{
		$root = sys_get_temp_dir() . '/rewrite-syntax-' . bin2hex(random_bytes(4));
		mkdir($root, 0777, true);
		file_put_contents(
			$root . '/fixture.module',
			"<?php\nrequire_once(DRUPAL_ROOT . '/includes/locale.inc');\n" .
				"use Drupal\\Component\\Utility\\Unicode;\n" .
				"function fixture_lower(\$text) { return Unicode::strtolower(\$text); }\n" .
				"function fixture_fire(\$d, \$event) { \$d->dispatch('fixture.event', \$event); }\n",
		);
		$out = $root . '-out';

		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg(dirname(__DIR__, 4) . '/bin/rewrite-syntax.php') .
				' ' .
				escapeshellarg($root) .
				' ' .
				escapeshellarg($out) .
				' 2>&1',
			$lines,
			$status,
		);
		$report = json_decode(implode("\n", $lines), true);
		$code = (string) file_get_contents($out . '/fixture.module');

		self::assertSame(0, $status);
		self::assertSame(['fixture.module'], $report['changed']);
		self::assertStringContainsString("true;\n", $code);
		self::assertStringNotContainsString('includes/locale.inc', $code);
		self::assertStringContainsString("dispatch(\$event, 'fixture.event')", $code);
		self::assertStringContainsString(
			'use Drupflare\Anachron\Drupal\Compat\Unicode as Unicode;',
			$code,
		);
	}

	public function testTheScriptRewritesACoreConnectionSelectOnlyInADrupalSevenTree(): void
	{
		$sql = "<?php\nDatabase::getConnection('slave', 'other')->select('node', 'n');\n";
		$seven = $this->tree('seven', [
			'fixture.info' => "name = Fixture\n",
			'fixture.module' => $sql,
		]);
		$eight = $this->tree('eight', ['fixture.module' => $sql]);

		self::assertStringContainsString(
			"db_select('node', 'n', ['target' => 'slave', 'key' => 'other'])",
			(string) file_get_contents($seven . '/fixture.module'),
		);
		self::assertSame($sql, file_get_contents($eight . '/fixture.module'));
	}

	public function testTheScriptRewritesYamlServiceOverridesAndAnInterpolatedCreateFunction(): void
	{
		$root = sys_get_temp_dir() . '/rewrite-syntax-' . bin2hex(random_bytes(4));
		mkdir($root . '/config/install', 0777, true);
		file_put_contents(
			$root . '/config/install/regions.yml',
			"CL:\n  MA: Maule\n  AR: Arica\n  MA: Magallanes\n",
		);
		file_put_contents(
			$root . '/fixture.services.yml',
			"services:\n  menu.link_tree:\n    arguments: ['@menu.tree_storage', '@controller_resolver']\n",
		);
		file_put_contents(
			$root . '/FixtureProvider.php',
			"<?php\n\$d = \$container->getDefinition('menu.link_tree');\n" .
				"\$d->setArguments([new Reference('controller_resolver')]);\n",
		);
		file_put_contents(
			$root . '/fixture.module',
			"<?php\n\$f = create_function('\$p', \"return preg_match('#^\$path/#', \\\$p);\");\n",
		);
		$out = $root . '-out';

		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg(dirname(__DIR__, 4) . '/bin/rewrite-syntax.php') .
				' ' .
				escapeshellarg($root) .
				' ' .
				escapeshellarg($out) .
				' 2>&1',
			$lines,
			$status,
		);

		self::assertSame(0, $status);
		self::assertSame(
			"CL:\n  AR: Arica\n  MA: Magallanes\n",
			file_get_contents($out . '/config/install/regions.yml'),
		);
		self::assertStringContainsString(
			'@callable_resolver',
			(string) file_get_contents($out . '/fixture.services.yml'),
		);
		self::assertStringContainsString(
			"Reference('callable_resolver')",
			(string) file_get_contents($out . '/FixtureProvider.php'),
		);
		self::assertStringContainsString(
			"use (\$path)",
			(string) file_get_contents($out . '/fixture.module'),
		);
	}

	/**
	 * Writes a source tree, runs the script over it, and returns the output directory.
	 *
	 * @param array<string, string> $files
	 *   File contents keyed by path inside the tree.
	 */
	private function tree(string $name, array $files): string
	{
		$root = sys_get_temp_dir() . '/rewrite-syntax-' . $name . '-' . bin2hex(random_bytes(4));
		mkdir($root, 0777, true);
		foreach ($files as $path => $code) {
			file_put_contents($root . '/' . $path, $code);
		}
		$out = $root . '-out';

		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg(dirname(__DIR__, 4) . '/bin/rewrite-syntax.php') .
				' ' .
				escapeshellarg($root) .
				' ' .
				escapeshellarg($out) .
				' 2>&1',
			$lines,
			$status,
		);
		self::assertSame(0, $status, implode("\n", $lines));
		return $out;
	}
}
