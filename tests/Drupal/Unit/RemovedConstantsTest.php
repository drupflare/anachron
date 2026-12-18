<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupal;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\node\NodeInterface;
use Drupflare\Anachron\Drupal\Controller\PageCallbackController;
use Drupal\Core\Routing\RouteMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Route;

final class RemovedConstantsTest extends TestCase
{
	public function testTheConstantsKeepTheirDrupalSevenValuesOrTheirDrupalElevenCounterpart(): void
	{
		self::assertSame(2, MENU_NOT_FOUND);
		self::assertSame(3, MENU_ACCESS_DENIED);
		self::assertSame(0x0002, MENU_CONTEXT_INLINE);
		self::assertSame(NodeInterface::PUBLISHED, NODE_PUBLISHED);
		self::assertSame(0, NODE_NOT_PUBLISHED);
		self::assertSame(
			FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
			FIELD_CARDINALITY_UNLIMITED,
		);
		self::assertSame(StreamWrapperInterface::LOCAL_NORMAL, STREAM_WRAPPERS_LOCAL_NORMAL);
		self::assertSame(StreamWrapperInterface::WRITE_VISIBLE, STREAM_WRAPPERS_WRITE_VISIBLE);
		self::assertSame('anonymous', DRUPAL_ANONYMOUS_RID);
		self::assertSame('7.x', DRUPAL_CORE_COMPATIBILITY);
		self::assertSame(Drupal::VERSION, VERSION);
	}

	public function testTheSystemModuleConstantsKeepTheirDrupalSevenValues(): void
	{
		self::assertSame(0, DRUPAL_USER_TIMEZONE_DEFAULT);
		self::assertSame(1, DRUPAL_USER_TIMEZONE_EMPTY);
		self::assertSame(2, DRUPAL_USER_TIMEZONE_SELECT);
		self::assertSame(21600, DRUPAL_MAXIMUM_TEMP_FILE_AGE);
		self::assertSame(10800, DRUPAL_CRON_DEFAULT_THRESHOLD);
		self::assertSame(100, DRUPAL_WEIGHT_SELECT_MAX);
	}

	/**
	 * @return array<string, array{int, class-string<\Throwable>}>
	 */
	public static function pageCallbackAnswers(): array
	{
		return [
			'not found' => [MENU_NOT_FOUND, NotFoundHttpException::class],
			'access denied' => [MENU_ACCESS_DENIED, AccessDeniedHttpException::class],
			'site offline' => [MENU_SITE_OFFLINE, ServiceUnavailableHttpException::class],
		];
	}

	/**
	 * @param class-string<\Throwable> $exception
	 */
	#[DataProvider('pageCallbackAnswers')]
	public function testAPageCallbackAnswerBecomesAnException(int $answer, string $exception): void
	{
		$route = new Route('/x', [
			'_menu_callback' => static fn() => $answer,
			'_custom_page_arguments' => [],
		]);
		$this->expectException($exception);

		(new PageCallbackController())->getPage(new RouteMatch('x', $route), new Request());
	}
}
