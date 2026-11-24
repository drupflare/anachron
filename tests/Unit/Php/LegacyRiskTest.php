<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\LegacyRisk;
use PHPUnit\Framework\TestCase;

final class LegacyRiskTest extends TestCase
{
	private function counts(string $code): array
	{
		return (new LegacyRisk(['db_query']))->count('<?php ' . $code);
	}

	public function testAQueryBuiltByConcatenationOrInterpolationIsCounted(): void
	{
		$pattern = 'query string built by concatenation or interpolation';
		self::assertSame(
			[$pattern => 1],
			$this->counts('db_query("SELECT * FROM {t} WHERE a = " . $x);'),
		);
		self::assertSame(
			[$pattern => 1],
			$this->counts('db_query("SELECT * FROM {t} WHERE a = $x");'),
		);
	}

	public function testAQueryWithPlaceholdersIsNotCounted(): void
	{
		self::assertSame(
			[],
			$this->counts("db_query('SELECT * FROM {t} WHERE a = :a', [':a' => \$x . 'y']);"),
		);
	}

	public function testDangerousCallsAreCountedAndMethodsWithTheSameNameAreNot(): void
	{
		self::assertSame(['eval' => 1], $this->counts('eval($c);'));
		self::assertSame(['shell command' => 1], $this->counts('exec($c);'));
		self::assertSame(['unserialize' => 1], $this->counts('unserialize($c);'));
		self::assertSame([], $this->counts('$o->exec($c); function exec($a) {}'));
	}

	public function testRequestInputIsCountedAndEchoedInputIsFlaggedUnlessEscaped(): void
	{
		self::assertSame(
			['request input echoed unescaped' => 1, 'request input read directly' => 1],
			$this->counts('echo $_GET["a"];'),
		);
		self::assertSame(
			['request input read directly' => 1],
			$this->counts('echo htmlspecialchars($_GET["a"]);'),
		);
	}
}
