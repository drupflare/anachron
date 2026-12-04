<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class UnicodeTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
		Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	private function createStringTranslation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(fn($markup) => $markup->getUntranslatedString());
		return $translation;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	public function testTruncateUtf8WithoutEllipsisAndWordSafe(): void
	{
		$this->assertSame('abcde', truncate_utf8('abcdefghij', 5));
		$this->assertSame('hello', truncate_utf8('hello world foo', 8, true));
		$this->assertSame('abcdefghij', truncate_utf8('abcdefghij', 10));
	}

	public function testTruncateUtf8AddsThreeDotEllipsis(): void
	{
		$this->useServices(['string_translation' => $this->createStringTranslation()]);
		$this->assertSame('abc...', truncate_utf8('abcdefghij', 6, false, true));
	}

	public function testMimeHeaderEncodeLeavesAsciiAlone(): void
	{
		$this->assertSame('Plain subject', mime_header_encode('Plain subject'));
	}

	public function testMimeHeaderEncodeWrapsNonAsciiAsBase64Words(): void
	{
		$this->assertSame('=?UTF-8?B?Y2Fmw6k=?=', mime_header_encode('café'));
		$this->assertSame(1, substr_count(mime_header_encode(str_repeat('é', 40)), "\n"));
	}

	public function testDrupalConvertToUtf8DecodesLatin1(): void
	{
		self::assertSame("caf\u{e9}", drupal_convert_to_utf8("caf\xE9", 'ISO-8859-1'));
	}

	public function testWordBoundaryClassSplitsPunctuationFromLetters(): void
	{
		$class = '/[' . PREG_CLASS_UNICODE_WORD_BOUNDARY . ']/u';
		$this->assertSame(1, preg_match($class, ' '));
		$this->assertSame(0, preg_match($class, 'a'));
		$this->assertSame(1, preg_match($class, "\u{2014}"));
	}
}
