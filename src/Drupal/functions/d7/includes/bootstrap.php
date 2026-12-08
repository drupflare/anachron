<?php

/**
 * @file
 * Drupal 7 functions from includes/bootstrap.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Site\Settings;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;

if (!function_exists('drupal_anonymous_user')) {
	/**
	 * Returns the anonymous user, as Drupal 7's drupal_anonymous_user() did.
	 *
	 * Drupal 7 returned a stdClass. Drupal 11 returns a user entity with uid 0. The hostname and
	 * cache properties of the Drupal 7 object are not set.
	 *
	 * @return UserInterface
	 *   The anonymous user.
	 */
	function drupal_anonymous_user()
	{
		return User::getAnonymousUser();
	}
}

if (!function_exists('drupal_placeholder')) {
	/**
	 * Wraps text in a placeholder element, as Drupal 7's drupal_placeholder() did.
	 *
	 * @param string $text
	 *   The text to escape and wrap.
	 *
	 * @return string
	 *   The markup.
	 */
	function drupal_placeholder($text)
	{
		return '<em class="placeholder">' . Html::escape((string) $text) . '</em>';
	}
}

if (!function_exists('drupal_random_bytes')) {
	/**
	 * Returns a string of random bytes, as Drupal 7's drupal_random_bytes() did.
	 *
	 * @param int $count
	 *   The number of bytes to return.
	 *
	 * @return string
	 *   The random bytes.
	 */
	function drupal_random_bytes($count)
	{
		return $count > 0 ? random_bytes($count) : '';
	}
}

if (!function_exists('drupal_array_merge_deep')) {
	/**
	 * Merges arrays recursively, as Drupal 7's drupal_array_merge_deep() did.
	 *
	 * @param array ...$arrays
	 *   The arrays to merge.
	 *
	 * @return array
	 *   The merged array.
	 */
	function drupal_array_merge_deep(...$arrays)
	{
		return NestedArray::mergeDeepArray($arrays);
	}
}

if (!function_exists('drupal_installation_attempted')) {
	/**
	 * Tells whether the current request runs the installer, as Drupal 7's drupal_installation_attempted() did.
	 *
	 * @return bool
	 *   True when MAINTENANCE_MODE is 'install'.
	 */
	function drupal_installation_attempted()
	{
		return defined('MAINTENANCE_MODE') && MAINTENANCE_MODE === 'install';
	}
}

if (!function_exists('request_path')) {
	/**
	 * Returns the current request path without a leading slash, as Drupal 7's request_path() did.
	 *
	 * The path is not resolved through path aliases. The front page is an empty string.
	 *
	 * @return string
	 *   The request path.
	 */
	function request_path()
	{
		return trim(Drupal::service('path.current')->getPath(), '/');
	}
}

if (!function_exists('drupal_load')) {
	/**
	 * Includes a module or theme file, as Drupal 7's drupal_load() did.
	 *
	 * Modules load through the module handler. Themes include their .theme file. Theme engines have
	 * no Drupal 11 equivalent, so drupal_load('theme_engine', ...) returns false.
	 *
	 * @param string $type
	 *   The extension type: module or theme.
	 * @param string $name
	 *   The machine name.
	 *
	 * @return bool
	 *   True when the file is loaded or was loaded before.
	 */
	function drupal_load($type, $name)
	{
		static $files = [];
		if (isset($files[$type][$name])) {
			return true;
		}
		if ($type === 'module') {
			if (!Drupal::moduleHandler()->moduleExists($name)) {
				return false;
			}
			Drupal::moduleHandler()->load($name);
		} elseif ($type === 'theme') {
			$list = Drupal::service('extension.list.theme');
			if (!$list->exists($name)) {
				return false;
			}
			$file = $list->getPath($name) . '/' . $name . '.theme';
			if (!is_file($file)) {
				return false;
			}
			require_once $file;
		} else {
			return false;
		}
		$files[$type][$name] = true;
		return true;
	}
}

