<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ErrorsTest extends TestCase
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

	public function testLastCallerNamesTheCallingMethod(): void
	{
		$call = _drupal_get_last_caller([
			['file' => 'a.php', 'line' => 10, 'function' => 'helper'],
			['function' => 'run', 'class' => 'Runner', 'type' => '->'],
		]);
		self::assertSame(10, $call['line']);
		self::assertSame('Runner->run()', $call['function']);
	}

	public function testLastCallerReportsMainForTopLevelCode(): void
	{
		$call = _drupal_get_last_caller([['file' => 'a.php', 'line' => 3, 'function' => 'helper']]);
		self::assertSame('main()', $call['function']);
	}

	public function testDecodeExceptionNamesTheExceptionAndSeverity(): void
	{
		$decoded = _drupal_decode_exception(new \RuntimeException('boom'));

		$this->assertSame('RuntimeException', $decoded['%type']);
		$this->assertSame('boom', $decoded['!message']);
		$this->assertSame(WATCHDOG_ERROR, $decoded['severity_level']);
	}
}
