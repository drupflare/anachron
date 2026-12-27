<?php

declare(strict_types=1);

namespace Joomla\CMS {
	final class Factory
	{
		public static ?object $application = null;

		public static function getApplication(): object
		{
			return self::$application;
		}
	}
}

namespace Joomla\Input {
	class Input
	{
		public array $data = [];

		public array $sources = [];

		public array $filters = [];

		public string $method = 'GET';

		public function __get($name)
		{
			return $this->sources[$name];
		}

		public function get($name, $default = null, $filter = 'cmd')
		{
			$this->filters[] = $filter;

			if (!array_key_exists($name, $this->data)) {
				return $default;
			}

			return strtolower($filter) === 'int' ? (int) $this->data[$name] : $this->data[$name];
		}

		public function exists($name)
		{
			return array_key_exists($name, $this->data);
		}

		public function set($name, $value)
		{
			$this->data[$name] = $value;
		}

		public function getMethod()
		{
			return $this->method;
		}
	}
}

namespace Joomla\Utilities {
	final class ArrayHelper
	{
		public static function toInteger($array, $default = null)
		{
			return array_map('intval', $array);
		}

		public static function invert(array $array)
		{
			return array_flip($array);
		}
	}
}

namespace Drupflare\Anachron\Tests\Unit\Joomla {
	use Drupflare\Anachron\Joomla\Legacy\JArrayHelper;
	use Drupflare\Anachron\Joomla\Legacy\JDispatcher;
	use Drupflare\Anachron\Joomla\Legacy\JError;
	use Drupflare\Anachron\Joomla\Legacy\JException;
	use Drupflare\Anachron\Joomla\Legacy\JRequest;
	use Drupflare\Anachron\Joomla\Legacy\JResponse;
	use Joomla\CMS\Factory;
	use Joomla\Input\Input;
	use PHPUnit\Framework\Attributes\RunInSeparateProcess;
	use PHPUnit\Framework\TestCase;
	use ReflectionClass;

	final class LegacyClassesTest extends TestCase
	{
		private Input $input;

		private StubApplication $app;

		protected function setUp(): void
		{
			$this->input = new Input();
			$this->app = new StubApplication($this->input);

			Factory::$application = $this->app;

			while (JError::getErrors() !== []) {
				JError::getError(true);
			}
		}

		public function testGetVarFiltersAndTrimsUnlessMaskOneIsSet(): void
		{
			$this->input->data = ['q' => '  hi  '];
			$this->input->sources = ['request' => $this->input];

			self::assertSame('hi', JRequest::getVar('q', '', 'default', 'STRING'));
			self::assertSame('STRING', $this->input->filters[0]);
			self::assertSame('  hi  ', JRequest::getVar('q', '', 'default', 'STRING', 1));
		}

		public function testMaskTwoReturnsTheRawValue(): void
		{
			$this->input->data = ['q' => '<b>x</b>'];
			$this->input->sources = ['request' => $this->input];

			self::assertSame('<b>x</b>', JRequest::getVar('q', '', 'default', 'STRING', 2));
			self::assertSame('raw', $this->input->filters[0]);
		}

		public function testGetIntCastsThroughTheIntFilter(): void
		{
			$this->input->data = ['n' => '7'];
			$this->input->sources = ['request' => $this->input];

			self::assertSame(7, JRequest::getInt('n'));
		}

		public function testMethodHashReadsTheSourceOfTheRequestMethod(): void
		{
			$post = new Input();
			$post->data = ['p' => 'x'];
			$this->input->method = 'POST';

			$this->input->sources = ['post' => $post];

			self::assertSame('x', JRequest::getVar('p', null, 'method'));
		}

		public function testRaiseErrorThrowsAndJoinsTheStack(): void
		{
			try {
				JError::raiseError(500, 'boom');
				self::fail('raiseError did not throw');
			} catch (JException $e) {
				self::assertTrue(JError::isError($e));
				self::assertSame(500, $e->getCode());
				self::assertSame($e, JError::getError());
			}
		}

		public function testWarningAndNoticeEnqueueWithoutThrowing(): void
		{
			JError::raiseWarning(1, 'w');
			JError::raiseNotice(2, 'n');

			self::assertSame([['w', 'warning'], ['n', 'notice']], $this->app->messages);
			self::assertSame('w', JError::getError(true)->getMessage());
			self::assertCount(1, JError::getErrors());
		}

		public function testToIntegerWritesTheResultBack(): void
		{
			$values = ['1', 'x', '3'];

			JArrayHelper::toInteger($values);

			self::assertSame([1, 0, 3], $values);
		}

		public function testUnlistedStaticCallPassesThroughToTheHelper(): void
		{
			self::assertSame(['b' => 'a'], JArrayHelper::invert(['a' => 'b']));
		}

		public function testDispatcherTriggerRunsOnTheApplication(): void
		{
			$dispatcher = JDispatcher::getInstance();

			self::assertSame($dispatcher, JDispatcher::getInstance());
			self::assertSame(['done'], $dispatcher->trigger('onFoo', ['x' => 1]));
			self::assertSame([['onFoo', ['x' => 1]]], $this->app->events);
		}

		public function testGetBodyWithArrayFlagReturnsTheSingleBody(): void
		{
			self::assertSame(['body'], JResponse::getBody(true));
			self::assertSame('body', JResponse::getBody());
		}

		#[RunInSeparateProcess]
		public function testBootstrapAliasesLegacyClassesOnFirstUse(): void
		{
			require __DIR__ . '/../../../src/Joomla/bootstrap.php';

			self::assertSame(JRequest::class, (new ReflectionClass('JRequest'))->getName());
			self::assertSame(JException::class, (new ReflectionClass('JException'))->getName());
		}
	}

	final class StubApplication
	{
		public array $messages = [];

		public array $events = [];

		public function __construct(private Input $input) {}

		public function getInput(): Input
		{
			return $this->input;
		}

		public function enqueueMessage($msg, $type = 'message'): void
		{
			$this->messages[] = [$msg, $type];
		}

		public function triggerEvent($name, $args = []): array
		{
			$this->events[] = [$name, $args];

			return ['done'];
		}

		public function getBody(): string
		{
			return 'body';
		}
	}
}
