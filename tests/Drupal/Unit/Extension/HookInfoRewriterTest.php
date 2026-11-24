<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\HookInfoRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyHookInfo;
use PHPUnit\Framework\TestCase;

final class HookInfoRewriterTest extends TestCase
{
	public function testAScalarEntryBecomesAnArrayWithAnEmptyGroup(): void
	{
		self::assertSame(
			['a' => ['group' => 'g'], 'b' => ['group' => ''], 'c' => ['x' => 1, 'group' => '']],
			LegacyHookInfo::normalise(['a' => ['group' => 'g'], 'b' => '', 'c' => ['x' => 1]]),
		);
		self::assertSame([], LegacyHookInfo::normalise(null));
	}

	public function testTheRewrittenFunctionAnswersWhatTheOriginalDidInTheNewShape(): void
	{
		$code =
			"<?php\nfunction fixture_one_hook_info() {\n\treturn array('x' => array('group' => 'g'), 'y' => '');\n}\n";
		$rewritten = (new HookInfoRewriter())->rewrite($code);

		self::assertStringContainsString(
			'function fixture_one_hook_info_unnormalised()',
			$rewritten,
		);
		eval(substr($rewritten, strlen('<?php')));
		self::assertSame(
			['x' => ['group' => 'g'], 'y' => ['group' => '']],
			fixture_one_hook_info(),
		);
		self::assertSame(
			['x' => ['group' => 'g'], 'y' => ''],
			fixture_one_hook_info_unnormalised(),
		);
	}

	public function testAFileWithoutTheFunctionComesBackUnchanged(): void
	{
		$code = "<?php\nfunction a_hook_infos() {}\nclass C { function z_hook_info() {} }\n";
		self::assertSame($code, (new HookInfoRewriter())->rewrite($code));
	}

	public function testAFileThatEndsOutsidePhpGetsTheWrapperInsideAPhpBlock(): void
	{
		$code = "<?php\nfunction fixture_two_hook_info() { return array(); }\n?>\n";
		$rewritten = (new HookInfoRewriter())->rewrite($code);
		self::assertSame(0, $this->lint($rewritten));
	}

	private function lint(string $code): int
	{
		$file = tempnam(sys_get_temp_dir(), 'anachron-hookinfo-');
		file_put_contents($file, $code);
		exec(
			escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1',
			$output,
			$status,
		);
		unlink($file);
		return $status;
	}
}
