<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Template;

use Drupal\Component\Utility\Html;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Theme\Registry;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class RetrofitExtension extends AbstractExtension
{
	public function __construct(private readonly Registry $themeRegistry) {}

	/**
	 * @return \Twig\TwigFunction[]
	 */
	public function getFunctions(): array
	{
		return [
			new TwigFunction(
				'retrofit_theme_function',
				[$this, 'theme'],
				['needs_context' => true],
			),
			new TwigFunction(
				'retrofit_theme_phptemplate',
				[$this, 'phptemplate'],
				['needs_context' => true],
			),
		];
	}

	/**
	 * @param array{theme_hook_original: string} $context
	 */
	public function theme(array $context): MarkupInterface|string
	{
		$hook = $context['theme_hook_original'];
		$themeFunction =
			\Drupal::service('theme.registry')->get()[$hook]['retrofit function'] ??
			'theme_' . $hook;
		if (function_exists($themeFunction)) {
			return Markup::create($themeFunction($context));
		}
		return '';
	}

	/**
	 * @param array{theme_hook_original: string} $context
	 */
	public function phptemplate(array $context): MarkupInterface|string
	{
		$theme_hook = $context['theme_hook_original'];
		/** @var array{path: string, template: string, phptemplate?: string} $info */
		$info = $this->themeRegistry->getRuntime()->get($theme_hook);
		$template_file = $info['phptemplate'] ?? '';
		if (!file_exists($template_file)) {
			return '';
		}
		if ($theme_hook === 'html') {
			$context = self::drupalSevenHtml($context);
		}
		// a drupal 7 template reads $node->nid and $account->name off the entities it is given
		$context = array_map([LegacyEntity::class, 'wrap'], $context);
		extract($context, EXTR_SKIP);
		ob_start();
		include $template_file;
		return Markup::create(ob_get_clean() ?: '');
	}

	/**
	 * Gives html.tpl.php the strings Drupal 7's template_process_html() made.
	 *
	 * Drupal 11 hands over render arrays and a list for the title, and fills the head, styles and
	 * scripts in later through placeholders.
	 *
	 * @param array<string, mixed> $variables
	 *   The template variables.
	 *
	 * @return array<string, mixed>
	 *   The variables as Drupal 7 named and shaped them.
	 */
	public static function drupalSevenHtml(array $variables): array
	{
		foreach (['page', 'page_top', 'page_bottom'] as $key) {
			if (is_array($variables[$key] ?? null)) {
				$variables[$key] = \Drupal::service('renderer')->render($variables[$key]);
			}
		}
		if (is_array($variables['head_title'] ?? null)) {
			// the template prints this unescaped; drupal 7 had escaped each part, drupal 11 has not
			$variables['head_title'] = implode(
				' | ',
				array_map(
					static fn(mixed $part): string => $part instanceof MarkupInterface
						? (string) $part
						: Html::escape((string) $part),
					$variables['head_title'],
				),
			);
		}
		$token = (string) ($variables['placeholder_token'] ?? '');
		$slot = static fn(string $name): MarkupInterface => Markup::create(
			"<$name-placeholder token=\"$token\">",
		);
		$variables['head'] = $slot('head');
		$variables['styles'] = $slot('css');
		$variables['scripts'] = $slot('js');
		$variables['page_bottom'] = Markup::create(
			($variables['page_bottom'] ?? '') . $slot('js-bottom'),
		);
		$classes = $variables['attributes']['class'] ?? [];
		$variables['classes'] = Html::escape(
			implode(' ', array_map(strval(...), (array) $classes)),
		);
		return $variables;
	}
}
