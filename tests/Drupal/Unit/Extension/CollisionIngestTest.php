<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\CollisionIngest;
use PHPUnit\Framework\TestCase;

final class CollisionIngestTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$base = sys_get_temp_dir() . '/anachron-ingest-test-' . bin2hex(random_bytes(4));
		mkdir($base . '/tests', 0777, true);
		$this->dir = (string) realpath($base);
		file_put_contents(
			$this->dir . '/anachron_views.module',
			"<?php\nfunction views_theme() {}\n",
		);
		file_put_contents($this->dir . '/tests/views.test', "<?php\nfunction views_theme() {}\n");
	}

	protected function tearDown(): void
	{
		unlink($this->dir . '/tests/views.test');
		unlink($this->dir . '/anachron_views.module');
		rmdir($this->dir . '/tests');
		rmdir($this->dir);
	}

	public function testRenamesTheCollidingFunctionsInPlaceAndLeavesTestsAlone(): void
	{
		$report = CollisionIngest::apply($this->dir, ['views_theme']);
		self::assertSame(
			"<?php\nfunction anachron_views_theme() {}\n",
			file_get_contents($this->dir . '/anachron_views.module'),
		);
		self::assertSame(
			"<?php\nfunction views_theme() {}\n",
			file_get_contents($this->dir . '/tests/views.test'),
		);
		self::assertSame(['declaration'], array_column($report['renamed'], 'kind'));
		self::assertSame([], $report['refused']);
	}

	public function testDeclaredListsTheModulesOwnFunctionsAndNotNestedModulesOrMethods(): void
	{
		mkdir($this->dir . '/modules/nested', 0777, true);
		file_put_contents($this->dir . '/modules/nested/views_nested.info', "name = Nested\n");
		file_put_contents(
			$this->dir . '/modules/nested/views_nested.module',
			"<?php\nfunction views_nested_menu() {}\n",
		);
		file_put_contents(
			$this->dir . '/anachron_views.install',
			"<?php\nfunction views_schema() {}\nfunction views_ui_menu() {}\nfunction image_views_data() {}\nclass views_thing {\n\tfunction views_method() {}\n}\n",
		);
		try {
			$declared = CollisionIngest::declared($this->dir, ['views', 'views_ui']);
		} finally {
			unlink($this->dir . '/modules/nested/views_nested.info');
			unlink($this->dir . '/modules/nested/views_nested.module');
			rmdir($this->dir . '/modules/nested');
			rmdir($this->dir . '/modules');
			unlink($this->dir . '/anachron_views.install');
		}
		sort($declared);

		self::assertSame(['views_schema', 'views_theme', 'views_ui_menu'], $declared);
	}

	public function testAModuleWithNoCollidingNameIsNotChanged(): void
	{
		$before = file_get_contents($this->dir . '/anachron_views.module');
		$report = CollisionIngest::apply($this->dir, ['views_get_view']);
		self::assertSame($before, file_get_contents($this->dir . '/anachron_views.module'));
		self::assertSame([], $report['renamed']);
	}
}
