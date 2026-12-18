<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyImportRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyImportRewriterTest extends TestCase
{
	private function rewrite(string $code, array &$refused = []): string
	{
		return (new LegacyImportRewriter())->rewrite($code, $refused);
	}

	private function assertPhpLints(string $code): void
	{
		$file = tempnam(sys_get_temp_dir(), 'lint');
		file_put_contents($file, $code);
		exec(
			escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1',
			$output,
			$status,
		);
		unlink($file);
		$this->assertSame(0, $status, implode("\n", $output));
	}

	public function testImportWithoutAliasGetsShortNameAlias(): void
	{
		$code =
			"<?php\nuse Drupal\\Component\\Utility\\Unicode;\nfunction f(\$t) { return Unicode::strtolower(\$t); }\n";

		$out = $this->rewrite($code);

		$this->assertSame(
			"<?php\nuse Drupflare\\Anachron\\Drupal\\Compat\\Unicode as Unicode;\nfunction f(\$t) { return Unicode::strtolower(\$t); }\n",
			$out,
		);
		$this->assertPhpLints($out);
	}

	public function testRemovedSymfonyEventClassesAreImportedUnderTheirOldNames(): void
	{
		$code =
			"<?php\nuse Symfony\\Component\\HttpKernel\\Event\\FilterControllerEvent;\nuse Symfony\\Component\\HttpKernel\\Event\\GetResponseEvent;\nfunction f(FilterControllerEvent \$a, GetResponseEvent \$b) {}\n";

		$out = $this->rewrite($code);

		$this->assertSame(
			"<?php\nuse Symfony\\Component\\HttpKernel\\Event\\ControllerEvent as FilterControllerEvent;\nuse Symfony\\Component\\HttpKernel\\Event\\RequestEvent as GetResponseEvent;\nfunction f(FilterControllerEvent \$a, GetResponseEvent \$b) {}\n",
			$out,
		);
		$this->assertPhpLints($out);
	}

	public function testTheRenamedConfigurablePluginInterfaceIsImportedUnderItsOldName(): void
	{
		$code =
			"<?php\nuse Drupal\\Component\\Plugin\\ConfigurablePluginInterface;\nclass A implements ConfigurablePluginInterface {}\n";

		$out = $this->rewrite($code);

		$this->assertSame(
			"<?php\nuse Drupal\\Component\\Plugin\\ConfigurableInterface as ConfigurablePluginInterface;\nclass A implements ConfigurablePluginInterface {}\n",
			$out,
		);
	}

	public function testImportWithAliasKeepsTheAlias(): void
	{
		$code = "<?php\nuse Drupal\\Core\\Form\\ConfigFormBase as Base;\nclass A extends Base {}\n";

		$out = $this->rewrite($code);

		$this->assertSame(
			"<?php\nuse Drupflare\\Anachron\\Drupal\\Form\\LegacyConfigFormBase as Base;\nclass A extends Base {}\n",
			$out,
		);
		$this->assertPhpLints($out);
	}

	public function testFullyQualifiedNamesInCodeAreReplaced(): void
	{
		$code =
			"<?php\nfunction f(\$t) { return \\Drupal\\Component\\Utility\\Unicode::strtolower(\$t); }\nclass A extends \\Drupal\\Core\\Form\\ConfigFormBase {}\n";

		$out = $this->rewrite($code);

		$this->assertSame(
			"<?php\nfunction f(\$t) { return \\Drupflare\\Anachron\\Drupal\\Compat\\Unicode::strtolower(\$t); }\nclass A extends \\Drupflare\\Anachron\\Drupal\\Form\\LegacyConfigFormBase {}\n",
			$out,
		);
		$this->assertPhpLints($out);
	}

	public function testLineCountIsKept(): void
	{
		$code =
			"<?php\n\nuse Drupal\\Component\\Utility\\Unicode;\n\n\$a = Unicode::strlen('x');\n\\Drupal\\Core\\Form\\ConfigFormBase::class;\n";

		$out = $this->rewrite($code);

		$this->assertSame(substr_count($code, "\n"), substr_count($out, "\n"));
	}

	public function testStringAndCommentAreLeftAlone(): void
	{
		$code =
			"<?php\n// Drupal\\Component\\Utility\\Unicode is gone\n\$s = 'Drupal\\Component\\Utility\\Unicode';\n\$t = \"\\\\Drupal\\\\Core\\\\Form\\\\ConfigFormBase\";\n";

		$this->assertSame($code, $this->rewrite($code));
	}

	public function testUnrelatedImportsAreLeftAlone(): void
	{
		$code =
			"<?php\nuse Drupal\\Core\\Url;\nuse Drupal\\Component\\Utility\\NestedArray;\n\$u = \\Drupal\\Core\\Url::fromRoute('x');\n";

		$this->assertSame($code, $this->rewrite($code));
	}

	public function testClosureUseIsLeftAlone(): void
	{
		$code =
			"<?php\n\$f = function () use (\$x) { return \\Drupal\\Component\\Utility\\Unicode::strlen(\$x); };\n";

		$out = $this->rewrite($code);

		$this->assertStringContainsString('use ($x)', $out);
		$this->assertStringContainsString(
			'\\Drupflare\\Anachron\\Drupal\\Compat\\Unicode::strlen',
			$out,
		);
	}

	public function testSourceDeclaringAReplacedClassIsRefused(): void
	{
		$code = "<?php\nnamespace X;\n\nclass ConfigFormBase {}\n";
		$refused = [];

		$out = $this->rewrite($code, $refused);

		$this->assertSame($code, $out);
		$this->assertSame(
			[['line' => 4, 'reason' => 'declares its own class ConfigFormBase']],
			$refused,
		);
	}

	public function testNothingToRewriteReturnsTheInput(): void
	{
		$code = "<?php\necho 'hello';\n";

		$this->assertSame($code, $this->rewrite($code));
	}
}
