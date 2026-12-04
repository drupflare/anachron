<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class MailTest extends TestCase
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

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesKeyed(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function useRequest(Request $request): void
	{
		$this->useServicesKeyed(['request_stack' => $this->stackWith($request)]);
	}

	private function stackWith(Request $request): RequestStack
	{
		$stack = new RequestStack();
		$stack->push($request);
		return $stack;
	}

	public function testDrupalMailBuildsAndSendsThroughTheMailPlugin(): void
	{
		$message = [
			'id' => 'tail_b_hello',
			'to' => 'a@example.test',
			'send' => true,
			'headers' => ['From' => 'site@example.test'],
		];
		$plugin = $this->createMock(MailInterface::class);
		$plugin
			->expects($this->once())
			->method('mail')
			->willReturnCallback(function (array $sent) {
				$this->assertSame('other@example.test', $sent['headers']['From']);
				return true;
			});
		$manager = $this->createMock(MailManagerInterface::class);
		$manager->method('mail')->willReturn($message);
		$manager->method('getInstance')->willReturn($plugin);
		$this->useServicesKeyed(['plugin.manager.mail' => $manager]);

		$sent = drupal_mail('tail_b', 'hello', 'a@example.test', 'en', [], 'other@example.test');

		$this->assertTrue($sent['result']);
		$this->assertSame('other@example.test', $sent['from']);
	}

	public function testHtmlToTextKeepsLinkLabelsAndAddsFootnotes(): void
	{
		$this->useRequest(Request::create('http://example.test/'));

		$text = drupal_html_to_text('<p>Read <a href="/node/1">this</a> now.</p>');

		$this->assertStringContainsString('Read this [1] now.', $text);
		$this->assertStringContainsString('[1] http://example.test/node/1', $text);
	}

	public function testHtmlToTextBuildsListItems(): void
	{
		$this->useRequest(Request::create('http://example.test/'));

		$text = drupal_html_to_text('<ul><li>one</li><li>two</li></ul>');

		$this->assertStringContainsString(' * one', $text);
		$this->assertStringContainsString(' * two', $text);
	}
}
