<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\IncludeHooks;
use PHPUnit\Framework\TestCase;

final class IncludeHooksTest extends TestCase
{
	private const MODULE = 'include_hooks_example';

	/**
	 * @return array<string, array<string, array{module: string, file: string}>>
	 */
	private function scan(): array
	{
		return IncludeHooks::scan(
			[self::MODULE => self::MODULE],
			dirname(__DIR__, 3) . '/fixtures/retrofit',
		);
	}

	public function testAFunctionInAnIncludeFileIsAnImplementationOfTheHookAfterTheModuleName(): void
	{
		$index = $this->scan();

		self::assertSame(
			[
				'module' => self::MODULE,
				'file' => 'include_hooks_example/include_hooks_example.views.inc',
			],
			$index['views_probe']['include_hooks_example_views_probe'],
		);
		self::assertSame(
			['module' => self::MODULE, 'file' => 'include_hooks_example/include_hooks_example.inc'],
			$index['plain_probe']['include_hooks_example_plain_probe'],
		);
	}

	public function testOnlyIncludeFilesAreRead(): void
	{
		self::assertArrayNotHasKey('include_probe', $this->scan());
	}

	public function testInstallAndUpdateFunctionsAreNotHooks(): void
	{
		$index = $this->scan();

		self::assertArrayNotHasKey('install', $index);
		self::assertArrayNotHasKey('update_7001', $index);
	}

	public function testMethodsAndNestedFunctionsAreNotListed(): void
	{
		$index = $this->scan();

		self::assertArrayNotHasKey('method_probe', $index);
		self::assertArrayNotHasKey('nested_probe', $index);
	}

	public function testATestsDirectoryAndANestedModuleAreNotEntered(): void
	{
		$index = $this->scan();

		self::assertArrayNotHasKey('skipped_probe', $index);
		self::assertArrayNotHasKey('submodule_probe', $index);
	}

	public function testAMissingDirectoryGivesNothing(): void
	{
		self::assertSame([], IncludeHooks::scan(['absent' => 'absent'], sys_get_temp_dir()));
		self::assertSame([], IncludeHooks::scan([], sys_get_temp_dir()));
	}

	public function testFunctionsSeesOnlyTheTopLevelAndReadsOldSyntax(): void
	{
		$code = <<<'PHP'
		<?php
		function top_one() { $s = "x"; return "{$s}" . $s{0}; }
		class A { function method() {} }
		function &top_two() { function inner() {} }
		PHP;

		self::assertSame(['top_one', 'top_two'], IncludeHooks::functions($code));
		self::assertSame([], IncludeHooks::functions('<?php echo 1;'));
	}

	public function testAFunctionWithTheLegacyHookAttributeIsLeftToCore(): void
	{
		$code = <<<'CODE'
		<?php
		#[LegacyHook]
		function kept_out_one() {}
		#[\Drupal\Core\Hook\Attribute\LegacyHook]
		function kept_out_two() {}
		#[LegacyHook, Another(1)]
		#[Other]
		function kept_out_three() {}
		#[Other([1, 2])]
		function listed_one() {}
		function listed_two() {}
		CODE;

		self::assertSame(['listed_one', 'listed_two'], IncludeHooks::functions($code));
	}
}
