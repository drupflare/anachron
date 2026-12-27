<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Legacy\Joomla;

use Drupflare\Anachron\Joomla\Rewrite\CallRewriter;
use Drupflare\Anachron\Joomla\Rewrite\JoomlaVersion;
use PHPUnit\Framework\TestCase;

/**
 * Runs Joomla 3 style fixtures against a real Joomla 4, 5 or 6 full package named by JOOMLA_ROOT.
 *
 * Each fixture runs in its own php process that loads Joomla and src/Joomla/bootstrap.php and
 * nothing else from this repository; the run asserts that.
 */
final class JoomlaLegacyTest extends TestCase
{
	private const FIXTURES = __DIR__ . '/../../fixtures/joomla-legacy';

	private string $root;

	protected function setUp(): void
	{
		$root = getenv('JOOMLA_ROOT');

		if ($root === false || $root === '') {
			self::markTestSkipped('JOOMLA_ROOT is not set; point it at a Joomla full package.');
		}

		$this->root = rtrim($root, '/');
		$version = $this->root . '/libraries/src/Version.php';

		if (!is_file($this->root . '/includes/framework.php') || !is_file($version)) {
			self::markTestSkipped('JOOMLA_ROOT is not a Joomla tree: ' . $this->root);
		}

		if (preg_match('/MAJOR_VERSION = [456];/', (string) file_get_contents($version)) !== 1) {
			self::markTestSkipped('JOOMLA_ROOT is not a Joomla 4, 5 or 6 tree: ' . $this->root);
		}
	}

	public function testRequestReadsTheInputThroughJRequest(): void
	{
		self::assertSame(
			[
				'string' => 'hello',
				'raw' => 'hello',
				'trimmed' => 'hello',
				'untrimmedWithMaskOne' => '  hello  ',
				'int' => 7,
				'missingInt' => 5,
				'cmd' => 'display',
				'method' => 'GET',
				'all' => ['q' => '  hello  ', 'n' => '7', 'task' => 'display'],
				'previous' => '  hello  ',
				'afterSet' => 'changed',
				'applicationSees' => 'changed',
				'superglobals' => ['changed', 'changed'],
				'overwriteFalseKeeps' => true,
			],
			$this->runFixture('request.php'),
		);
	}

	public function testJInstallerIsOursAndChosenDoesNotThrow(): void
	{
		self::assertSame(
			[
				'installer' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JInstaller',
				'chosenIsSilent' => true,
				'passesJoomla3Gates' => true,
				'currentNameTellsTheTruth' => true,
			],
			// rewritten as a joomla 3 package is, since joomla 4 declares JVersion itself
			$this->runRewritten(
				'installer.php',
				static fn(string $code): string => (new JoomlaVersion())->rewrite($code, true),
			),
		);
	}

	public function testErrorsThrowAndEnqueueThroughJError(): void
	{
		$result = $this->runFixture('error.php', 'cli');

		// J3 code sees JException; the class here is the namespaced one the alias points at.
		self::assertSame(
			'Drupflare\\Anachron\\Joomla\\Legacy\\JException',
			$result['thrown']['class'],
		);
		unset($result['thrown']['class']);

		self::assertSame(
			[
				'thrown' => ['code' => 500, 'message' => 'fatal legacy error'],
				'isError' => true,
				'isErrorOnString' => false,
				'firstMessage' => 'fatal legacy error',
				'stackSize' => 3,
				'queue' => ['warning' => ['legacy warning'], 'notice' => ['legacy notice']],
			],
			$result,
		);
	}

	public function testFactoryConfigAndTextResolveOnJoomla6(): void
	{
		self::assertSame(
			[
				'sitename' => 'legacy',
				'appIsSameAsFactory' => true,
				'missingKeyReturnsKey' => 'LEGACY_SUITE_UNKNOWN_KEY',
				'filterInputClean' => 'bold',
				'siteAliasTarget' => 'Joomla\\CMS\\Application\\SiteApplication',
				'subMenuEntries' => 1,
				'responseBodyRoundTrip' => 'abcdef',
			],
			$this->runFixture('factory.php'),
		);
	}

	public function testPatchedCoreClassesBehaveAsOnJoomla3(): void
	{
		self::assertSame(
			[
				'params' => 'a',
				'isset' => true,
				'written' => 'b',
				'mysqli' => [''],
				'mysql' => [''],
				'uriHost' => 'localhost',
				'xml' => 'c',
				'acl' => true,
				'view' => ['second', 2, false, false],
				'route' => [['view' => 'itemlist'], []],
				'earlyDocument' => true,
			],
			$this->runFixture('core.php'),
		);
	}

