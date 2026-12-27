<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla;

use Drupflare\Anachron\Joomla\Rewrite\Joomla3Manifest;
use Drupflare\Anachron\Joomla\Rewrite\JoomlaVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JoomlaVersionTest extends TestCase
{
	/**
	 * @return array<string, array{string, bool, string}>
	 */
	public static function sources(): array
	{
		return [
			'installer maximum' => [
				"<?php class S { protected \$maximumJoomlaVersion = '3.99'; }",
				false,
				"<?php class S { protected \$maximumJoomlaVersion = '99'; }",
			],
			'installer maximum, double quotes, public' => [
				'<?php class S { public $maximumJoomlaVersion = "3.9"; }',
				true,
				"<?php class S { public \$maximumJoomlaVersion = '99'; }",
			],
			'a read of the maximum stays' => [
				'<?php $this->maximumJoomlaVersion = "3";',
				false,
				'<?php $this->maximumJoomlaVersion = "3";',
			],
			'JVERSION read in a Joomla 3 package' => [
				"<?php version_compare(JVERSION, '3.0', '>=');",
				true,
				"<?php version_compare('3.10.12', '3.0', '>=');",
			],
			'JVERSION read outside a Joomla 3 package stays' => [
				"<?php version_compare(JVERSION, '3.0', '>=');",
				false,
				"<?php version_compare(JVERSION, '3.0', '>=');",
			],
			'JVERSION as a class constant stays' => [
				'<?php $x = Version::JVERSION;',
				true,
				'<?php $x = Version::JVERSION;',
			],
			'JVERSION as a member stays' => [
				'<?php $x = $v->JVERSION;',
				true,
				'<?php $x = $v->JVERSION;',
			],
			'JVERSION declared as a constant stays' => [
				"<?php const JVERSION = '3';",
				true,
				"<?php const JVERSION = '3';",
			],
			'JVERSION called as a function stays' => [
				'<?php JVERSION();',
				true,
				'<?php JVERSION();',
			],
			'JVERSION in a string and a comment stays' => [
				"<?php define('JVERSION', '3'); // JVERSION",
				true,
				"<?php define('JVERSION', '3'); // JVERSION",
			],
		];
	}

	#[DataProvider('sources')]
	public function testRewritesTheInstallerMaximumAndTheVersionReads(
		string $source,
		bool $joomla3,
		string $expected,
	): void {
		self::assertSame($expected, (new JoomlaVersion())->rewrite($source, $joomla3));
	}

	public function testOnlyAManifestWithNoNamespaceOrAVersionThreeCountsAsJoomla3(): void
	{
		self::assertTrue(
			Joomla3Manifest::isJoomla3('<extension type="component" version="3.0"></extension>'),
		);
		self::assertTrue(
			Joomla3Manifest::isJoomla3('<extension type="module" version="3.*"></extension>'),
		);
		self::assertTrue(Joomla3Manifest::isJoomla3('<extension type="plugin"></extension>'));
		self::assertFalse(Joomla3Manifest::isJoomla3('<extension version="4.0"></extension>'));
		self::assertFalse(
			Joomla3Manifest::isJoomla3(
				'<extension version="4.0"><namespace path="src">Foo</namespace></extension>',
			),
		);
		self::assertTrue(
			Joomla3Manifest::isJoomla3(
				'<extension><!-- <namespace path="src">Foo</namespace> --></extension>',
			),
		);
	}

	public function testAFileTakesTheNearestManifestAboveIt(): void
	{
		$manifests = ['' => false, 'mod' => true];

		self::assertTrue(Joomla3Manifest::governs($manifests, 'mod/helper.php'));
		self::assertTrue(Joomla3Manifest::governs($manifests, 'mod/sub/z.php'));
		self::assertFalse(Joomla3Manifest::governs($manifests, 'other/y.php'));
		self::assertFalse(Joomla3Manifest::governs([], 'anything/at/all.php'));
	}
}
