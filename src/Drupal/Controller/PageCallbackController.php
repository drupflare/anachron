<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Render\Markup;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use function call_user_func_array;

final class PageCallbackController implements ContainerInjectionInterface
{
	public static function create(ContainerInterface $container)
	{
		return new self();
	}

	public function getTitle(RouteMatchInterface $routeMatch): string
	{
		$route = $routeMatch->getRouteObject();
		assert($route !== null);
		$callback = $route->getDefault('_custom_title_callback');
		if (!is_callable($callback)) {
			return '';
		}
		$arguments = (array) $route->getDefault('_custom_title_arguments');
		foreach ($arguments as &$argument) {
			if (
				is_string($argument) &&
				($placeholder = preg_filter('/(^{)(.*)(}$)/', '$2', $argument))
			) {
				$argument = $routeMatch->getParameter($placeholder);
			}
		}
		$title = call_user_func_array($callback, $arguments);
		return is_scalar($title) || $title instanceof \Stringable ? (string) $title : '';
	}

	public function getPage(RouteMatchInterface $routeMatch, Request $request): array
	{
		$route = $routeMatch->getRouteObject();
		assert($route !== null);
		if ($route->hasOption('include file')) {
			$includePath = $route->getOption('include file');
			assert(is_string($includePath));
			if (file_exists($includePath)) {
				require_once $includePath;
			}
		}
		$callback = $route->getDefault('_menu_callback');
		if (!is_callable($callback)) {
			throw new NotFoundHttpException();
		}
		$arguments = (array) $route->getDefault('_custom_page_arguments');
		foreach ($arguments as &$argument) {
			if (
				is_string($argument) &&
				($placeholder = preg_filter('/(^{)(.*)(}$)/', '$2', $argument))
			) {
				$argument = $routeMatch->getParameter($placeholder);
			}
		}
		$result = call_user_func_array($callback, array_values($arguments));
		// Drupal 7 callbacks answered these integers where Drupal 11 throws
		match ($result) {
			MENU_NOT_FOUND => throw new NotFoundHttpException(),
			MENU_ACCESS_DENIED => throw new AccessDeniedHttpException(),
			MENU_SITE_OFFLINE => throw new ServiceUnavailableHttpException(),
			default => null,
		};
		if (LegacyPageState::pageContent() !== null) {
			return LegacyPageState::pageContent();
		}
		return match (true) {
			is_array($result) => $result,
			is_string($result) || $result instanceof MarkupInterface => [
				'#markup' => Markup::create((string) $result),
			],
			default => [],
		};
	}
}