if (!function_exists('drupal_add_http_header')) {
	/**
	 * Sets an HTTP response header, as Drupal 7's drupal_add_http_header() did.
	 *
	 * The header is stored for the request and applied to the response by LegacyResponseHeaders.
	 *
	 * @param string $name
	 *   The header name, or Status.
	 * @param string|false $value
	 *   The value. False unsets the header.
	 * @param bool $append
	 *   Whether to append to an existing value.
	 */
	function drupal_add_http_header($name, $value, $append = false)
	{
		LegacyResponseHeaders::add(
			$name,
			$value === false ? false : (string) $value,
			(bool) $append,
		);
	}
}

if (!function_exists('drupal_get_http_header')) {
	/**
	 * Returns the HTTP response headers set for this request, as Drupal 7's drupal_get_http_header() did.
	 *
	 * @param string|null $name
	 *   The header name. Null returns every header keyed by lowercase name.
	 *
	 * @return string|false|null|array
	 *   The value, false when unset, null when not set, or the full list.
	 */
	function drupal_get_http_header($name = null)
	{
		return LegacyResponseHeaders::get($name);
	}
}

if (!function_exists('drupal_send_headers')) {
	/**
	 * Adds the default headers that are not set yet, as Drupal 7's drupal_send_headers() did.
	 *
	 * The headers are applied to the response when it is built, not written to the socket now.
	 *
	 * @param array $default_headers
	 *   Header values keyed by name.
	 * @param bool $only_default
	 *   Unused. Drupal 7 used it to skip headers already sent.
	 */
	function drupal_send_headers($default_headers = [], $only_default = false)
	{
		foreach ($default_headers as $name => $value) {
			if (LegacyResponseHeaders::get($name) === null) {
				LegacyResponseHeaders::add($name, (string) $value);
			}
		}
	}
}

if (!function_exists('drupal_page_is_cacheable')) {
	/**
	 * Sets or reports whether the page may be cached, as Drupal 7's drupal_page_is_cacheable() did.
	 *
	 * A false flag triggers the Drupal 11 page cache kill switch, so the response is not stored.
	 *
	 * @param bool|null $allow_caching
	 *   The flag, or null to read it.
	 *
	 * @return bool
	 *   True when the flag is set, the request is GET or HEAD, and PHP is not running on the CLI.
	 */
	function drupal_page_is_cacheable($allow_caching = null)
	{
		static $allow_caching_static = true;
		if ($allow_caching !== null) {
			$allow_caching_static = (bool) $allow_caching;
			if (!$allow_caching_static) {
				Drupal::service('page_cache_kill_switch')->trigger();
			}
		}
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		return $allow_caching_static &&
			($method === 'GET' || $method === 'HEAD') &&
			PHP_SAPI !== 'cli';
	}
}

if (!function_exists('registry_rebuild')) {
	/**
	 * Rebuilds the registries that Drupal 11 keeps, as Drupal 7's registry_rebuild() did.
	 *
	 * Drupal 7 rebuilt its class file registry. Drupal 11 autoloads classes without a registry, so
	 * this clears the theme registry, the plugin definition caches and the router instead.
	 */
	function registry_rebuild()
	{
		Drupal::service('theme.registry')->reset();
		Drupal::service('plugin.cache_clearer')->clearCachedDefinitions();
		Drupal::service('router.builder')->rebuild();
	}
}

if (!function_exists('language_list')) {
	/**
	 * Returns the configured languages, as Drupal 7's language_list() did.
	 *
	 * @param string $field
	 *   'language' for the languages keyed by code. Any other property keys the result by that
	 *   property, and 'enabled' and 'weight' hold nested arrays.
	 *
	 * @return array
	 *   Language objects keyed by the requested field.
	 */
	function language_list($field = 'language')
	{
		static $languages = null;
		if ($languages === null) {
			$languages = [];
			foreach (ConfigurableLanguage::loadMultiple() as $language) {
				$object = _legacy_language_object($language);
				$languages[] = $object;
			}
			usort($languages, fn($a, $b) => [$a->weight, $a->name] <=> [$b->weight, $b->name]);
		}
		return _legacy_language_index($languages, $field);
	}
}