	public function testRemovedClassesAndMethodsAreBack(): void
	{
		self::assertSame(
			[
				'safe' => 'some-title',
				'hash' => 32,
				'unzipped' => 'unzipped',
				'name' => 'c.txt',
				'read' => 'unzipped',
				'actions' => [],
				'utilityHash' => 32,
				'manifest' => 'thing',
				'framework' => true,
				'uri' => '/',
				'gone' => [false, 'categories', true, true, true, true, true, true],
				'pane' => [true, true],
			],
			$this->runFixture('classes.php'),
		);
	}

	public function testAClassTheHostReplacesIsNotPatched(): void
	{
		self::assertSame(['class' => 'HostMenuItem'], $this->runFixture('replaced.php'));
	}

	public function testStringAndArrayHelpersMatchJoomla3(): void
	{
		self::assertSame(
			[
				'length' => 5,
				'substr' => 'bcd',
				'lower' => 'abc',
				'camel' => ['foo', 'Bar', 'Baz'],
				'parseUrlHost' => 'example.test',
				'toInteger' => [1, 0, 3],
				'sortedNames' => ['a', 'b'],
				'invert' => ['x' => 'a', 'y' => 'a'],
				'getValue' => 'v',
				'getColumn' => [4, 9],
			],
			$this->runFixture('string_array.php'),
		);
	}

	public function testDispatcherRunsListenersOnTheApplication(): void
	{
		self::assertSame(
			[
				'sameInstance' => true,
				'eventDispatcher' => true,
				'results' => ['pong:42'],
				'noListeners' => [],
			],
			$this->runFixture('dispatcher.php'),
		);
	}

	public function testHtmlBehaviorAndPaneKeysRender(): void
	{
		self::assertSame(
			[
				'behaviorTooltip' => 'ok',
				'behaviorFormvalidation' => 'ok',
				'behaviorFramework' => 'ok',
				'sliderStart' => true,
				'sliderPanel' => true,
				'sliderEnd' => true,
				'tabStart' => true,
				'tabPanel' => true,
				'tabEnd' => true,
			],
			$this->runFixture('html.php', 'web'),
		);
	}

	public function testComponentControllerAndModelRunOnJoomla6(): void
	{
		self::assertSame(
			[
				'controllerIsLegacy' => true,
				'seen' => [
					'task' => 'display',
					'rendered' => 'ALPHA,BETA',
					'fired' => ['rendered:display'],
				],
			],
			$this->runFixture('component.php', 'cli'),
		);
	}

	public function testRewrittenDatabaseCallsRunOnJoomla6(): void
	{
		$result = $this->runRewritten('calls.php', static function (string $code): string {
			$rewritten = (new CallRewriter())->rewrite($code);
			self::assertStringContainsString('Calls::query($db)', $rewritten);

			return $rewritten;
		});

		self::assertSame(
			[
				'names' => ['alpha', 'beta'],
				'escaped' => "it''s",
				'quoted' => '`name`',
				'errorNum' => 0,
				'errorMsg' => '',
				'stderr' => '',
				'ownKept' => 'own message',
				'language' => false,
				'menu' => true,
				'cleaned' => 'x',
			],
			$result,
		);
	}

	/**
	 * Runs a fixture as the rewriter leaves it.
	 *
	 * @param callable(string): string $rewrite
	 *   The rewrite to apply to the fixture's source.
	 */
	private function runRewritten(string $fixture, callable $rewrite): mixed
	{
		$path = tempnam(sys_get_temp_dir(), 'anachron-fixture-');
		file_put_contents(
			$path,
			$rewrite((string) file_get_contents(self::FIXTURES . '/' . $fixture)),
		);

		try {
			return $this->runFixture($path);
		} finally {
			unlink($path);
		}
	}

	/**
	 * Runs one fixture in a php process and returns the array it produced.
	 *
	 * @return mixed
	 *   The fixture's result.
	 */
	private function runFixture(string $fixture, string $app = 'web'): mixed
	{
		$command =
			implode(
				' ',
				array_map('escapeshellarg', [
					PHP_BINARY,
					self::FIXTURES . '/boot.php',
					$this->root,
					str_starts_with($fixture, '/') ? $fixture : self::FIXTURES . '/' . $fixture,
					$app,
				]),
			) . ' 2>&1';

		exec($command, $lines, $status);
		$output = implode("\n", $lines);

		self::assertSame(0, $status, $output);

		preg_match('/^@@FILES@@(.*)$/m', $output, $files);
		self::assertSame(
			[],
			json_decode($files[1] ?? 'null', true),
			'loaded outside the bootstrap: ' . $output,
		);

		preg_match('/^@@RESULT@@(.*)$/m', $output, $result);
		self::assertArrayHasKey(1, $result, $output);

		return json_decode($result[1], true, 512, JSON_THROW_ON_ERROR);
	}
}
