<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Translation;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationManager;

/**
 * The string translation manager, with Drupal 7's `!placeholder` rewritten before it is formatted.
 */
class LegacyTranslationManager extends TranslationManager
{
	/**
	 * Translates a string, and rewrites its `!` placeholders in the string and the markup object.
	 *
	 * The caller formats the returned string with the object's arguments, so the arguments are
	 * replaced on the object.
	 *
	 * @param \Drupal\Core\StringTranslation\TranslatableMarkup $translated_string
	 *   The string to translate.
	 */
	public function translateString(TranslatableMarkup $translated_string)
	{
		$string = parent::translateString($translated_string);
		$args = $translated_string->getArguments();
		if (!LegacyPlaceholders::has($args)) {
			return $string;
		}
		[$string, $args] = LegacyPlaceholders::convert((string) $string, $args);
		\Closure::bind(
			function (array $args): void {
				$this->arguments = $args;
			},
			$translated_string,
			FormattableMarkup::class,
		)($args);
		return $string;
	}
}
