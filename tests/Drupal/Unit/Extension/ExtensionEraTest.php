<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\ExtensionEra;
use PHPUnit\Framework\TestCase;

final class ExtensionEraTest extends TestCase
{
	/**
	 * @param string[] $files
	 * @param array<string, string> $bodies
	 */
	private static function era(array $files, array $bodies = []): ExtensionEra
	{
		return new ExtensionEra($files, static fn(string $f): string => $bodies[$f] ?? '');
	}

	public function testMarksEveryFileOfARootDrupalSevenExtension(): void
	{
		$era = self::era(['d7.info', 'd7.module', 'd7.install']);
		self::assertTrue($era->of('d7.module'));
		self::assertTrue($era->of('d7.install'));
	}

	public function testCountsALooseFileOfAnAllSevenTreeAsDrupalSeven(): void
	{
		$era = self::era(['d7/d7.info', 'd7/d7.module']);
		self::assertNull($era->of('loose.php'));
		self::assertTrue($era->drupalSeven('loose.php'));
	}

	public function testGivesANestedDrupalSevenModuleInsideADrupalTenProfileItsOwnEra(): void
	{
		$era = self::era([
			'profile/profile.info.yml',
			'profile/profile.module',
			'profile/modules/old/old.info',
			'profile/modules/old/old.module',
		]);
		self::assertTrue($era->of('profile/modules/old/old.module'));
		self::assertFalse($era->of('profile/profile.module'));
		self::assertFalse($era->of('profile/themes/t/t.theme'));
	}

	public function testReadsAnInfoBesideItsGeneratedInfoYmlAsDrupalSevenInEitherOrder(): void
	{
		self::assertTrue(self::era(['m/m.info', 'm/m.info.yml'])->of('m/m.module'));
		self::assertTrue(self::era(['m/m.info.yml', 'm/m.info'])->of('m/m.module'));
		self::assertFalse(self::era(['m/m.info.yml'])->of('m/m.module'));
	}

	public function testGivesALooseFileOfAMixedTreeNoEraSoItIsNotDrupalSeven(): void
	{
		$era = self::era(['d7/d7.info', 'd10/d10.info.yml']);
		self::assertNull($era->of('loose.php'));
		self::assertFalse($era->drupalSeven('loose.php'));
	}

	public function testHasNoEraForATreeWithoutAnInfoFile(): void
	{
		$era = self::era(['x.module']);
		self::assertNull($era->of('x.module'));
		self::assertFalse($era->drupalSeven('x.module'));
	}

	public function testLeavesAsWrittenAnExtensionThatAdmitsDrupalElevenOrLaterOnly(): void
	{
		foreach (
			['^11', '^11.1', '^11 || ^12', '^12', '>=11', "'>=11'", "'^11' # eleven"]
			as $req
		) {
			$era = self::era(
				['m/m.info.yml', 'm/m.module'],
				['m/m.info.yml' => "name: M\ncore_version_requirement: $req\n"],
			);
			self::assertTrue($era->passthrough('m/m.module'), $req);
			self::assertFalse($era->of('m/m.module'), $req);
		}
	}

	public function testRewritesAnExtensionWhoseRequirementAdmitsAnOlderCoreOrIsUnreadable(): void
	{
		foreach (['^10 || ^11', '>=10', '^11 || ^10', '~11.0', '', 'x'] as $req) {
			$era = self::era(
				['m/m.info.yml', 'm/m.module'],
				['m/m.info.yml' => "core_version_requirement: $req\n"],
			);
			self::assertFalse($era->passthrough('m/m.module'), $req);
		}
		$era = self::era(['m/m.info.yml', 'm/m.module'], ['m/m.info.yml' => "name: M\n"]);
		self::assertFalse($era->passthrough('m/m.module'));
	}

	public function testADrupalSevenInfoBesideTheElevenInfoYmlIsRewrittenAsDrupalSeven(): void
	{
		$era = self::era(
			['m/m.info', 'm/m.info.yml', 'm/m.module'],
			['m/m.info.yml' => "core_version_requirement: ^11\n"],
		);
		self::assertFalse($era->passthrough('m/m.module'));
		self::assertTrue($era->of('m/m.module'));
	}

	public function testANestedOlderModuleInsideAnElevenExtensionIsRewritten(): void
	{
		$era = self::era(
			['m/m.info.yml', 'm/m.module', 'm/sub/s.info.yml', 'm/sub/s.module'],
			[
				'm/m.info.yml' => "core_version_requirement: ^11\n",
				'm/sub/s.info.yml' => "core_version_requirement: ^10 || ^11\n",
			],
		);
		self::assertTrue($era->passthrough('m/m.module'));
		self::assertFalse($era->passthrough('m/sub/s.module'));
		self::assertFalse($era->of('m/sub/s.module'));
	}

	public function testAFileOutsideEveryExtensionIsNotLeftAsWritten(): void
	{
		$era = self::era(['m/m.info.yml'], ['m/m.info.yml' => "core_version_requirement: ^11\n"]);
		self::assertFalse($era->passthrough('loose.php'));
	}
}
