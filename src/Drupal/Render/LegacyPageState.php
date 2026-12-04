<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Render;

use Drupal\Core\Render\AttachmentsInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Per-request page state that Drupal 7 functions set (head, feeds, tabledrag, breadcrumb, content).
 *
 * The state is the port. The response subscriber applies head and library state as attachments.
 */
final class LegacyPageState implements EventSubscriberInterface
{
	/** @var array<string, mixed> */
	private static array $head = [];

	/** @var array<string, array{array<string, string>, bool}> */
	private static array $headLinks = [];

	/** @var array<string, string> */
	private static array $feeds = [];

	/** @var array<string, array<string, array<int, array<string, mixed>>>> */
	private static array $tableDrag = [];

	/** @var array<string, string> */
	private static array $libraries = [];

	/** @var list<string>|null */
	private static ?array $breadcrumb = null;

	/** @var array<string, mixed>|null */
	private static ?array $pageContent = null;

	public static function getSubscribedEvents(): array
	{
		return [KernelEvents::RESPONSE => ['onResponse', 0]];
	}

	public function onResponse(ResponseEvent $event): void
	{
		$response = $event->getResponse();
		if (!($response instanceof AttachmentsInterface)) {
			return;
		}
		$attachments = [];
		foreach (self::$head as $key => $element) {
			$attachments['html_head'][] = [$element, (string) $key];
		}
		foreach (self::$headLinks as [$attributes, $header]) {
			$attachments['html_head_link'][] = [$attributes, $header];
		}
		if (self::$tableDrag !== []) {
			$attachments['drupalSettings']['tableDrag'] = self::$tableDrag;
		}
		if (self::$libraries !== []) {
			$attachments['library'] = array_values(self::$libraries);
		}
		if ($attachments !== []) {
			$response->addAttachments($attachments);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function addHead(mixed $data, string $key): array
	{
		self::$head[$key] = $data;
		return self::$head;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function head(): array
	{
		return self::$head;
	}

	public static function addHeadLink(array $attributes, bool $header): void
	{
		self::$headLinks[serialize($attributes)] = [$attributes, $header];
	}

	public static function addFeed(string $url, string $markup): void
	{
		self::$feeds[$url] = $markup;
	}

	/**
	 * @return array<string, string>
	 */
	public static function feeds(): array
	{
		return self::$feeds;
	}

	/**
	 * @param array<string, mixed> $setting
	 */
	public static function addTabledrag(string $tableId, string $group, array $setting): void
	{
		self::$tableDrag[$tableId][$group][] = $setting;
		self::addLibrary('core/drupal.tabledrag');
	}

	public static function addLibrary(string $library): void
	{
		self::$libraries[$library] = $library;
	}

	/**
	 * @param list<string>|null $breadcrumb
	 */
	public static function setBreadcrumb(?array $breadcrumb): void
	{
		self::$breadcrumb = $breadcrumb;
	}

	/**
	 * @return list<string>|null
	 */
	public static function breadcrumb(): ?array
	{
		return self::$breadcrumb;
	}

	/**
	 * @param array<string, mixed>|null $content
	 */
	public static function setPageContent(?array $content): void
	{
		self::$pageContent = $content;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function pageContent(): ?array
	{
		return self::$pageContent;
	}

	public static function reset(): void
	{
		self::$head = [];
		self::$headLinks = [];
		self::$feeds = [];
		self::$tableDrag = [];
		self::$libraries = [];
		self::$breadcrumb = null;
		self::$pageContent = null;
	}
}
