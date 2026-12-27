<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla;

use Drupflare\Anachron\Joomla\Rewrite\InstallSqlRewriter;
use PHPUnit\Framework\TestCase;

final class InstallSqlRewriterTest extends TestCase
{
	private const FIXTURES = __DIR__ . '/../../fixtures/joomla-sql';

	public function testWidgetsFixtureGetsTheImplicitDefaults(): void
	{
		$result = (new InstallSqlRewriter())->rewrite(
			file_get_contents(self::FIXTURES . '/widgets.sql'),
		);

		$this->assertSame(
			file_get_contents(self::FIXTURES . '/widgets.expected.sql'),
			$result['sql'],
		);
		$this->assertSame([], $result['unparsed']);
		$this->assertSame(
			['auto_increment', 'primary key', 'generated column'],
			array_column($result['skipped'], 'reason'),
		);
	}

	public function testRewriteIsIdempotent(): void
	{
		$rewriter = new InstallSqlRewriter();
		$once = $rewriter->rewrite(file_get_contents(self::FIXTURES . '/widgets.sql'))['sql'];
		$again = $rewriter->rewrite($once);

		$this->assertSame($once, $again['sql']);
		$this->assertSame([], $again['defaults']);
	}

	public function testExistingDefaultIsKept(): void
	{
		$sql = "CREATE TABLE `t` (`d` date NOT NULL DEFAULT '2001-02-03', `z` date NOT NULL);";
		$result = (new InstallSqlRewriter())->rewrite($sql);

		$this->assertSame(
			"CREATE TABLE `t` (`d` date NOT NULL DEFAULT '2001-02-03', " .
				"`z` date DEFAULT '0000-00-00' NOT NULL);",
			$result['sql'],
		);
	}

	public function testInlinePrimaryKeyIsLeftAlone(): void
	{
		$result = (new InstallSqlRewriter())->rewrite(
			'CREATE TABLE `t` (`id` int NOT NULL PRIMARY KEY, `n` int NOT NULL);',
		);

		$this->assertSame(
			'CREATE TABLE `t` (`id` int NOT NULL PRIMARY KEY, `n` int DEFAULT 0 NOT NULL);',
			$result['sql'],
		);
		$this->assertSame(
			[['table' => 't', 'column' => 'id', 'reason' => 'primary key']],
			$result['skipped'],
		);
	}

	public function testQuotedNamesStringsAndCommentsDoNotShiftInsertions(): void
	{
		$sql =
			"CREATE TABLE `t` (\n" .
			"`key` varchar(4) NOT NULL COMMENT 'a) b', -- note NOT NULL\n" .
			"`x` int NOT NULL\n);";
		$result = (new InstallSqlRewriter())->rewrite($sql);

		$this->assertSame(
			"CREATE TABLE `t` (\n" .
				"`key` varchar(4) DEFAULT '' NOT NULL COMMENT 'a) b', -- note NOT NULL\n" .
				"`x` int DEFAULT 0 NOT NULL\n);",
			$result['sql'],
		);
	}

	public function testAlterAddModifyAndChangeGetDefaults(): void
	{
		$result = (new InstallSqlRewriter())->rewrite(
			'ALTER TABLE `t` ADD COLUMN `a` int NOT NULL, ' .
				'ADD (`b` varchar(3) NOT NULL, `c` int NULL), ' .
				'MODIFY `d` datetime NOT NULL, CHANGE `e` `f` smallint NOT NULL, ' .
				'ADD INDEX `i` (`a`);',
		);

		$this->assertSame(
			'ALTER TABLE `t` ADD COLUMN `a` int DEFAULT 0 NOT NULL, ' .
				"ADD (`b` varchar(3) DEFAULT '' NOT NULL, `c` int NULL), " .
				"MODIFY `d` datetime DEFAULT '0000-00-00 00:00:00' NOT NULL, " .
				'CHANGE `e` `f` smallint DEFAULT 0 NOT NULL, ADD INDEX `i` (`a`);',
			$result['sql'],
		);
		$this->assertSame(['a', 'b', 'd', 'f'], array_column($result['defaults'], 'column'));
	}

	public function testUnreadableTableStatementIsReturnedUnchanged(): void
	{
		$sql = 'CREATE TABLE `t` (`a` int NOT NULL;';
		$result = (new InstallSqlRewriter())->rewrite($sql);

		$this->assertSame($sql, $result['sql']);
		$this->assertSame('unbalanced parentheses', $result['unparsed'][0]['reason']);
	}

	public function testUnterminatedLiteralReturnsTheWholeInputUnchanged(): void
	{
		$sql = "CREATE TABLE `t` (`a` int NOT NULL) COMMENT 'open";
		$result = (new InstallSqlRewriter())->rewrite($sql);

		$this->assertSame($sql, $result['sql']);
		$this->assertSame([], $result['defaults']);
		$this->assertSame('unterminated literal or comment', $result['unparsed'][0]['reason']);
	}

	public function testOtherStatementsPassThrough(): void
	{
		$sql = "INSERT INTO `t` (`a`) VALUES ('x, NOT NULL');\n/*!40101 SET NAMES utf8 */;\n";
		$result = (new InstallSqlRewriter())->rewrite($sql);

		$this->assertSame($sql, $result['sql']);
		$this->assertSame([], $result['unparsed']);
	}
}