if (!function_exists('language_default')) {
	/**
	 * Returns the default language, as Drupal 7's language_default() did.
	 *
	 * @param string|null $property
	 *   A property of the language object to return instead of the object.
	 *
	 * @return object|mixed
	 *   The default language object, or the named property of it.
	 */
	function language_default($property = null)
	{
		$default = \Drupal::languageManager()->getDefaultLanguage();
		$object = _legacy_language_object(ConfigurableLanguage::load($default->getId()));
		return $property ? $object->$property : $object;
	}
}

if (!function_exists('drupal_random_key')) {
	/**
	 * Returns a URL-safe base64 string of random bytes, as Drupal 7's drupal_random_key() did.
	 *
	 * @param int $byte_count
	 *   The number of random bytes to encode before base64 encoding.
	 *
	 * @return string
	 *   The encoded key.
	 */
	function drupal_random_key($byte_count = 32)
	{
		return Crypt::randomBytesBase64($byte_count);
	}
}

if (!function_exists('drupal_get_user_timezone')) {
	/**
	 * Returns the time zone for the current user, as Drupal 7's drupal_get_user_timezone() did.
	 *
	 * @return string
	 *   The user's time zone when the user has one and configurable time zones are on,
	 *   otherwise the site default time zone.
	 */
	function drupal_get_user_timezone()
	{
		$uid = \Drupal::currentUser()->id();
		if (variable_get('configurable_timezones', 1) && $uid) {
			$user = User::load($uid);
			if ($user instanceof User && $user->getTimeZone()) {
				return $user->getTimeZone();
			}
		}
		return variable_get('date_default_timezone', date_default_timezone_get());
	}
}

if (!function_exists('drupal_multilingual')) {
	/**
	 * Tells whether more than one language is enabled, as Drupal 7's drupal_multilingual() did.
	 *
	 * @return bool
	 *   True when the site has more than one language.
	 */
	function drupal_multilingual()
	{
		return count(\Drupal::languageManager()->getLanguages()) > 1;
	}
}

if (!function_exists('timer_read')) {
	/**
	 * Returns the elapsed milliseconds of a named timer, as Drupal 7's timer_read() did.
	 *
	 * @param string $name
	 *   The timer name used with timer_start().
	 *
	 * @return float
	 *   The elapsed time in milliseconds.
	 */
	function timer_read($name)
	{
		global $timers;

		if (isset($timers[$name]['start'])) {
			$diff = round((microtime(true) - $timers[$name]['start']) * 1000, 2);
			if (isset($timers[$name]['time'])) {
				$diff += $timers[$name]['time'];
			}
			return $diff;
		}
		return $timers[$name]['time'];
	}
}

if (!function_exists('ip_address')) {
	/**
	 * Returns the client IP address, as Drupal 7's ip_address() did.
	 *
	 * Honours the reverse_proxy settings. The result is cached for the request.
	 *
	 * @return string
	 *   The client IP address.
	 */
	function ip_address()
	{
		static $ip_address = null;

		if ($ip_address !== null) {
			return $ip_address;
		}

		$request = \Drupal::request();
		$ip_address = $request->getClientIp();
		if (variable_get('reverse_proxy', 0)) {
			$reverse_proxy_header = variable_get('reverse_proxy_header', 'HTTP_X_FORWARDED_FOR');
			$forwarded_for = $request->server->get($reverse_proxy_header);
			if (!empty($forwarded_for)) {
				$reverse_proxy_addresses = variable_get('reverse_proxy_addresses', []);
				$forwarded = array_map('trim', explode(',', $forwarded_for));
				$forwarded[] = $ip_address;
				$untrusted = array_diff($forwarded, $reverse_proxy_addresses);
				if (!empty($untrusted)) {
					$ip_address = array_pop($untrusted);
				} else {
					$ip_address = array_shift($forwarded);
				}
			}
		}

		return $ip_address;
	}
}

if (!function_exists('drupal_page_get_cache')) {
	/**
	 * Returns the cached page for this request, as Drupal 7's drupal_page_get_cache() did.
	 *
	 * @param bool $check_only
	 *   When true, returns whether a cache hit has happened in this request.
	 *
	 * @return object|false|null
	 *   The cache item, false on a miss, or null when the page is not cacheable.
	 */
	function drupal_page_get_cache($check_only = false)
	{
		static $cache_hit = false;

		if ($check_only) {
			return $cache_hit;
		}

		if (drupal_page_is_cacheable()) {
			$cache = cache_get(
				\Drupal::request()->getSchemeAndHttpHost() . request_uri(),
				'cache_page',
			);
			if ($cache !== false) {
				$cache_hit = true;
			}
			return $cache;
		}
		return null;
	}
}

