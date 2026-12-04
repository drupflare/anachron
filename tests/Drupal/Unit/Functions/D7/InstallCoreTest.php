<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

final class InstallCoreTest extends TestCase
{
	public function testInstallFindLocalesAlwaysOffersEnglish(): void
	{
		$locales = install_find_locales('anachron_no_such_profile');
		self::assertCount(1, $locales);
		self::assertSame('en', $locales[0]->name);
		self::assertSame('en', $locales[0]->langcode);
	}
}
