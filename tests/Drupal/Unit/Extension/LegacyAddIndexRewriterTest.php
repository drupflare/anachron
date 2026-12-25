<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyAddIndexRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyAddIndexRewriterTest extends TestCase
{
	public function testAThreeArgumentAddIndexGetsTheSpecAsAFourthArgument(): void
	{
		self::assertSame(
			"<?php\n\$schema->addIndex(\$t, 'n', ['f'], db_index_spec(\$t, ['f']));\n" .
				"\$this->connection->schema()->addIndex(\$db['table'], \$db['column'], " .
				"array(\$db['column']), db_index_spec(\$db['table'], array(\$db['column'])));\n",
			(new LegacyAddIndexRewriter())->rewrite(
				"<?php\n\$schema->addIndex(\$t, 'n', ['f']);\n" .
					"\$this->connection->schema()->addIndex(\$db['table'], \$db['column'], " .
					"array(\$db['column']));\n",
			),
		);
	}

	public function testTheMethodNameIsMatchedWithoutCase(): void
	{
		self::assertSame(
			"<?php\n\$s->addindex(\$t, 'n', ['f'], db_index_spec(\$t, ['f']));\n",
			(new LegacyAddIndexRewriter())->rewrite("<?php\n\$s->addindex(\$t, 'n', ['f']);\n"),
		);
	}

	public function testACallWithTheSpecAlreadyIsLeftAlone(): void
	{
		$code = "<?php\n\$s->addIndex(\$t, 'n', \$f, \$spec);\n\$s->addIndex(\$t, 'n');\n";
		self::assertSame($code, (new LegacyAddIndexRewriter())->rewrite($code));
	}

	public function testOtherNamesAndCallKindsAreLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"\$s->addIndexes(\$t, 'n', ['f']);\n" .
			"addIndex(\$t, 'n', ['f']);\n" .
			"Foo::addIndex(\$t, 'n', ['f']);\n" .
			"\$s->addIndex(\$t, ...\$rest);\n" .
			"\$s->addIndex(...\$args);\n" .
			"\$s->addIndex(table: \$t, name: 'n', fields: ['f']);\n" .
			"\$s->addIndex(\$t, 'n', ['f'],);\n" .
			"\$s->addIndex(\$t, 'n', ['f'], );\n";
		self::assertSame($code, (new LegacyAddIndexRewriter())->rewrite($code));
	}

	public function testAFunctionCallInTheTableOrFieldsIsLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"\$s->addIndex(table_name(), 'n', ['f']);\n" .
			"\$s->addIndex(\$t, 'n', fields_for(\$t));\n" .
			"\$s->addIndex(\$t, 'n', new Fields());\n" .
			"\$s->addIndex(\$t, 'n', array(\$f->list()));\n";
		self::assertSame($code, (new LegacyAddIndexRewriter())->rewrite($code));
	}

	public function testACallWithACommentInsideIsLeftAsWritten(): void
	{
		$code = "<?php\n\$s->addIndex(\$t, /* the name */ 'n', ['f']);\n";
		self::assertSame($code, (new LegacyAddIndexRewriter())->rewrite($code));
	}
}
