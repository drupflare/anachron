<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyDbSelectRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyDbSelectRewriterTest extends TestCase
{
	public function testAPlainSelectOnTheDefaultConnectionBecomesDbSelect(): void
	{
		self::assertSame(
			"<?php\ndb_select('node');\ndb_select('node', 'n');\ndb_select('node', 'n', \$o);\n",
			(new LegacyDbSelectRewriter())->rewrite(
				"<?php\nDatabase::getConnection()->select('node');\n" .
					"Database::getConnection()->select('node', 'n');\n" .
					"Database::getConnection()->select('node', 'n', \$o);\n",
			),
		);
	}

	public function testATargetAndKeyBecomeOptionsOfTheSameCall(): void
	{
		self::assertSame(
			"<?php\ndb_select('node', null, ['target' => 'slave', 'key' => null]);\n" .
				"db_select('node', 'n', ['target' => \$t, 'key' => \$k]);\n" .
				"db_select('node', 'n', [...(\$o), 'target' => 'slave', 'key' => 'other']);\n",
			(new LegacyDbSelectRewriter())->rewrite(
				"<?php\nDatabase::getConnection('slave')->select('node');\n" .
					"Database::getConnection(\$t, \$k)->select('node', 'n');\n" .
					"Database::getConnection('slave', 'other')->select('node', 'n', \$o);\n",
			),
		);
	}

	public function testTheViewsCallKeepsItsChain(): void
	{
		self::assertSame(
			"<?php\n\$query = db_select(\$this->base_table, \$this->base_table, " .
				"[...(\$options), 'target' => \$target, 'key' => \$key])\n" .
				"      ->addTag('views')\n      ->addTag('views_' . \$this->view->name);\n",
			(new LegacyDbSelectRewriter())->rewrite(
				"<?php\n\$query = Database::getConnection(\$target, \$key)\n" .
					"      ->select(\$this->base_table, \$this->base_table, \$options)\n" .
					"      ->addTag('views')\n      ->addTag('views_' . \$this->view->name);\n",
			),
		);
	}

	public function testAFullyQualifiedGlobalNameIsRewrittenToo(): void
	{
		self::assertSame(
			"<?php\ndb_select('node');\n",
			(new LegacyDbSelectRewriter())->rewrite(
				"<?php\n\\Database::getConnection()->select('node');\n",
			),
		);
	}

	public function testOtherClassesAndCallsAreLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"\\Drupal\\Core\\Database\\Database::getConnection()->select('node');\n" .
			"Foo::getConnection()->select('node');\n" .
			"Database::getConnection()->query('SELECT 1');\n" .
			"Database::getConnection()->select();\n" .
			"Database::getConnection(1, 2, 3)->select('node');\n" .
			"Database::getConnection('a',)->select('node');\n" .
			"Database::getConnection(target: 'a')->select('node');\n" .
			"Database::getConnection()->select('node', 'n', 1, 2);\n" .
			"Database::getConnection()->select(...\$args);\n" .
			"\$db = Database::getConnection();\n";
		self::assertSame($code, (new LegacyDbSelectRewriter())->rewrite($code));
	}

	public function testACallWithACommentInsideIsLeftAsWritten(): void
	{
		$code =
			"<?php\nDatabase::getConnection() // the default\n" .
			"  ->select('node');\n" .
			"Database::getConnection()->select('node', 'n', [/* none */]);\n";
		self::assertSame($code, (new LegacyDbSelectRewriter())->rewrite($code));
	}
}
