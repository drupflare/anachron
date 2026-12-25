<?php

namespace {
	function anachron_page_args_missing_load(mixed $value): mixed
	{
		return $GLOBALS['anachron_page_args_missing_result'];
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
