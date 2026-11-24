<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Reset;

use Drupal\Core\Asset\LibraryDiscoveryCollector;
use Drupflare\Anachron\Drupal\Asset\RetrofitLibraryDiscovery;
use PHPUnit\Framework\TestCase;

final class RetrofitLibraryDiscoveryResetTest extends TestCase
{
	protected function setUp(): void
	{
		foreach (
			[
				'CSS_SYSTEM' => -100,
				'CSS_LAYOUT' => 100,
				'CSS_DEFAULT' => 0,
				'CSS_THEME' => 200,
				'CSS_AGGREGATE_DEFAULT' => 0,
				'CSS_AGGREGATE_THEME' => 100,
				'JS_LIBRARY' => -100,
			]
			as $name => $value
		) {
			if (!defined($name)) {
				define($name, $value);
			}
		}
	}

	public function testResetDropsTheLibrariesALegacyRequestRegistered(): void
	{
		$inner = $this->createMock(LibraryDiscoveryCollector::class);
		$inner->expects(self::once())->method('reset');
		$discovery = new RetrofitLibraryDiscovery($inner);
		$discovery->setRetrofitLibrary('a', ['css' => ['a.css' => []]]);
		self::assertNotFalse($discovery->getLibraryByName('retrofit', 'a'));

		$discovery->reset();

		self::assertFalse($discovery->getLibraryByName('retrofit', 'a'));
		self::assertSame([], $discovery->getLibrariesByExtension('retrofit'));
	}

	public function testTwoRequestsDoNotAccumulateTheSameStylesheet(): void
	{
		$discovery = new RetrofitLibraryDiscovery(
			$this->createMock(LibraryDiscoveryCollector::class),
		);
		foreach ([1, 2] as $_request) {
			$discovery->setRetrofitLibrary('a', ['css' => ['a.css' => []]]);
			$discovery->reset();
			$discovery->setRetrofitLibrary('a', ['css' => ['a.css' => []]]);
		}
		self::assertCount(1, $discovery->getLibraryByName('retrofit', 'a')['css']);
	}
}
