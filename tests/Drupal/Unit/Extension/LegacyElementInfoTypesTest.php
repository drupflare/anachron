<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\DependencyInjection\Container;
use Drupflare\Anachron\Drupal\Extension\LegacyElementInfoTypes;
use Drupflare\Anachron\Drupal\Extension\LegacyElementRenderer;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LegacyElementInfoTypesTest extends TestCase
{
	protected function setUp(): void
	{
		CompatibilityRecord::reset();
		$container = new Container();
		$stack = new RequestStack();
		$stack->push(Request::create('/'));
		$container->set('request_stack', $stack);
		Drupal::setContainer($container);
	}

	public function testRenderedTypesKeepTheirCallbacksAndAreNotStubbed(): void
	{
		$info = [];
		$stubbed = LegacyElementInfoTypes::stub($info);

		self::assertNotContains('styles', $stubbed);
		self::assertNotContains('scripts', $stubbed);
		self::assertNotContains('markup', $stubbed);
		self::assertSame(
			[[LegacyElementRenderer::class, 'preRenderStyles']],
			$info['styles']['#pre_render'],
		);
		self::assertSame('', $info['markup']['#markup']);
	}

	public function testAnUnrenderedStubIsRecordedWhenAnAlterChangesIt(): void
	{
		$info = [];
		$stubbed = LegacyElementInfoTypes::stub($info);
		$info['tableselect']['#pre_render'][] = 'my_module_pre_render';
		LegacyElementInfoTypes::drop($info, $stubbed);

		self::assertArrayNotHasKey('tableselect', $info);
		self::assertArrayHasKey('styles', $info);
		self::assertContains(
			'changes to the tableselect element dropped: Drupal 11 has no such element type',
			array_column(CompatibilityRecord::all(), 'detail'),
		);
	}

	public function testAnEditToARenderedTypeIsKeptAndNotRecorded(): void
	{
		$info = [];
		$stubbed = LegacyElementInfoTypes::stub($info);
		$info['styles']['#pre_render'][] = 'my_module_pre_render';
		LegacyElementInfoTypes::drop($info, $stubbed);

		self::assertContains('my_module_pre_render', $info['styles']['#pre_render']);
		self::assertSame([], CompatibilityRecord::all());
	}

	public function testTheDrupalSevenCacheFlagIsNotReadAsFilterTypesToSkip(): void
	{
		$element = LegacyElementRenderer::preRenderCheckMarkup(['#filter_types_to_skip' => false]);
		self::assertSame([], $element['#filter_types_to_skip']);

		$element = LegacyElementRenderer::preRenderCheckMarkup(['#filter_types_to_skip' => [1]]);
		self::assertSame([1], $element['#filter_types_to_skip']);
	}

	public function testStylesAttachFileAndInlineItemsToTheHeadInWeightOrder(): void
	{
		$element = [
			'#items' => [
				'inline' => ['type' => 'inline', 'data' => 'p { margin: 0 }', 'weight' => 2],
				'sites/all/a.css' => [
					'type' => 'file',
					'data' => 'sites/all/a.css',
					'weight' => 1,
					'media' => 'print',
				],
			],
		];

		$out = LegacyElementRenderer::preRenderStyles($element);

		$head = $out['#attached']['html_head'];
		self::assertSame('link', $head[0][0]['#tag']);
		self::assertSame('/sites/all/a.css', $head[0][0]['#attributes']['href']);
		self::assertSame('print', $head[0][0]['#attributes']['media']);
		self::assertSame('anachron_style:sites/all/a.css', $head[0][1]);
		self::assertSame('style', $head[1][0]['#tag']);
		self::assertInstanceOf(MarkupInterface::class, $head[1][0]['#value']);
		self::assertSame('p { margin: 0 }', (string) $head[1][0]['#value']);
	}

	public function testScriptsAttachFilesAndMergeSettings(): void
	{
		$element = [
			'#items' => [
				'a' => ['type' => 'setting', 'data' => ['site' => ['name' => 'One']]],
				'b' => ['type' => 'setting', 'data' => ['site' => ['mode' => 'x']]],
				'https://cdn.test/x.js' => [
					'type' => 'external',
					'data' => 'https://cdn.test/x.js',
				],
			],
		];

		$out = LegacyElementRenderer::preRenderScripts($element);

		self::assertSame(
			['site' => ['name' => 'One', 'mode' => 'x']],
			$out['#attached']['drupalSettings'],
		);
		self::assertSame(
			['src' => 'https://cdn.test/x.js'],
			$out['#attached']['html_head'][0][0]['#attributes'],
		);
	}

	public function testMarkupDoesNotCopyMarkupIntoChildren(): void
	{
		$out = LegacyElementRenderer::preRenderMarkup(['#markup' => '<b>hi</b>']);

		self::assertArrayNotHasKey('#children', $out);
	}
}