if (!function_exists('drupal_serve_page_from_cache')) {
	/**
	 * Sends a cached page and its headers, as Drupal 7's drupal_serve_page_from_cache() did.
	 *
	 * @param \stdClass $cache
	 *   The cache item with 'data' (body, headers, page_compressed) and 'created'.
	 */
	function drupal_serve_page_from_cache(stdClass $cache)
	{
		$page_compression = !empty($cache->data['page_compressed']);
		$return_compressed =
			$page_compression &&
			isset($_SERVER['HTTP_ACCEPT_ENCODING']) &&
			strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false;

		$hook_boot_headers = drupal_get_http_header();

		$default_headers = [];

		foreach ($cache->data['headers'] as $name => $value) {
			$name_lower = strtolower($name);
			if (
				in_array(
					$name_lower,
					['content-location', 'expires', 'cache-control', 'vary'],
					true,
				) &&
				!isset($hook_boot_headers[$name_lower])
			) {
				drupal_add_http_header($name, $value);
				unset($cache->data['headers'][$name]);
			}
		}

		$max_age =
			!\Drupal::request()->cookies->has(session_name()) || isset($hook_boot_headers['vary'])
				? variable_get('page_cache_maximum_age', 0)
				: 0;
		$default_headers['Cache-Control'] = 'public, max-age=' . $max_age;

		$etag = '"' . $cache->created . '-' . intval($return_compressed) . '"';
		header('Etag: ' . $etag);

		$if_modified_since = isset($_SERVER['HTTP_IF_MODIFIED_SINCE'])
			? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'])
			: false;
		$if_none_match = isset($_SERVER['HTTP_IF_NONE_MATCH'])
			? stripslashes($_SERVER['HTTP_IF_NONE_MATCH'])
			: false;

		if (
			$if_modified_since &&
			$if_none_match &&
			$if_none_match == $etag &&
			$if_modified_since == $cache->created
		) {
			header($_SERVER['SERVER_PROTOCOL'] . ' 304 Not Modified');
			drupal_send_headers($default_headers);
			return;
		}

		foreach ($cache->data['headers'] as $name => $value) {
			drupal_add_http_header($name, $value);
		}

		$default_headers['Last-Modified'] = gmdate('D, d M Y H:i:s \G\M\T', $cache->created);
		$default_headers['Expires'] = 'Sun, 19 Nov 1978 05:00:00 GMT';

		drupal_send_headers($default_headers);

		if (!isset($hook_boot_headers['vary']) && !variable_get('omit_vary_cookie')) {
			header('Vary: Cookie');
		}

		if ($page_compression) {
			header('Vary: Accept-Encoding', false);
			if ($return_compressed) {
				ini_set('zlib.output_compression', '0');
				header('Content-Encoding: gzip');
			} else {
				$cache->data['body'] = gzinflate(substr(substr($cache->data['body'], 10), 0, -8));
			}
		}

		print $cache->data['body'];
	}
}

if (!function_exists('timer_start')) {
	/**
	 * Starts a named timer, as Drupal 7's timer_start() did.
	 *
	 * @param string $name
	 *   The timer name. Starting a running timer restarts it and adds to its count.
	 */
	function timer_start($name)
	{
		global $timers;

		$timers[$name]['start'] = microtime(true);
		$timers[$name]['count'] = isset($timers[$name]['count']) ? ++$timers[$name]['count'] : 1;
	}
}

if (!function_exists('timer_stop')) {
	/**
	 * Stops a named timer and adds the elapsed time, as Drupal 7's timer_stop() did.
	 *
	 * @param string $name
	 *   The timer name.
	 *
	 * @return array|null
	 *   The timer with its start, count and time (in milliseconds), or null if it was never started.
	 */
	function timer_stop($name)
	{
		global $timers;

		if (isset($timers[$name]['start'])) {
			$diff = round((microtime(true) - $timers[$name]['start']) * 1000, 2);
			$timers[$name]['time'] = isset($timers[$name]['time'])
				? $timers[$name]['time'] + $diff
				: $diff;
			unset($timers[$name]['start']);
		}

		return $timers[$name] ?? null;
	}
}

