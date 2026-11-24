<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Render;

use Drupal\Core\Asset\AssetCollectionRendererInterface;
use Drupal\Core\Asset\LibraryDiscoveryCollector;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\Core\Render\HtmlResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Drupflare\Anachron\Drupal\Asset\RetrofitLibraryDiscovery;
use Drupflare\Anachron\Drupal\Render\RetrofitHtmlResponseAttachmentsProcessor;

final class RetrofitHtmlResponseAttachmentsProcessorTest extends TestCase
{
	public function testAFileAddedTwiceKeepsTheLaterOptionsInsteadOfFailingOnTheWeight(): void
	{
		foreach (
			[
				'CSS_SYSTEM' => -100,
				'CSS_LAYOUT' => 100,
				'CSS_DEFAULT' => 0,
				'CSS_THEME' => 200,
				'CSS_AGGREGATE_DEFAULT' => 0,
				'CSS_AGGREGATE_THEME' => 100,
			]
			as $name => $value
		) {
			if (!defined($name)) {
				define($name, $value);
			}
		}
		$sut = new RetrofitLibraryDiscovery($this->createMock(LibraryDiscoveryCollector::class));
		$merged = array_merge_recursive(
			['css' => ['a.css' => ['weight' => 1, 'group' => CSS_THEME]]],
			['css' => ['a.css' => ['weight' => 5, 'group' => CSS_THEME]]],
		);
		self::assertSame([1, 5], $merged['css']['a.css']['weight']);

		$sut->setRetrofitLibrary('k', $merged);

		$css = $sut->getLibraryByName('retrofit', 'k')['css'];
		self::assertCount(1, $css);
		self::assertSame('a.css', $css[0]['data']);
		self::assertSame(5 + CSS_AGGREGATE_THEME, $css[0]['weight']);
	}

	/**
	 * @param array<string, mixed> $attachments
	 * @param array<string, mixed> $expected
	 */
	#[DataProvider('dataAttachments')]
	public function testProcessAttachments(array $attachments, array $expected): void
	{
		$response = new HtmlResponse('');
		$response->setAttachments($attachments);
		$inner = $this->createMock(AttachmentsResponseProcessorInterface::class);
		$inner->expects(self::once())->method('processAttachments')->with($response);
		$jsCollectionRenderer = $this->createMock(AssetCollectionRendererInterface::class);
		$libraryDiscovery = $this->createMock(RetrofitLibraryDiscovery::class);
		$sut = new RetrofitHtmlResponseAttachmentsProcessor(
			$inner,
			$jsCollectionRenderer,
			$libraryDiscovery,
		);
		$sut->processAttachments($response);
		self::assertEquals($expected, $response->getAttachments());
	}

	/**
	 * @return array<string, array<int, array<string, array<int, array<int|string, array<string, array<string,
	 *   string>|int|string>|bool|int|string>|string>>>>
	 */
	public static function dataAttachments(): array
	{
		return [
			'legacy libraries' => [
				[
					'library' => [['foo', 'bar']],
				],
				[
					'library' => [
						'foo/bar',
						'retrofit/NXhscRe0440PFpI5dSznEVgmauL25KojD7u4e9aZwOM',
					],
				],
			],
			'inline css' => [
				[
					'css' => [
						[
							'type' => 'inline',
							'group' => 0,
							'weight' => 0,
							'every_page' => false,
							'media' => 'all',
							'preprocess' => true,
							'data' => '.foo { color: pink }',
							'browsers' => [],
						],
					],
				],
				[
					'html_head' => [
						[
							[
								'#tag' => 'style',
								'#value' => '.foo { color: pink }',
								'#weight' => 0,
								'#attributes' => [
									'media' => 'all',
								],
							],
							'retrofit:0',
						],
					],
					'library' => ['retrofit/p0pYMgU_NanStScEFSFfzy8t6FiwrwJCbJdc0EbwWk0'],
				],
			],
		];
	}
}
