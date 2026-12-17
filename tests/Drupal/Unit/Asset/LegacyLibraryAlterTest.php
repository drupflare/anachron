<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Asset;

use Drupflare\Anachron\Drupal\Asset\LegacyLibraryAlter;
use PHPUnit\Framework\TestCase;

final class LegacyLibraryAlterTest extends TestCase
{
	private const PATH = 'core/modules/example';

	private function library(): array
	{
		return [
			'version' => '1.0',
			'js' => ['js/example.js' => []],
			'css' => [
				'base' => ['base/example.css' => []],
				'theme' => ['css/example.css' => []],
			],
			'dependencies' => ['core/drupal', 'example/other'],
			'header' => true,
		];
	}

	public function testAnAlterThatChangesNothingLeavesTheLibraryAsItWas(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {});
		self::assertSame(['example' => $this->library()], $libraries);
	}

	public function testVersionChangesAndKeysOutsideTheFourAreKept(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['version'] = '2.0';
		});
		self::assertSame('2.0', $libraries['example']['version']);
		self::assertTrue($libraries['example']['header']);
		self::assertSame(['js/example.js' => []], $libraries['example']['js']);
	}

	public function testAFileAddedWithAnAbsolutePathIsKeptAbsolute(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['js']['sites/all/example.js'] = [];
		});
		self::assertSame(
			['js/example.js' => [], '/sites/all/example.js' => []],
			$libraries['example']['js'],
		);
	}

	public function testAFileAddedInsideTheModuleStaysRelative(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['js'][self::PATH . '/js/more.js'] = [];
		});
		self::assertSame(['js/example.js' => [], 'js/more.js' => []], $libraries['example']['js']);
	}

	public function testExistingCssKeepsItsCategoryAndANewFileGoesToTheme(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['css']['sites/all/new.css'] = [];
		});
		self::assertSame(
			[
				'base' => ['base/example.css' => []],
				'theme' => ['css/example.css' => [], '/sites/all/new.css' => []],
			],
			$libraries['example']['css'],
		);
	}

	public function testDependenciesRoundTripAsModuleAndName(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['dependencies'][] = ['system', 'jquery'];
		});
		self::assertSame(
			['core/drupal', 'example/other', 'system/jquery'],
			$libraries['example']['dependencies'],
		);
	}

	public function testADependencyThatIsNotAPairKeepsTheDrupalElevenValue(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['example']['dependencies'] = [['only-one']];
		});
		self::assertSame(['core/drupal', 'example/other'], $libraries['example']['dependencies']);
	}

	public function testAKeyTheAlterRemovesIsRemoved(): void
	{
		$libraries = ['example' => $this->library()];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			unset($legacy['example']['version']);
		});
		self::assertArrayNotHasKey('version', $libraries['example']);
	}

	public function testALibraryTheAlterAddsIsConverted(): void
	{
		$libraries = [];
		LegacyLibraryAlter::run($libraries, 'example', self::PATH, static function (
			array &$legacy,
		): void {
			$legacy['added'] = ['version' => '3', 'js' => ['sites/all/added.js' => []]];
		});
		self::assertSame(
			['version' => '3', 'js' => ['/sites/all/added.js' => []]],
			$libraries['added'],
		);
	}
}
