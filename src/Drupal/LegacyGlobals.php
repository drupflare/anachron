<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal;

use Drupflare\Anachron\Drupal\Language\GlobalLanguage;
use Drupflare\Anachron\Drupal\User\GlobalUser;

/**
 * Sets the globals Drupal 7 code reads for a job that never went through a request.
 *
 * An enable or a continuation runs hooks with no request events, so `$language`, `$base_path` and
 * `$install_state` are unset where a Drupal 7 module expects them.
 */
final class LegacyGlobals
{
	/**
	 * Whether the language globals were set here rather than by a request.
	 */
	private static bool $languageIsFallback = false;

	/**
	 * Sets each of the globals that is not set yet.
	 */
	public static function ensure(): void
	{
		self::ensureBasePath();
		if (!array_key_exists('install_state', $GLOBALS)) {
			$GLOBALS['install_state'] = null;
		}
		if (!\Drupal::hasContainer()) {
			return;
		}
		// drupal 7 always had $user; an install on the command line sets none
		if (!isset($GLOBALS['user']) && \Drupal::hasService('current_user')) {
			$GLOBALS['user'] = new GlobalUser(\Drupal::currentUser()->getAccount());
		}
		if (!isset($GLOBALS['theme_key']) && \Drupal::hasService('config.factory')) {
			$theme = \Drupal::config('system.theme')->get('default');
			if (is_string($theme) && $theme !== '') {
				$GLOBALS['theme_key'] = $theme;
			}
		}
		if (isset($GLOBALS['language'])) {
			return;
		}
		try {
			$manager = \Drupal::languageManager();
			foreach ($manager->getLanguageTypes() as $type) {
				$name = $type === 'language_interface' ? 'language' : $type;
				$GLOBALS[$name] ??= new GlobalLanguage($manager->getCurrentLanguage($type));
			}
			self::$languageIsFallback = true;
		} catch (\Throwable) {
			// the container is still being built, so the next hook tries again
		}
	}

	/**
	 * Sets the base path when no request has, so a file URL built outside a request does not warn.
	 */
	public static function ensureBasePath(): void
	{
		$GLOBALS['base_path'] ??= '/';
	}

	/**
	 * Drops the fallback languages, so the language the request negotiates is the one that is set.
	 */
	public static function dropFallbackLanguage(): void
	{
		if (!self::$languageIsFallback) {
			return;
		}
		self::$languageIsFallback = false;
		unset($GLOBALS['language'], $GLOBALS['language_content'], $GLOBALS['language_url']);
	}
}
