<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Template;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupflare\Anachron\Drupal\Template\RetrofitExtension;
use PHPUnit\Framework\TestCase;

final class DrupalSevenHtmlTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testHtmlVariablesBecomeTheStringsADrupalSevenTemplatePrints(): void
	{
		$renderer = $this->createStub(RendererInterface::class);
		$renderer->method('render')->willReturn(Markup::create('<main>x</main>'));
		$container = new ContainerBuilder();
		$container->set('renderer', $renderer);
		\Drupal::setContainer($container);

		$variables = RetrofitExtension::drupalSevenHtml([
			'page' => ['#markup' => 'x'],
			'head_title' => ['title' => '</title><script>x</script>', 'name' => 'Site'],
			'placeholder_token' => 't',
		]);

		self::assertSame('<main>x</main>', (string) $variables['page']);
		self::assertSame(
			'&lt;/title&gt;&lt;script&gt;x&lt;/script&gt; | Site',
			$variables['head_title'],
		);
		self::assertSame('<css-placeholder token="t">', (string) $variables['styles']);
		self::assertSame('<js-bottom-placeholder token="t">', (string) $variables['page_bottom']);
	}
}
