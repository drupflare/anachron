<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Render;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\Renderer;

/**
 * The renderer, calling procedural render callbacks the way Drupal 7 did.
 *
 * Drupal 11 refuses a `#pre_render`, `#post_render`, `#access_callback` or `#lazy_builder` that is
 * a bare function name, because a render array built from user input could name any function.
 * Drupal 7 modules use nothing else. A name that resolves to a function written in PHP outside
 * Drupal's own `core` directory is called. Internal functions and core's are still refused, so a
 * render array cannot reach `system()` or a core helper through this door. A method callback is
 * checked by core as before.
 */
class LegacyRenderer extends Renderer
{
	/**
	 * Performs a render callback, trusting procedural functions of the delivered code.
	 *
	 * @param string $callback_type
	 *   The kind of callback, such as `#pre_render`.
	 * @param string|callable $callback
	 *   The callback to perform.
	 * @param array<int|string, mixed> $args
	 *   The arguments to pass.
	 */
	protected function doCallback($callback_type, $callback, array $args)
	{
		if (is_string($callback) && !str_contains($callback, '::') && !function_exists($callback)) {
			self::loadAlterIncludes();
		}
		$callable = $this->callableResolver->getCallableFromDefinition($callback);
		if (is_string($callable) && self::isDeliveredFunction($callable)) {
			return $callable(...array_values($args));
		}
		return parent::doCallback($callback_type, $callback, $args);
	}

	/**
	 * Renders an element after dropping the scalar children Drupal 7 skipped.
	 *
	 * @param array<int|string, mixed> $elements
	 *   The element.
	 * @param RenderContext $context
	 *   The render context.
	 */
	protected function doRender(array &$elements, RenderContext $context): string|MarkupInterface
	{
		LegacyElements::dropScalarChildren($elements);
		return parent::doRender($elements, $context);
	}

	/**
	 * Runs the element info alter on an empty list, once per process.
	 *
	 * The alter is where a Drupal 7 module includes the file that defines its callbacks. Core
	 * caches the altered definitions, so a process that reads them from the cache never ran it.
	 */
	private static function loadAlterIncludes(): void
	{
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;
		$types = [];
		try {
			\Drupal::moduleHandler()->alter('element_info', $types);
		} catch (\Throwable) {
			// a callback that is still undefined fails in core's resolver with its own message
		}
	}

	private static function isDeliveredFunction(string $name): bool
	{
		if (str_contains($name, '::') || !function_exists($name)) {
			return false;
		}
		$function = new \ReflectionFunction($name);
		if ($function->isInternal()) {
			return false;
		}
		$file = (string) $function->getFileName();
		return !str_starts_with($file, \Drupal::root() . '/core/');
	}
}
