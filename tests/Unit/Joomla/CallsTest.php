<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla;

use Drupflare\Anachron\Joomla\Calls;
use PHPUnit\Framework\TestCase;

/**
 * A receiver with its own query method, which Calls must call instead of execute().
 */
final class OwnQueryDb
{
	public function query(mixed ...$args): string
	{
		return 'own:' . implode(',', $args);
	}
}

/**
 * A stand-in for the Joomla 6 driver: the methods Calls falls back to, each recording its
 * arguments.
 */
final class Joomla6Driver
{
	/**
	 * @var array<int, array{string, array<int|string, mixed>}>
	 */
	public array $calls = [];

	public function execute(): mixed
	{
		return $this->record('execute', []);
	}

	public function quoteName(mixed ...$args): mixed
	{
		return $this->record('quoteName', $args);
	}

	public function escape(mixed ...$args): mixed
	{
		return $this->record('escape', $args);
	}

	public function loadColumn(mixed ...$args): mixed
	{
		return $this->record('loadColumn', $args);
	}

	/**
	 * @param array<int|string, mixed> $args
	 */
	private function record(string $method, array $args): mixed
	{
		$this->calls[] = [$method, $args];

		return $args === [] ? $method : $args;
	}
}

final class CallsTest extends TestCase
{
	public function testQueryUsesTheReceiversOwnMethod(): void
	{
		self::assertSame('own:select', Calls::query(new OwnQueryDb(), 'select'));
	}

	public function testQueryFallsBackToExecute(): void
	{
		$driver = new Joomla6Driver();

		self::assertSame('execute', Calls::query($driver));
		self::assertSame([['execute', []]], $driver->calls);
	}

	public function testNameQuoteAndEscapeAndLoadResultArrayGoToTheJoomla6Method(): void
	{
		$driver = new Joomla6Driver();

		self::assertSame([1], Calls::loadResultArray($driver, 1));
		self::assertSame(['x', true], Calls::getEscaped($driver, 'x', true));
		self::assertSame(['n'], Calls::nameQuote($driver, 'n'));
		self::assertSame(
			[['loadColumn', [1]], ['escape', ['x', true]], ['quoteName', ['n']]],
			$driver->calls,
		);
	}

	public function testErrorAccessorsAnswerNoErrorWhenTheReceiverHasNoMethod(): void
	{
		$driver = new Joomla6Driver();

		self::assertSame(0, Calls::getErrorNum($driver));
		self::assertSame('', Calls::getErrorMsg($driver, true));
		self::assertSame('', Calls::stderr($driver, true));
		self::assertSame([], $driver->calls);
	}

	public function testAnErrorAccessorThatTheReceiverHasIsCalled(): void
	{
		$own = new class {
			public function getErrorNum(): int
			{
				return 1062;
			}
		};

		self::assertSame(1062, Calls::getErrorNum($own));
	}

	public function testANullReceiverFailsAsTheOriginalCallWould(): void
	{
		$this->expectException(\Error::class);

		Calls::query(null);
	}
}
