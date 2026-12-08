<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class CommonTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	public function testRenderDoesNotCallShow(): void
	{
		$renderer = $this->container->get('renderer');
		self::assertInstanceOf(RendererInterface::class, $renderer);

		// show() silences its deprecation with @ so phpunit never sees it
		$deprecations = [];
		set_error_handler(static function (int $errno, string $message) use (&$deprecations): bool {
			if ($errno === E_USER_DEPRECATED) {
				$deprecations[] = $message;
			}
			return true;
		});
		$element = ['#markup' => 'hello'];
		try {
			$renderer->executeInRenderContext(new RenderContext(), function () use (
				&$element,
			): void {
				self::assertSame('hello', (string) render($element));
			});
		} finally {
			restore_error_handler();
		}

		self::assertSame([], $deprecations);
	}

	public function testDrupalQueueGetReturnsADrupalElevenQueue(): void
	{
		$queue = \DrupalQueue::get('anachron_queue_test');
		$queue->createItem(['fid' => 7]);

		self::assertSame(1, $queue->numberOfItems());
		$queue->deleteQueue();
		self::assertSame(0, \DrupalQueue::get('anachron_queue_test')->numberOfItems());
	}

	public function testDrupalParseInfoFileReadsADrupalSevenInfoFile(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'info');
		file_put_contents($file, "name = Example\nfiles[] = a.inc\nfiles[] = b.inc\n");

		self::assertSame(
			['name' => 'Example', 'files' => ['a.inc', 'b.inc']],
			drupal_parse_info_file($file),
		);
		unlink($file);
		self::assertSame([], drupal_parse_info_file($file));
	}

	public function testAMissingInfoFileIsReadFromTheInfoYmlBesideIt(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'info') . '.info';
		file_put_contents(
			"$file.yml",
			"name: Example\ntype: module\ndependencies:\n  - drupal:node\n  - views\n",
		);

		self::assertSame(
			['name' => 'Example', 'dependencies' => ['node', 'views']],
			drupal_parse_info_file($file),
		);
		unlink("$file.yml");
		self::assertSame([], drupal_parse_info_file($file));
	}

	public function testTheInfoOfTheDrupalElevenStandardProfileAnswersTheDrupalSevenProfilePath(): void
	{
		$info = drupal_parse_info_file('profiles/standard/standard.info');

		self::assertSame('Standard', $info['name']);
		self::assertContains('node', $info['dependencies']);
		self::assertArrayNotHasKey('install', $info);
		self::assertArrayNotHasKey('type', $info);
		self::assertSame(
			[],
			drupal_parse_info_file('profiles/no_such_profile/no_such_profile.info'),
		);
	}

	public function testUserPermissionGetModulesMapsEachPermissionToItsModule(): void
	{
		$this->container->get('module_installer')->install(['user']);

		self::assertSame('user', user_permission_get_modules()['administer permissions']);
	}

	public function testRenderTwiceReturnsTheSameMarkup(): void
	{
		$renderer = $this->container->get('renderer');
		self::assertInstanceOf(RendererInterface::class, $renderer);

		$element = ['#markup' => 'hello'];
		$second = '';
		$renderer->executeInRenderContext(new RenderContext(), function () use (
			&$element,
			&$second,
		): void {
			render($element);
			$second = (string) render($element);
		});

		self::assertSame('hello', $second);
	}
}
