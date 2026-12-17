<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyIncludeRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyIncludeRewriterTest extends TestCase
{
	public function testEachKeywordWithAndWithoutParenthesesBecomesTrue(): void
	{
		foreach (['require', 'require_once', 'include', 'include_once'] as $keyword) {
			self::assertSame(
				"<?php\n\$a = true;\n",
				(new LegacyIncludeRewriter())->rewrite(
					"<?php\n\$a = {$keyword} DRUPAL_ROOT . '/includes/locale.inc';\n",
				),
			);
			self::assertSame(
				"<?php\n\$a = true;\n",
				(new LegacyIncludeRewriter())->rewrite(
					"<?php\n\$a = {$keyword}(DRUPAL_ROOT . '/includes/locale.inc');\n",
				),
			);
		}
	}

	public function testBothQuoteStylesAndTheDottedNamesMatch(): void
	{
		self::assertSame(
			"<?php\ntrue;\ntrue;\ntrue;\n",
			(new LegacyIncludeRewriter())->rewrite(
				"<?php\n" .
					"require_once DRUPAL_ROOT . '/includes/locale.inc';\n" .
					"require_once DRUPAL_ROOT . \"/includes/locale.inc\";\n" .
					"require_once(DRUPAL_ROOT . \"/includes/file.mimetypes.inc\");\n",
			),
		);
		self::assertSame(
			"<?php\ntrue;\n",
			(new LegacyIncludeRewriter())->rewrite(
				"<?php\nrequire_once DRUPAL_ROOT . '/includes/install.core.inc';\n",
			),
		);
	}

	public function testAMultiLineStatementKeepsItsLineCount(): void
	{
		$code = "<?php\nrequire_once(\n\tDRUPAL_ROOT .\n\t'/includes/locale.inc'\n);\n\$x = 1;\n";
		$rewritten = (new LegacyIncludeRewriter())->rewrite($code);

		self::assertSame("<?php\ntrue\n\n\n;\n\$x = 1;\n", $rewritten);
		self::assertSame(substr_count($code, "\n"), substr_count($rewritten, "\n"));
	}

	public function testAnUnknownIncludeAndAModulePathAreLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"require DRUPAL_ROOT . '/includes/xmlrpc.inc';\n" .
			"require DRUPAL_ROOT . '/modules/node/node.module';\n" .
			"require DRUPAL_ROOT . \$path;\n";

		self::assertSame($code, (new LegacyIncludeRewriter())->rewrite($code));
	}

	public function testARequireInsideAStringOrCommentIsLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"// require DRUPAL_ROOT . '/includes/locale.inc';\n" .
			"\$s = \"require DRUPAL_ROOT . '/includes/locale.inc';\";\n" .
			"/* include DRUPAL_ROOT . '/includes/common.inc'; */\n";

		self::assertSame($code, (new LegacyIncludeRewriter())->rewrite($code));
	}

	public function testTheRewrittenSourceParses(): void
	{
		$code =
			"<?php\n" .
			"function globalredirect_boot() {\n" .
			"\trequire_once(DRUPAL_ROOT . '/includes/locale.inc');\n" .
			"\tinclude DRUPAL_ROOT . \"/includes/file.mimetypes.inc\";\n" .
			"\treturn include_once(DRUPAL_ROOT . '/includes/path.inc') ? 1 : 0;\n" .
			"}\n";
		$rewritten = (new LegacyIncludeRewriter())->rewrite($code);

		self::assertStringNotContainsString('/includes/', $rewritten);
		token_get_all($rewritten, TOKEN_PARSE);
		self::assertTrue(true);
	}
}
