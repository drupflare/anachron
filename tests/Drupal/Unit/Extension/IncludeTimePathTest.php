<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\IncludeTimePath;
use PHPUnit\Framework\TestCase;

final class IncludeTimePathTest extends TestCase
{
	public function testTheDirectoryOfTheFileBeingIncludedIsTheAnswerRelativeToTheRoot(): void
	{
		$trace = [
			['file' => '/site/core/lib/Drupal/Core/Extension/ModuleHandler.php'],
			['file' => '/site/modules/custom/apps/apps.module'],
		];
		self::assertSame('modules/custom/apps', IncludeTimePath::find('apps', $trace, '/site'));
	}

	public function testAnExtensionAtTheRootAnswersTheEmptyPath(): void
	{
		self::assertSame('', IncludeTimePath::find('x', [['file' => '/site/x.module']], '/site/'));
	}

	public function testAFrameOfAnotherExtensionOrANonExtensionFileIsSkipped(): void
	{
		$trace = [
			['file' => '/site/modules/appsextra/appsextra.module'],
			['file' => '/site/modules/apps/apps.txt'],
			['line' => 3],
		];
		self::assertNull(IncludeTimePath::find('apps', $trace, '/site'));
	}

	public function testAFileOutsideTheRootAnswersNullSoTheCallerFallsBackToTheResolver(): void
	{
		self::assertNull(IncludeTimePath::find('x', [['file' => '/other/x/x.module']], '/site'));
	}
}
