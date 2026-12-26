<?php

namespace {
	function anachron_page_args_missing_load(mixed $value): mixed
	{
		return $GLOBALS['anachron_page_args_missing_result'];
	}

	function anachron_page_args_recording_load(mixed ...$arguments): mixed
	{
		return $GLOBALS['anachron_page_args_received'] = $arguments;
	}
}

namespace Drupflare\Anachron\Tests\Drupal\Unit\Routing {
	use Drupal\Core\ParamConverter\ParamConverterInterface;
	use Drupflare\Anachron\Drupal\ParamConverter\PageArgumentsConverter;
	use PHPUnit\Framework\TestCase;
	use Symfony\Component\HttpFoundation\InputBag;

	class PageArgumentsConverterTest extends TestCase
	{
		protected function setUp(): void
		{
			$GLOBALS['anachron_page_args_missing_result'] = false;
		}

		public function testALoaderThatFindsNothingGivesNoValueSoTheRouteIsNotConverted(): void
		{
			$converter = new PageArgumentsConverter();

			self::assertNull($this->convert($converter, 'anachron_page_args_missing', 'd7_block'));

			$GLOBALS['anachron_page_args_missing_result'] = null;
			self::assertNull($this->convert($converter, 'anachron_page_args_missing', 'd7_block'));
		}

		public function testALoaderThatFindsTheObjectGivesIt(): void
		{
			$converter = new PageArgumentsConverter();
			$view = (object) ['name' => 'd7_block'];
			$GLOBALS['anachron_page_args_missing_result'] = $view;

			self::assertSame(
				$view,
				$this->convert($converter, 'anachron_page_args_missing', 'd7_block'),
			);
		}

		public function testALoaderReceivesItsFilledInLoadArguments(): void
		{
			$converter = new PageArgumentsConverter();

			$converter->convert(
				'7',
				['load arguments' => ['orders', '%index', '{other}', ['{other}']], 'index' => 1],
				'anachron_page_args_recording',
				['_raw_variables' => new InputBag(['other' => 'page'])],
			);

			self::assertSame(
				['7', 'orders', 1, 'page', ['page']],
				$GLOBALS['anachron_page_args_received'],
			);
		}

		private function convert(
			ParamConverterInterface $converter,
			string $name,
			string $value,
		): mixed {
			return $converter->convert($value, ['load arguments' => []], $name, [
				'_raw_variables' => new InputBag(),
			]);
		}
	}
}
