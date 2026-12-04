<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\TestCase;

final class FilesAutoloaderTest extends TestCase
{
	public function testAClassFromAModuleEnabledAfterTheFirstLookupIsFound(): void
	{
		$dir = sys_get_temp_dir() . '/anachron-autoload-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents("$dir/a.inc", "<?php\nclass AnachronAutoloadFirstModule {}\n");
		file_put_contents("$dir/b.inc", "<?php\nclass AnachronAutoloadEnabledLater {}\n");

		$before = new ContainerBuilder();
		$before->setParameter('files_autoload_registry', [
			'AnachronAutoloadFirstModule' => "$dir/a.inc",
		]);
		\Drupal::setContainer($before);
		self::assertTrue(class_exists('AnachronAutoloadFirstModule'));

		$after = new ContainerBuilder();
		$after->setParameter('files_autoload_registry', [
			'AnachronAutoloadFirstModule' => "$dir/a.inc",
			'AnachronAutoloadEnabledLater' => "$dir/b.inc",
		]);
		\Drupal::setContainer($after);
		self::assertTrue(class_exists('AnachronAutoloadEnabledLater'));

		unlink("$dir/a.inc");
		unlink("$dir/b.inc");
		rmdir($dir);
	}
}
