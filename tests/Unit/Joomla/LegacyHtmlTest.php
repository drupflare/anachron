<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla {
	use Joomla\CMS\HTML\HTMLHelper;
	use PHPUnit\Framework\TestCase;

	final class CallLog
	{
		/**
		 * @var array<int, array<int, mixed>>
		 */
		public static array $entries = [];

		public static function add(string $name, mixed ...$args): void
		{
			self::$entries[] = [$name, ...$args];
		}
	}

	final class LegacyHtmlTest extends TestCase
	{
		protected function setUp(): void
		{
			HTMLHelper::$registry = [];
			CallLog::$entries = [];
			require dirname(__DIR__, 3) . '/src/Joomla/Html/register.php';
		}

		public function testRegistersEveryLegacyKey(): void
		{
			self::assertEqualsCanonicalizing(
				[
					'behavior.tooltip',
					'behavior.modal',
					'behavior.formvalidation',
					'behavior.framework',
					'sliders.start',
					'sliders.panel',
					'sliders.end',
					'tabs.start',
					'tabs.panel',
					'tabs.end',
					'batch.language',
					'batch.tag',
					'formbehavior.chosen',
				],
				array_keys(HTMLHelper::$registry),
			);
		}

		public function testTooltipDefaultsToHasTipSelector(): void
		{
			$this->call('behavior.tooltip');

			self::assertSame([['Bootstrap::tooltip', '.hasTip', []]], CallLog::$entries);
		}

		public function testTooltipPassesSelectorAndOptions(): void
		{
			$this->call('behavior.tooltip', '.tip', ['placement' => 'top']);

			self::assertSame(
				[['Bootstrap::tooltip', '.tip', ['placement' => 'top']]],
				CallLog::$entries,
			);
		}

		public function testModalDefaultsToAnchorSelector(): void
		{
			$this->call('behavior.modal');

			self::assertSame([['Bootstrap::modal', 'a.modal', []]], CallLog::$entries);
		}

		public function testFormvalidationLoadsFormvalidator(): void
		{
			$this->call('behavior.formvalidation');

			self::assertSame([['Behavior::formvalidator']], CallLog::$entries);
		}

		public function testFrameworkLoadsJqueryAndCoreOnly(): void
		{
			$this->call('behavior.framework');

			self::assertSame([['Jquery::framework'], ['Behavior::core']], CallLog::$entries);
		}

		public function testFrameworkAcceptsJ3Arguments(): void
		{
			$this->call('behavior.framework', true, true);

			self::assertSame([['Jquery::framework'], ['Behavior::core']], CallLog::$entries);
		}

		public function testSlidersBuildAnExclusiveAccordion(): void
		{
			$out =
				$this->call('sliders.start', 'group') .
				$this->call('sliders.panel', 'One', 'a') .
				$this->call('sliders.panel', 'Two', 'b') .
				$this->call('sliders.end');

			self::assertSame(
				'<accordion group><slide group a One></slide><slide group b Two></slide></accordion>',
				$out,
			);
			self::assertSame(
				['Bootstrap::startAccordion', 'group', ['parent' => true]],
				CallLog::$entries[0],
			);
		}

		public function testSliderPanelStateResetsAfterEnd(): void
		{
			$out =
				$this->call('sliders.start', 'a') .
				$this->call('sliders.panel', 'X', 'x') .
				$this->call('sliders.end') .
				$this->call('sliders.start', 'b') .
				$this->call('sliders.panel', 'Y', 'y') .
				$this->call('sliders.end');

			self::assertSame(
				'<accordion a><slide a x X></slide></accordion><accordion b><slide b y Y></slide></accordion>',
				$out,
			);
		}

		public function testTabsBuildATabset(): void
		{
			$out =
				$this->call('tabs.start', 'group') .
				$this->call('tabs.panel', 'One', 'a') .
				$this->call('tabs.panel', 'Two', 'b') .
				$this->call('tabs.end');

			self::assertSame(
				'<tabset group><tab group a One></tab><tab group b Two></tab></tabset>',
				$out,
			);
		}

		public function testBatchLanguageAndTagRenderTheLayouts(): void
		{
			self::assertSame('<layout joomla.html.batch.language>', $this->call('batch.language'));
			self::assertSame('<layout joomla.html.batch.tag>', $this->call('batch.tag'));
			self::assertSame(
				[
					['LayoutHelper::render', 'joomla.html.batch.language', []],
					['LayoutHelper::render', 'joomla.html.batch.tag', []],
				],
				CallLog::$entries,
			);
		}

		private function call(string $key, mixed ...$args): mixed
		{
			return HTMLHelper::$registry[$key](...$args);
		}
	}
}

namespace Joomla\CMS\HTML {
	/**
	 * Stand-in for the Joomla 6 class; the unit suite has no Joomla install.
	 */
	class HTMLHelper
	{
		/**
		 * @var array<string, callable>
		 */
		public static array $registry = [];

		public static function register($key, callable $function)
		{
			self::$registry[$key] = $function;

			return true;
		}
	}
}

namespace Joomla\CMS\HTML\Helpers {
	use Drupflare\Anachron\Tests\Unit\Joomla\CallLog;

	/**
	 * Stand-ins for the Joomla 6 helpers; each records its call and returns a marker string.
	 */
	class Bootstrap
	{
		public static function tooltip($selector = '', $options = []): void
		{
			CallLog::add('Bootstrap::tooltip', $selector, $options);
		}

		public static function modal($selector = '', $options = []): void
		{
			CallLog::add('Bootstrap::modal', $selector, $options);
		}

		public static function startAccordion($selector = 'myAccordian', $options = []): string
		{
			CallLog::add('Bootstrap::startAccordion', $selector, $options);

			return "<accordion {$selector}>";
		}

		public static function addSlide($selector, $text, $id, $class = ''): string
		{
			return "<slide {$selector} {$id} {$text}>";
		}

		public static function endSlide(): string
		{
			return '</slide>';
		}

		public static function endAccordion(): string
		{
			return '</accordion>';
		}
	}

	class UiTab
	{
		public static function startTabSet($selector = 'myTab', $params = []): string
		{
			return "<tabset {$selector}>";
		}

		public static function addTab($selector, $id, $title): string
		{
			return "<tab {$selector} {$id} {$title}>";
		}

		public static function endTab(): string
		{
			return '</tab>';
		}

		public static function endTabSet(): string
		{
			return '</tabset>';
		}
	}

	class Behavior
	{
		public static function formvalidator(): void
		{
			CallLog::add('Behavior::formvalidator');
		}

		public static function core(): void
		{
			CallLog::add('Behavior::core');
		}
	}

	class Jquery
	{
		public static function framework($noConflict = true, $debug = null, $migrate = false): void
		{
			CallLog::add('Jquery::framework');
		}
	}
}

namespace Joomla\CMS\Layout {
	use Drupflare\Anachron\Tests\Unit\Joomla\CallLog;

	class LayoutHelper
	{
		public static function render(
			$layoutFile,
			$displayData = null,
			$basePath = '',
			$options = null,
		): string {
			CallLog::add('LayoutHelper::render', $layoutFile, $displayData);

			return "<layout {$layoutFile}>";
		}
	}
}