if (!function_exists('drupal_validate_utf8')) {
	/**
	 * Checks that a string is valid UTF-8, as Drupal 7's drupal_validate_utf8() did.
	 *
	 * @param string $text
	 *   The string to check.
	 *
	 * @return bool
	 *   True for an empty string or valid UTF-8.
	 */
	function drupal_validate_utf8($text)
	{
		if (strlen($text) == 0) {
			return true;
		}
		return preg_match('/^./us', $text) == 1;
	}
}

if (!function_exists('drupal_hmac_base64')) {
	/**
	 * Returns a URL-safe base64 HMAC-SHA256, as Drupal 7's drupal_hmac_base64() did.
	 *
	 * @param string $data
	 *   The data to sign.
	 * @param string $key
	 *   The key.
	 *
	 * @return string
	 *   The signature without padding, with + and / replaced by - and _.
	 */
	function drupal_hmac_base64($data, $key)
	{
		$hmac = base64_encode(hash_hmac('sha256', (string) $data, (string) $key, true));
		return strtr($hmac, ['+' => '-', '/' => '_', '=' => '']);
	}
}

if (!function_exists('drupal_get_hash_salt')) {
	/**
	 * Returns the hash salt, as Drupal 7's drupal_get_hash_salt() did.
	 *
	 * Uses the hash_salt setting. When it is empty, falls back to a hash of the database
	 * connection options, as Drupal 7 did with $databases.
	 *
	 * @return string
	 *   The hash salt.
	 */
	function drupal_get_hash_salt()
	{
		$salt = Settings::get('hash_salt');
		return empty($salt)
			? hash('sha256', serialize(\Drupal::database()->getConnectionOptions()))
			: $salt;
	}
}

if (!function_exists('drupal_bootstrap')) {
	/**
	 * Brings the site to a bootstrap phase, as Drupal 7's drupal_bootstrap() did.
	 *
	 * Drupal 11 runs the kernel to full bootstrap before any code that calls this runs, so
	 * there is no phase left to run.
	 *
	 * @param int|null $phase
	 *   Ignored.
	 * @param bool $new_phase
	 *   Ignored.
	 */
	function drupal_bootstrap($phase = null, $new_phase = true) {}
}

if (!function_exists('registry_update')) {
	/**
	 * Rebuilds the registry of theme and module hooks, as Drupal 7's registry_update() did.
	 */
	function registry_update()
	{
		registry_rebuild();
	}
}

if (!function_exists('language_types')) {
	/**
	 * Returns the language type names, as Drupal 7's language_types() did.
	 *
	 * @return string[]
	 *   The type names: 'language', 'language_content' and 'language_url' by default.
	 */
	function language_types()
	{
		return array_keys(
			variable_get('language_types', [
				'language' => true,
				'language_content' => false,
				'language_url' => false,
			]),
		);
	}
}

if (!function_exists('drupal_autoload_class')) {
	/**
	 * Loads a class through the registry, as Drupal 7's drupal_autoload_class() did.
	 *
	 * Drupal 7 answered nothing, so `if (!drupal_autoload_class('X'))` is true and the caller
	 * includes the file itself. The files[] registry of the delivered modules does the loading.
	 *
	 * @param string $class
	 *   The class name.
	 */
	function drupal_autoload_class($class)
	{
		class_exists((string) $class);
	}
}

if (!function_exists('drupal_autoload_interface')) {
	/**
	 * Loads an interface through the registry, as Drupal 7's drupal_autoload_interface() did.
	 *
	 * @param string $interface
	 *   The interface name.
	 */
	function drupal_autoload_interface($interface)
	{
		interface_exists((string) $interface);
	}
}

if (!function_exists('drupal_autoload_trait')) {
	/**
	 * Loads a trait through the registry, as Drupal 7's drupal_autoload_trait() did.
	 *
	 * @param string $trait
	 *   The trait name.
	 */
	function drupal_autoload_trait($trait)
	{
		trait_exists((string) $trait);
	}
}
