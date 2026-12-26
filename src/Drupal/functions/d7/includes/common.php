<?php

/**
 * @file
 * Drupal 7 functions from includes/common.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Render\Element;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use Drupflare\Anachron\Php\CompatibilityRecord;
use GuzzleHttp\Exception\GuzzleException;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

if (!function_exists('drupal_html_id')) {
	/**
	 * Cleans an HTML ID and makes it unique on the page, as Drupal 7's drupal_html_id() did.
	 *
	 * Drupal 11 appends a random suffix instead of a counter during Ajax requests. Drupal 7 read
	 * the IDs already in use from $_POST['ajax_html_ids'].
	 *
	 * @param string $id
	 *   The ID to clean.
	 *
	 * @return string
	 *   The cleaned, unique ID.
	 */
	function drupal_html_id($id)
	{
		return Html::getUniqueId($id);
	}
}

if (!function_exists('format_username')) {
	/**
	 * Returns the display name of an account, as Drupal 7's format_username() did.
	 *
	 * The result is not escaped. Callers print it through check_plain() or Html::escape().
	 *
	 * @param \Drupal\Core\Session\AccountInterface $account
	 *   The account to name.
	 *
	 * @return string
	 *   The display name, with the 'username' alter applied.
	 */
	function format_username($account)
	{
		$name = $account->getDisplayName();
		Drupal::moduleHandler()->alter('username', $name, $account);
		return $name;
	}
}

if (!function_exists('drupal_explode_tags')) {
	/**
	 * Splits a string of comma-separated tags into an array, as Drupal 7's drupal_explode_tags() did.
	 *
	 * Quoted tags may contain commas, and doubled quotes inside them are unescaped.
	 *
	 * @param string $tags
	 *   The tag string, such as: foo, "somecompany, llc", bar.
	 *
	 * @return string[]
	 *   The unique, trimmed, non-empty tags in input order.
	 */
	function drupal_explode_tags($tags)
	{
		$regexp = '%(?:^|,\ *)("(?>[^"]*)(?>""[^"]* )*"|(?: [^",]*))%x';
		preg_match_all($regexp, (string) $tags, $matches);
		$typed_tags = array_unique($matches[1]);

		$tags = [];
		foreach ($typed_tags as $tag) {
			$tag = trim(str_replace('""', '"', preg_replace('/^"(.*)"$/', '$1', $tag)));
			if ($tag !== '') {
				$tags[] = $tag;
			}
		}
		return $tags;
	}
}

if (!function_exists('drupal_parse_url')) {
	/**
	 * Splits a URL into path, query and fragment, as Drupal 7's drupal_parse_url() did.
	 *
	 * @param string $url
	 *   The URL to split.
	 *
	 * @return array
	 *   The keys path, query (an array of parameters) and fragment.
	 */
	function drupal_parse_url($url)
	{
		return UrlHelper::parse($url);
	}
}

if (!function_exists('drupal_parse_dependency')) {
	/**
	 * Parses a module dependency string such as "views (>=7.x-3.0)", as Drupal 7 did.
	 *
	 * @param string $dependency
	 *   The dependency string, optionally prefixed with a project name and a colon.
	 *
	 * @return array
	 *   The keys name, original_version, project and versions, when present.
	 */
	function drupal_parse_dependency($dependency)
	{
		$value = [];
		if (strpos($dependency, ':')) {
			[$project_name, $dependency] = explode(':', $dependency);
			$value['project'] = $project_name;
		}

		$p_op = '(?P<operation>!=|==|=|<|<=|>|>=|<>)?';
		$p_core = '(?:7\.x-)?';
		$p_major = '(?P<major>\d+)';
		$p_minor = '(?P<minor>(?:\d+|x)(?:-[A-Za-z]+\d+)?)';
		$parts = explode('(', $dependency, 2);
		$value['name'] = trim($parts[0]);
		if (isset($parts[1])) {
			$value['original_version'] = ' (' . $parts[1];
			foreach (explode(',', $parts[1]) as $version) {
				if (preg_match("/^\s*$p_op\s*$p_core$p_major\.$p_minor/", $version, $matches)) {
					$op = !empty($matches['operation']) ? $matches['operation'] : '=';
					if ($matches['minor'] == 'x') {
						// 2.x is any 2.* version; version_compare() reads it as below 2.0
						if ($op == '>' || $op == '<=') {
							$matches['major']++;
						}
						if ($op == '=' || $op == '==') {
							$value['versions'][] = [
								'op' => '<',
								'version' => $matches['major'] + 1 . '.x',
							];
							$op = '>=';
						}
					}
					$value['versions'][] = [
						'op' => $op,
						'version' => $matches['major'] . '.' . $matches['minor'],
					];
				}
			}
		}
		return $value;
	}
}

if (!function_exists('check_url')) {
	/**
	 * Strips dangerous protocols from a URI and escapes it, as Drupal 7's check_url() did.
	 *
	 * @param string $uri
	 *   The URI to check.
	 *
	 * @return string
	 *   The escaped URI, safe for an HTML attribute.
	 */
	function check_url($uri)
	{
		return Html::escape(UrlHelper::stripDangerousProtocols($uri));
	}
}

if (!function_exists('url_is_external')) {
	/**
	 * Tells whether a path is an external URL, as Drupal 7's url_is_external() did.
	 *
	 * @param string $path
	 *   The path to test.
	 *
	 * @return bool
	 *   True for an external URL.
	 */
	function url_is_external($path)
	{
		$colonpos = strpos($path, ':');
		$path = str_replace('\\', '/', $path);
		return strpos($path, '//') === 0 ||
			preg_match('/^\p{C}/u', $path) !== 0 ||
			($colonpos !== false &&
				!preg_match('![/?#]!', substr($path, 0, $colonpos)) &&
				UrlHelper::stripDangerousProtocols($path) == $path);
	}
}

if (!function_exists('valid_url')) {
	/**
	 * Checks whether a string is a well-formed URL, as Drupal 7's valid_url() did.
	 *
	 * @param string $url
	 *   The string to check.
	 * @param bool $absolute
	 *   Whether the URL must start with a scheme.
	 *
	 * @return bool
	 *   True if the URL is well formed.
	 */
	function valid_url($url, $absolute = false)
	{
		return UrlHelper::isValid($url, $absolute);
	}
}

if (!function_exists('drupal_set_time_limit')) {
	/**
	 * Sets the script time limit unless it is already unlimited, as Drupal 7 did.
	 *
	 * @param int $time_limit
	 *   The new limit in seconds. Zero means no limit.
	 */
	function drupal_set_time_limit($time_limit)
	{
		if (ini_get('max_execution_time') != 0) {
			@set_time_limit($time_limit);
		}
	}
}

if (!function_exists('drupal_system_listing')) {
	/**
	 * Lists modules or themes matching a mask, as Drupal 7's drupal_system_listing() did.
	 *
	 * For the modules and themes directories the list comes from the extension list. The mask is
	 * matched against NAME.info, the Drupal 7 info file name. Other directories are scanned with
	 * file_scan_directory().
	 *
	 * @param string $mask
	 *   A regular expression.
	 * @param string $directory
	 *   The directory to list: modules, themes or another directory.
	 * @param string $key
	 *   The property to key the result by: name, uri or filename.
	 * @param int $min_depth
	 *   The minimum depth, used only for other directories.
	 *
	 * @return array
	 *   Objects with name, uri and filename, keyed by $key.
	 */
	function drupal_system_listing($mask, $directory, $key = 'name', $min_depth = 1)
	{
		$files = [];
		if ($directory === 'modules' || $directory === 'themes') {
			$type = $directory === 'themes' ? 'theme' : 'module';
			foreach (Drupal::service('extension.list.' . $type)->getList() as $name => $extension) {
				$filename = $name . '.info';
				if (!preg_match($mask, $filename)) {
					continue;
				}
				$file = (object) [
					'name' => $name,
					'uri' => $extension->getPathname(),
					'filename' => $filename,
				];
				$files[$file->{$key} ?? $name] = $file;
			}
			return $files;
		}
		return file_scan_directory($directory, $mask, ['key' => $key, 'min_depth' => $min_depth]);
	}
}

if (!function_exists('drupal_add_html_head')) {
	/**
	 * Adds an element to the page head, as Drupal 7's drupal_add_html_head() did.
	 *
	 * @param array|null $data
	 *   The render element to add. Null returns the stored head.
	 * @param string|null $key
	 *   The key the element is stored under.
	 *
	 * @return array
	 *   The stored head elements.
	 */
	function drupal_add_html_head($data = null, $key = null)
	{
		if ($data !== null && $key !== null) {
			if (!isset($data['#type'])) {
				$data['#type'] = 'html_tag';
			}
			return LegacyPageState::addHead($data, $key);
		}
		return LegacyPageState::head();
	}
}

if (!function_exists('drupal_add_html_head_link')) {
	/**
	 * Adds a link element to the page head, as Drupal 7's drupal_add_html_head_link() did.
	 *
	 * @param array $attributes
	 *   The link attributes, such as rel and href.
	 * @param bool $header
	 *   Whether the link also goes in the HTTP header.
	 */
	function drupal_add_html_head_link($attributes, $header = false)
	{
		LegacyPageState::addHeadLink((array) $attributes, (bool) $header);
	}
}

if (!function_exists('drupal_add_feed')) {
	/**
	 * Adds a feed link to the page, as Drupal 7's drupal_add_feed() did.
	 *
	 * The feed icon is an anchor with the feed-icon class. The Drupal 7 icon image is not added.
	 *
	 * @param string|null $url
	 *   The feed URL. Null returns the stored feed links.
	 * @param string $title
	 *   The feed title.
	 *
	 * @return array
	 *   The stored feed links keyed by URL.
	 */
	function drupal_add_feed($url = null, $title = '')
	{
		if ($url !== null) {
			LegacyPageState::addFeed(
				$url,
				'<a href="' .
					check_url($url) .
					'" class="feed-icon" title="' .
					Html::escape($title) .
					'"></a>',
			);
			drupal_add_html_head_link([
				'rel' => 'alternate',
				'type' => 'application/rss+xml',
				'title' => $title,
				'href' => $url,
			]);
		}
		return LegacyPageState::feeds();
	}
}

if (!function_exists('drupal_add_tabledrag')) {
	/**
	 * Adds table drag behaviour to a table, as Drupal 7's drupal_add_tabledrag() did.
	 *
	 * The settings go to drupalSettings.tableDrag, and core/drupal.tabledrag is attached.
	 *
	 * @param string $table_id
	 *   The table ID.
	 * @param string $action
	 *   The action: match, order or depth.
	 * @param string $relationship
	 *   The relationship: sibling, parent or self.
	 * @param string $group
	 *   The form element class that holds the weight or parent value.
	 * @param string|null $subgroup
	 *   The class of the element the action applies to. Defaults to $group.
	 * @param string|null $source
	 *   The class of the source element. Defaults to the target.
	 * @param bool $hidden
	 *   Whether the element is hidden.
	 * @param int $limit
	 *   The depth limit.
	 */
	function drupal_add_tabledrag(
		$table_id,
		$action,
		$relationship,
		$group,
		$subgroup = null,
		$source = null,
		$hidden = true,
		$limit = 0,
	) {
		$target = $subgroup ?? $group;
		$source = $source ?? $target;
		LegacyPageState::addTabledrag($table_id, $group, [
			'target' => $target,
			'source' => $source,
			'relationship' => $relationship,
			'action' => $action,
			'hidden' => $hidden,
			'limit' => $limit,
		]);
	}
}

if (!function_exists('drupal_set_breadcrumb')) {
	/**
	 * Sets the breadcrumb trail, as Drupal 7's drupal_set_breadcrumb() did.
	 *
	 * @param string[]|null $breadcrumb
	 *   The links as HTML strings. Null returns the stored trail without changing it.
	 *
	 * @return string[]|null
	 *   The stored trail.
	 */
	function drupal_set_breadcrumb($breadcrumb = null)
	{
		if ($breadcrumb !== null) {
			LegacyPageState::setBreadcrumb(array_values((array) $breadcrumb));
		}
		return LegacyPageState::breadcrumb();
	}
}

if (!function_exists('drupal_get_breadcrumb')) {
	/**
	 * Returns the breadcrumb trail for the current page, as Drupal 7's drupal_get_breadcrumb() did.
	 *
	 * Without a trail set by drupal_set_breadcrumb(), the trail comes from the breadcrumb service.
	 *
	 * @return string[]
	 *   The links as HTML strings.
	 */
	function drupal_get_breadcrumb()
	{
		$breadcrumb = drupal_set_breadcrumb();
		if ($breadcrumb !== null) {
			return $breadcrumb;
		}
		$links = [];
		foreach (Drupal::service('breadcrumb')->build(Drupal::routeMatch())->getLinks() as $link) {
			$links[] = (string) $link->toString();
		}
		return $links;
	}
}

if (!function_exists('drupal_set_page_content')) {
	/**
	 * Sets the main content of the page, as Drupal 7's drupal_set_page_content() did.
	 *
	 * @param array|string|null $content
	 *   The content. A string becomes the main render element.
	 *
	 * @return array|null
	 *   The stored content.
	 */
	function drupal_set_page_content($content = null)
	{
		if (!empty($content)) {
			LegacyPageState::setPageContent(
				is_array($content) ? $content : ['main' => ['#markup' => $content]],
			);
		}
		return LegacyPageState::pageContent();
	}
}

if (!function_exists('drupal_json_output')) {
	/**
	 * Prints a value as JSON, as Drupal 7's drupal_json_output() did.
	 *
	 * @param mixed $var
	 *   The value to encode. Null prints nothing.
	 */
	function drupal_json_output($var = null)
	{
		drupal_add_http_header('Content-Type', 'application/json');
		if (isset($var)) {
			echo drupal_json_encode($var);
		}
	}
}

if (!function_exists('drupal_exit')) {
	/**
	 * Runs the exit hooks, saves the session and ends the request, as Drupal 7's drupal_exit() did.
	 *
	 * @param string|null $destination
	 *   The destination passed to hook_exit().
	 */
	function drupal_exit($destination = null)
	{
		if (!defined('MAINTENANCE_MODE') || MAINTENANCE_MODE !== 'update') {
			Drupal::moduleHandler()->invokeAll('exit', [$destination]);
		}
		drupal_session_commit();
		LegacyResponseHeaders::send();
		exit();
	}
}

if (!function_exists('drupal_page_footer')) {
	/**
	 * Runs the exit hooks and saves the session at the end of a page, as Drupal 7's drupal_page_footer() did.
	 */
	function drupal_page_footer()
	{
		Drupal::moduleHandler()->invokeAll('exit');
		drupal_session_commit();
	}
}

if (!function_exists('drupal_http_request')) {
	/**
	 * Performs an HTTP request, as Drupal 7's drupal_http_request() did.
	 *
	 * Options are method, headers, data, timeout, max_redirects and context. Context is not applied,
	 * because the request runs through Guzzle. Connection failures return code -1 instead of the
	 * socket errno.
	 *
	 * @param string $url
	 *   The URL.
	 * @param array $options
	 *   Request options.
	 *
	 * @return stdClass
	 *   The response with code, status_message, headers, data, protocol, request, error, and
	 *   redirect_code and redirect_url after a redirect.
	 */
	function drupal_http_request($url, array $options = [])
	{
		$override_function = variable_get('drupal_http_request_function', false);
		if (!empty($override_function) && function_exists($override_function)) {
			return $override_function($url, $options);
		}

		$result = new stdClass();
		$uri = @parse_url($url);
		if ($uri === false) {
			$result->error = 'unable to parse URL';
			$result->code = -1001;
			return $result;
		}
		if (!isset($uri['scheme'])) {
			$result->error = 'missing schema';
			$result->code = -1002;
			return $result;
		}
		if (!in_array($uri['scheme'], ['http', 'https', 'feed'], true)) {
			$result->error = 'invalid schema ' . $uri['scheme'];
			$result->code = -1003;
			return $result;
		}

		$options += [
			'headers' => [],
			'method' => 'GET',
			'data' => null,
			'max_redirects' => 3,
			'timeout' => 30.0,
			'context' => null,
		];
		$options['headers'] += ['User-Agent' => 'Drupal (+http://drupal.org/)'];
		$method = strtoupper((string) $options['method']);
		$body = is_array($options['data'])
			? http_build_query($options['data'])
			: (string) $options['data'];
		$request_url = preg_replace('/^feed:/i', 'http:', $url);

		try {
			$response = Drupal::httpClient()->request($method, $request_url, [
				'headers' => $options['headers'],
				'body' => $body,
				'timeout' => (float) $options['timeout'],
				'allow_redirects' => [
					'max' => (int) $options['max_redirects'],
					'track_redirects' => true,
				],
				'http_errors' => false,
			]);
		} catch (GuzzleException $e) {
			$result->code = -1;
			$result->error = $e->getMessage();
			variable_set('drupal_http_request_fails', true);
			return $result;
		}

		$result->protocol = 'HTTP/' . $response->getProtocolVersion();
		$result->code = $response->getStatusCode();
		$result->status_message = $response->getReasonPhrase();
		$result->headers = [];
		foreach ($response->getHeaders() as $name => $values) {
			if (str_starts_with(strtolower($name), 'x-guzzle-redirect')) {
				continue;
			}
			$lower = strtolower($name);
			$result->headers[$lower] =
				$lower === 'set-cookie' ? implode(',', $values) : end($values);
		}
		$result->data = (string) $response->getBody();

		$path = ($uri['path'] ?? '/') . (isset($uri['query']) ? '?' . $uri['query'] : '');
		$result->request = $method . ' ' . $path . " HTTP/1.0\r\n";
		foreach ($options['headers'] as $name => $value) {
			$result->request .= $name . ': ' . trim((string) $value) . "\r\n";
		}
		$result->request .= "\r\n" . $body;

		$history = $response->getHeader('X-Guzzle-Redirect-History');
		$statuses = $response->getHeader('X-Guzzle-Redirect-Status-History');
		if ($history !== []) {
			$result->redirect_code = (int) $statuses[0];
			$result->redirect_url = $history[0];
		}

		if (!in_array($result->code, [200, 304, 301, 302, 307], true)) {
			$result->error = $result->status_message;
		}
		return $result;
	}
}

if (!function_exists('drupal_schema_fields_sql')) {
	/**
	 * Lists the field names of a table, as Drupal 7's drupal_schema_fields_sql() did.
	 *
	 * @param string $table
	 *   The table name.
	 * @param string|null $prefix
	 *   A table alias to prefix each field with.
	 *
	 * @return string[]
	 *   The field names, prefixed when $prefix is set.
	 */
	function drupal_schema_fields_sql($table, $prefix = null)
	{
		$schema = drupal_get_schema($table);
		$fields = array_keys($schema['fields']);
		if ($prefix) {
			return array_map(static fn($field) => "$prefix.$field", $fields);
		}
		return $fields;
	}
}

if (!function_exists('element_sort')) {
	/**
	 * Orders two render elements by `#weight`; an element without one weighs 0, as in Drupal 7.
	 */
	function element_sort($a, $b): int
	{
		$weight = static fn(mixed $element) => is_array($element) && isset($element['#weight'])
			? $element['#weight']
			: 0;
		return $weight($a) <=> $weight($b);
	}
}

if (!function_exists('element_info')) {
	/**
	 * Returns the defaults of a render element type, as Drupal 7's element_info() did.
	 *
	 * @param string $type
	 *   The element type, such as textfield.
	 *
	 * @return array
	 *   The defaults with '#type' set, or an empty array for an unknown type.
	 */
	function element_info($type)
	{
		$manager = Drupal::service('plugin.manager.element_info');
		if (!$manager->hasDefinition($type)) {
			return [];
		}
		$info = $manager->getInfo($type);
		$info['#type'] = $type;
		return $info;
	}
}

if (!function_exists('element_info_property')) {
	/**
	 * Returns one default of a render element type, as Drupal 7's element_info_property() did.
	 *
	 * @param string $type
	 *   The element type.
	 * @param string $property_name
	 *   The property to return.
	 * @param mixed $default
	 *   The value when the type does not set the property.
	 *
	 * @return mixed
	 *   The property value, or $default.
	 */
	function element_info_property($type, $property_name, $default = null)
	{
		$info = element_info($type);
		return array_key_exists($property_name, $info) ? $info[$property_name] : $default;
	}
}

if (!function_exists('element_child')) {
	/**
	 * Tells whether an array key names a child element, as Drupal 7's element_child() did.
	 *
	 * @param int|string $key
	 *   The array key.
	 *
	 * @return bool
	 *   True when the key does not start with '#'.
	 */
	function element_child($key)
	{
		return Element::child($key);
	}
}

if (!function_exists('element_get_visible_children')) {
	/**
	 * Returns the keys of the children that are rendered, as Drupal 7's element_get_visible_children() did.
	 *
	 * @param array $elements
	 *   The element array.
	 *
	 * @return array
	 *   The keys of children that are not hidden, values, or inaccessible.
	 */
	function element_get_visible_children(array $elements)
	{
		return Element::getVisibleChildren($elements);
	}
}

if (!function_exists('flood_is_allowed')) {
	/**
	 * Tells whether an event is under its flood threshold, as Drupal 7's flood_is_allowed() did.
	 *
	 * @param string $name
	 *   The event name.
	 * @param int $threshold
	 *   The number of events allowed in the window.
	 * @param int $window
	 *   The window in seconds.
	 * @param string|null $identifier
	 *   The visitor identifier. Defaults to the client IP address.
	 *
	 * @return bool
	 *   True when the visitor may continue.
	 */
	function flood_is_allowed($name, $threshold, $window = 3600, $identifier = null)
	{
		return Drupal::service('flood')->isAllowed($name, $threshold, $window, $identifier);
	}
}

if (!function_exists('flood_register_event')) {
	/**
	 * Records an event for flood control, as Drupal 7's flood_register_event() did.
	 *
	 * @param string $name
	 *   The event name.
	 * @param int $window
	 *   The window in seconds.
	 * @param string|null $identifier
	 *   The visitor identifier. Defaults to the client IP address.
	 */
	function flood_register_event($name, $window = 3600, $identifier = null)
	{
		Drupal::service('flood')->register($name, $window, $identifier);
	}
}

if (!function_exists('drupal_access_denied')) {
	/**
	 * Ends the request with an access denied response, as Drupal 7's drupal_access_denied() did.
	 *
	 * @throws AccessDeniedHttpException
	 */
	function drupal_access_denied(): never
	{
		throw new AccessDeniedHttpException();
	}
}

if (!function_exists('drupal_not_found')) {
	/**
	 * Ends the request with a not found response, as Drupal 7's drupal_not_found() did.
	 *
	 * @throws NotFoundHttpException
	 */
	function drupal_not_found(): never
	{
		throw new NotFoundHttpException();
	}
}

if (!function_exists('entity_info_cache_clear')) {
	/**
	 * Clears the cached entity type and bundle definitions, as Drupal 7 did.
	 */
	function entity_info_cache_clear(): void
	{
		\Drupal::entityTypeManager()->clearCachedDefinitions();
		\Drupal::service('entity_type.bundle.info')->clearCachedBundles();
	}
}

if (!function_exists('entity_prepare_view')) {
	/**
	 * Runs the entity_prepare_view hooks, as Drupal 7's entity_prepare_view() did.
	 *
	 * Each entity gets the hooks once. The language defaults to the current content language.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<int|string, object> $entities
	 *   The entities keyed by ID.
	 * @param string|null $langcode
	 *   The language, or null for the current content language.
	 */
	function entity_prepare_view($entity_type, $entities, $langcode = null): void
	{
		$langcode ??= \Drupal::languageManager()
			->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
			->getId();
		$prepare = [];
		foreach ($entities as $id => $entity) {
			if (!anachron_d7_prepare_state($entity, 'entity_view', true)) {
				$prepare[$id] = $entity;
			}
		}
		if ($prepare !== []) {
			module_invoke_all('entity_prepare_view', $prepare, $entity_type, $langcode);
		}
	}
}

if (!function_exists('entity_view_mode_prepare')) {
	/**
	 * Groups entities by their resolved view mode, as Drupal 7's entity_view_mode_prepare() did.
	 *
	 * The entity_view_mode alter runs for entities that were not prepared yet, and the result is
	 * keyed by the view mode after that alter.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<int|string, object> $entities
	 *   The entities keyed by ID.
	 * @param string $view_mode
	 *   The original view mode.
	 * @param string|null $langcode
	 *   The language, or null for the current content language.
	 *
	 * @return array<string, array<int|string, object>>
	 *   The entities keyed by view mode, then ID.
	 */
	function entity_view_mode_prepare($entity_type, $entities, $view_mode, $langcode = null): array
	{
		$langcode ??= \Drupal::languageManager()
			->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
			->getId();
		$by_mode = [];
		foreach ($entities as $id => $entity) {
			$entity_view_mode = $view_mode;
			if (!anachron_d7_prepare_state($entity, 'entity_view', false)) {
				$context = [
					'entity_type' => $entity_type,
					'entity' => $entity,
					'langcode' => $langcode,
				];
				drupal_alter('entity_view_mode', $entity_view_mode, $context);
			}
			$by_mode[$entity_view_mode][$id] = $entity;
		}
		return $by_mode;
	}
}

if (!function_exists('entity_form_submit_build_entity')) {
	/**
	 * Copies a submitted form onto an entity, as Drupal 7's entity_form_submit_build_entity() did.
	 *
	 * Values that name a field are copied by field_attach_submit(). Values that name no field have
	 * no place on a Drupal 11 entity, so they are not copied and the compatibility record says so.
	 * The #entity_builders functions run before field values are copied.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity, changed in place.
	 * @param array<string, mixed> $form
	 *   The submitted form.
	 * @param mixed $form_state
	 *   The form state.
	 */
	function entity_form_submit_build_entity($entity_type, $entity, $form, &$form_state): void
	{
		$values =
			$form_state instanceof FormStateInterface
				? $form_state->getValues()
				: $form_state['values'] ?? [];
		$entity = LegacyEntity::unwrap($entity);
		$fieldable = $entity instanceof FieldableEntityInterface;
		foreach ($values as $key => $value) {
			if ($fieldable && $entity->hasField($key)) {
				continue;
			}
			CompatibilityRecord::note(
				'entity_form_submit_build_entity()',
				CompatibilityRecord::CHANGED,
				'values that name no field are not copied onto the entity',
			);
			break;
		}
		foreach ($form['#entity_builders'] ?? [] as $function) {
			$function($entity_type, $entity, $form, $form_state);
		}
		if ($fieldable) {
			field_attach_submit($entity_type, $entity, $form, $form_state);
		}
	}
}

if (!function_exists('valid_email_address')) {
	/**
	 * Checks an address for a valid email syntax, as Drupal 7's valid_email_address() did.
	 *
	 * @param string $mail
	 *   The address to check.
	 *
	 * @return bool
	 *   True when the address is valid.
	 */
	function valid_email_address($mail)
	{
		return (bool) filter_var($mail, FILTER_VALIDATE_EMAIL);
	}
}

if (!function_exists('format_xml_elements')) {
	/**
	 * Formats a nested array as XML elements, as Drupal 7's format_xml_elements() did.
	 *
	 * @param array $array
	 *   Elements keyed by tag name, or numeric keys with 'key', 'attributes', 'value' and
	 *   'encoded' entries.
	 *
	 * @return string
	 *   The XML fragment.
	 */
	function format_xml_elements($array)
	{
		$output = '';
		foreach ($array as $key => $value) {
			if (is_numeric($key)) {
				if ($value['key']) {
					$output .= ' <' . $value['key'];
					if (isset($value['attributes']) && is_array($value['attributes'])) {
						$output .= drupal_attributes($value['attributes']);
					}

					if (isset($value['value']) && $value['value'] != '') {
						$output .=
							'>' .
							(is_array($value['value'])
								? format_xml_elements($value['value'])
								: (!empty($value['encoded'])
									? $value['value']
									: check_plain((string) $value['value']))) .
							'</' .
							$value['key'] .
							">\n";
					} else {
						$output .= " />\n";
					}
				}
			} else {
				$output .=
					' <' .
					$key .
					'>' .
					(is_array($value)
						? format_xml_elements($value)
						: check_plain((string) $value)) .
					"</$key>\n";
			}
		}
		return $output;
	}
}

if (!function_exists('drupal_array_diff_assoc_recursive')) {
	/**
	 * Returns the entries of one array that differ from another, as Drupal 7 did.
	 *
	 * @param array $array1
	 *   The array to take entries from.
	 * @param array $array2
	 *   The array to compare against.
	 *
	 * @return array
	 *   The entries of $array1 that are missing from $array2 or differ in value.
	 */
	function drupal_array_diff_assoc_recursive($array1, $array2)
	{
		$difference = [];

		foreach ($array1 as $key => $value) {
			if (is_array($value)) {
				if (!array_key_exists($key, $array2) || !is_array($array2[$key])) {
					$difference[$key] = $value;
				} else {
					$new_diff = drupal_array_diff_assoc_recursive($value, $array2[$key]);
					if (!empty($new_diff)) {
						$difference[$key] = $new_diff;
					}
				}
			} elseif (!array_key_exists($key, $array2) || $array2[$key] !== $value) {
				$difference[$key] = $value;
			}
		}

		return $difference;
	}
}

if (!function_exists('drupal_check_incompatibility')) {
	/**
	 * Returns the original version string when the current version fails a requirement.
	 *
	 * @param array $v
	 *   The parsed dependency, with 'versions' and 'original_version' keys.
	 * @param string $current_version
	 *   The installed version.
	 *
	 * @return string|null
	 *   The original version string, or null when the version is compatible.
	 */
	function drupal_check_incompatibility($v, $current_version)
	{
		if (!empty($v['versions'])) {
			foreach ($v['versions'] as $required_version) {
				if (
					isset($required_version['op']) &&
					!version_compare(
						$current_version,
						$required_version['version'],
						$required_version['op'],
					)
				) {
					return $v['original_version'];
				}
			}
		}
		return null;
	}
}

if (!function_exists('drupal_uninstall_schema')) {
	/**
	 * Drops every table a module's schema declares, as Drupal 7's drupal_uninstall_schema() did.
	 *
	 * @param string $module
	 *   The module name.
	 */
	function drupal_uninstall_schema($module)
	{
		foreach (array_keys(drupal_get_schema_unprocessed($module)) as $table) {
			if (db_table_exists($table)) {
				db_drop_table($table);
			}
		}
	}
}

if (!function_exists('drupal_get_feeds')) {
	/**
	 * Returns the feed links for the page, as Drupal 7's drupal_get_feeds() did.
	 *
	 * @param string $delimiter
	 *   The text placed between feed links.
	 *
	 * @return string
	 *   The joined feed markup.
	 */
	function drupal_get_feeds($delimiter = "\n")
	{
		return implode($delimiter, drupal_add_feed());
	}
}

if (!function_exists('drupal_process_attached')) {
	/**
	 * Adds the libraries, scripts, styles and other attachments of an element, as Drupal 7 did.
	 *
	 * A missing library is not reported as false: drupal_add_library() returns nothing on
	 * Drupal 11, so $dependency_check has no effect. See the refusals table.
	 *
	 * @param array $elements
	 *   A render array with an '#attached' key.
	 * @param int $group
	 *   The default group for scripts and styles (JS_DEFAULT, 0).
	 * @param bool $dependency_check
	 *   Unused on Drupal 11; kept for the Drupal 7 signature.
	 * @param bool|null $every_page
	 *   Whether the attachments apply to every page, or null for the default.
	 *
	 * @return bool
	 *   True when every attachment was added.
	 */
	function drupal_process_attached(
		$elements,
		$group = 0,
		$dependency_check = false,
		$every_page = null,
	) {
		$elements['#attached'] += [
			'library' => [],
			'js' => [],
			'css' => [],
		];

		foreach ($elements['#attached']['library'] as $library) {
			drupal_add_library($library[0], $library[1], $every_page);
		}
		unset($elements['#attached']['library']);

		foreach (['js', 'css'] as $type) {
			foreach ($elements['#attached'][$type] as $data => $options) {
				if (!is_array($options)) {
					$data = $options;
					$options = null;
				}
				if (is_numeric($data)) {
					$data = $options['data'];
					unset($options['data']);
				}
				if (!isset($options['group'])) {
					$options['group'] = $group;
				}
				if (isset($every_page)) {
					$options['every_page'] = $every_page;
				}
				call_user_func('drupal_add_' . $type, $data, $options);
			}
			unset($elements['#attached'][$type]);
		}

		foreach ($elements['#attached'] as $callback => $options) {
			if (function_exists($callback)) {
				foreach ($elements['#attached'][$callback] as $args) {
					call_user_func_array($callback, $args);
				}
			}
		}

		return true;
	}
}

if (!function_exists('drupal_get_js')) {
	/**
	 * Returns the script tags for a scope, as Drupal 7's drupal_get_js() did.
	 *
	 * Without an explicit $javascript list the page's scripts are left to the response
	 * attachments, which Drupal 11 adds to the page, so the result is an empty string. With
	 * a list, each item of the scope is written as a tag; aggregation and preprocessing are
	 * not applied.
	 *
	 * @param string $scope
	 *   The scope: 'header' or 'footer'.
	 * @param array|null $javascript
	 *   The script items as drupal_add_js() stores them, or null for the page's scripts.
	 * @param bool $skip_alter
	 *   Whether to skip hook_js_alter().
	 *
	 * @return string
	 *   The markup.
	 */
	function drupal_get_js($scope = 'header', $javascript = null, $skip_alter = false)
	{
		if ($javascript === null) {
			return '';
		}

		if (!$skip_alter) {
			drupal_alter('js', $javascript);
		}

		$output = '';
		foreach ($javascript as $item) {
			if ($item['scope'] != $scope) {
				continue;
			}
			$output .= match ($item['type']) {
				'file', 'external' => '<script src="' .
					check_plain((string) $item['data']) .
					"\"></script>\n",
				'inline' => "<script>{$item['data']}</script>\n",
				'setting' => '<script>jQuery.extend(Drupal.settings, ' .
					json_encode($item['data']) .
					");</script>\n",
				default => '',
			};
		}
		return $output;
	}
}

if (!function_exists('drupal_get_css')) {
	/**
	 * Returns the style tags for the page, as Drupal 7's drupal_get_css() did.
	 *
	 * Same contract as drupal_get_js(): without an explicit list the response attachments
	 * supply the styles, so the result is an empty string.
	 *
	 * @param array|null $css
	 *   The style items as drupal_add_css() stores them, or null for the page's styles.
	 * @param bool $skip_alter
	 *   Whether to skip hook_css_alter().
	 *
	 * @return string
	 *   The markup.
	 */
	function drupal_get_css($css = null, $skip_alter = false)
	{
		if ($css === null) {
			return '';
		}

		if (!$skip_alter) {
			drupal_alter('css', $css);
		}

		$output = '';
		foreach ($css as $item) {
			$output .= match ($item['type']) {
				'file', 'external' => '<link rel="stylesheet" href="' .
					check_plain((string) $item['data']) .
					'" media="' .
					check_plain((string) ($item['media'] ?? 'all')) .
					"\" />\n",
				'inline' => '<style media="' .
					check_plain((string) ($item['media'] ?? 'all')) .
					"\">{$item['data']}</style>\n",
				default => '',
			};
		}
		return $output;
	}
}

if (!function_exists('drupal_deliver_page')) {
	/**
	 * Hands a page callback result to the delivery callback, as Drupal 7's drupal_deliver_page() did.
	 *
	 * @param mixed $page_callback_result
	 *   The result of the page callback.
	 * @param string|null $default_delivery_callback
	 *   The delivery callback, or null to use the router item's callback.
	 */
	function drupal_deliver_page($page_callback_result, $default_delivery_callback = null)
	{
		if ($default_delivery_callback === null && ($router_item = menu_get_item())) {
			$default_delivery_callback = $router_item['delivery_callback'];
		}
		$delivery_callback = !empty($default_delivery_callback)
			? $default_delivery_callback
			: 'drupal_deliver_html_page';
		drupal_alter('page_delivery_callback', $delivery_callback);
		if (function_exists($delivery_callback)) {
			$delivery_callback($page_callback_result);
		} else {
			watchdog(
				'delivery callback not found',
				'callback %callback not found: %q.',
				[
					'%callback' => $delivery_callback,
					'%q' => \Drupal::request()->query->get('q', ''),
				],
				WATCHDOG_ERROR,
			);
		}
	}
}

if (!function_exists('drupal_render_cid_create')) {
	/**
	 * Returns the cache ID of a render array, as Drupal 7's drupal_render_cid_create() did.
	 *
	 * Granularity parts that Drupal 7 appended are not added: Drupal 11 keys the render
	 * cache by its cache contexts. See the refusals table.
	 *
	 * @param array $elements
	 *   The render array.
	 *
	 * @return string|false
	 *   The cache ID, or false when the element has no cache keys.
	 */
	function drupal_render_cid_create($elements)
	{
		if (isset($elements['#cache']['cid'])) {
			return $elements['#cache']['cid'];
		}
		if (isset($elements['#cache']['keys'])) {
			return implode(':', $elements['#cache']['keys']);
		}
		return false;
	}
}

if (!function_exists('drupal_render_cache_set')) {
	/**
	 * Stores rendered markup in the cache, as Drupal 7's drupal_render_cache_set() did.
	 *
	 * @param string $markup
	 *   The rendered markup.
	 * @param array $elements
	 *   The render array with '#cache' settings.
	 *
	 * @return bool|null
	 *   False when the element is not cacheable for this request.
	 */
	function drupal_render_cache_set(&$markup, $elements)
	{
		$cid = drupal_render_cid_create($elements);
		if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true) || !$cid) {
			return false;
		}

		$data['#markup'] = &$markup;
		$attached = _anachron_d7_collect_attached($elements, true);
		if ($attached) {
			$data['#attached'] = $attached;
		}
		$bin = $elements['#cache']['bin'] ?? 'cache';
		$expire = $elements['#cache']['expire'] ?? CACHE_PERMANENT;
		cache_set($cid, $data, $bin, $expire);
		return null;
	}
}

if (!function_exists('element_set_attributes')) {
	/**
	 * Copies element properties into #attributes, as Drupal 7's element_set_attributes() did.
	 *
	 * An existing attribute of the same name is not overwritten.
	 *
	 * @param array $element
	 *   The render element, changed in place.
	 * @param array $map
	 *   Property names keyed to attribute names, or a list of property names that are also attribute names.
	 */
	function element_set_attributes(array &$element, array $map)
	{
		foreach ($map as $property => $attribute) {
			if (is_int($property)) {
				$property = '#' . $attribute;
			}
			if (isset($element[$property]) && !isset($element['#attributes'][$attribute])) {
				$element['#attributes'][$attribute] = $element[$property];
			}
		}
	}
}

if (!function_exists('drupal_get_private_key')) {
	/**
	 * Returns the site private key, as Drupal 7's drupal_get_private_key() did.
	 *
	 * @return string
	 *   The private key. Drupal 11 creates it on first use and keeps it in state.
	 */
	function drupal_get_private_key()
	{
		return \Drupal::service('private_key')->get();
	}
}

if (!function_exists('_drupal_flush_css_js')) {
	/**
	 * Changes the query string that busts browser caches of CSS and JavaScript, as Drupal 7 did.
	 *
	 * Drupal 11 keeps the query string in state and resets it through the asset service.
	 */
	function _drupal_flush_css_js()
	{
		\Drupal::service('asset.query_string')->reset();
	}
}

if (!function_exists('drupal_clear_css_cache')) {
	/**
	 * Clears the stale aggregated CSS files, as Drupal 7's drupal_clear_css_cache() did.
	 */
	function drupal_clear_css_cache()
	{
		variable_del('drupal_css_cache_files');
		_anachron_d7_delete_stale_files('public://css');
	}
}

if (!function_exists('drupal_clear_js_cache')) {
	/**
	 * Clears the stale aggregated JavaScript files, as Drupal 7's drupal_clear_js_cache() did.
	 */
	function drupal_clear_js_cache()
	{
		variable_del('javascript_parsed');
		variable_del('drupal_js_cache_files');
		_anachron_d7_delete_stale_files('public://js');
	}
}

if (!function_exists('drupal_implode_tags')) {
	/**
	 * Joins tags into a comma-separated string, quoting tags with commas or quotes, as Drupal 7 did.
	 *
	 * @param string[] $tags
	 *   The tags.
	 *
	 * @return string
	 *   The tags joined with ", ".
	 */
	function drupal_implode_tags($tags)
	{
		$encoded = [];
		foreach ($tags as $tag) {
			if (strpos($tag, ',') !== false || strpos($tag, '"') !== false) {
				$tag = '"' . str_replace('"', '""', $tag) . '"';
			}
			$encoded[] = $tag;
		}
		return implode(', ', $encoded);
	}
}

if (!function_exists('_drupal_schema_initialize')) {
	/**
	 * Sets the module and name of each table in a schema, as Drupal 7's _drupal_schema_initialize() did.
	 *
	 * @param array $schema
	 *   The schema, changed in place.
	 * @param string $module
	 *   The module that owns the tables.
	 * @param bool $remove_descriptions
	 *   Whether to remove the table and field descriptions.
	 */
	function _drupal_schema_initialize(&$schema, $module, $remove_descriptions = true)
	{
		foreach ($schema as $name => &$table) {
			if (empty($table['module'])) {
				$table['module'] = $module;
			}
			if (!isset($table['name'])) {
				$table['name'] = $name;
			}
			if ($remove_descriptions) {
				unset($table['description']);
				foreach ($table['fields'] as &$field) {
					unset($field['description']);
				}
			}
		}
	}
}

if (!function_exists('drupal_cron_run')) {
	/**
	 * Runs the cron tasks, as Drupal 7's drupal_cron_run() did.
	 *
	 * @return bool
	 *   Whether the cron run completed.
	 */
	function drupal_cron_run()
	{
		return \Drupal::service('cron')->run();
	}
}

if (!function_exists('drupal_render_page')) {
	/**
	 * Renders a page array, as Drupal 7's drupal_render_page() did.
	 *
	 * Runs hook_page_build() and hook_page_alter() before rendering. Main content that no module
	 * placed is added as system_main.
	 *
	 * @param array|string $page
	 *   A page render array, or the main content of the page.
	 *
	 * @return string|\Stringable
	 *   The rendered page.
	 */
	function drupal_render_page($page)
	{
		$mainContentDisplay = &drupal_static('system_main_content_added', false);

		if (
			is_string($page) ||
			(is_array($page) && (!isset($page['#type']) || $page['#type'] != 'page'))
		) {
			drupal_set_page_content($page);
			$page = element_info('page');
		}

		foreach (module_implements('page_build') as $module) {
			$function = $module . '_page_build';
			$function($page);
		}
		drupal_alter('page', $page);

		if (!$mainContentDisplay) {
			$page['content']['system_main'] = drupal_set_page_content();
		}

		return drupal_render($page);
	}
}

if (!function_exists('drupal_deliver_html_page')) {
	/**
	 * Prints an HTML page for a page callback result, as Drupal 7's drupal_deliver_html_page() did.
	 *
	 * Sends the content, language, frame and permissions headers, then prints the rendered page and
	 * runs the end-of-request tasks. A 404 or 403 status ends the request with the Drupal 11
	 * exception, not with the site_404 or site_403 page.
	 *
	 * @param mixed $pageCallbackResult
	 *   The page content, a render array, or a menu status.
	 */
	function drupal_deliver_html_page($pageCallbackResult)
	{
		if (isset($pageCallbackResult) && drupal_get_http_header('Content-Type') === null) {
			drupal_add_http_header('Content-Type', 'text/html; charset=utf-8');
		}

		drupal_add_http_header(
			'Content-Language',
			\Drupal::languageManager()->getCurrentLanguage()->getId(),
		);

		$frameOptions = variable_get('x_frame_options', 'SAMEORIGIN');
		if ($frameOptions && drupal_get_http_header('X-Frame-Options') === null) {
			drupal_add_http_header('X-Frame-Options', $frameOptions);
		}

		if (variable_get('block_interest_cohort', true)) {
			$permissionsPolicy = drupal_get_http_header('Permissions-Policy');
			if ($permissionsPolicy === null) {
				drupal_add_http_header('Permissions-Policy', 'interest-cohort=()');
			} elseif (strpos($permissionsPolicy, 'interest-cohort') === false) {
				drupal_add_http_header('Permissions-Policy', 'interest-cohort=()', true);
			}
		}

		if (is_int($pageCallbackResult)) {
			switch ($pageCallbackResult) {
				case MENU_NOT_FOUND:
					drupal_not_found();
				// throws, so no break is needed
				case MENU_ACCESS_DENIED:
					drupal_access_denied();
				// throws, so no break is needed
				case MENU_SITE_OFFLINE:
					drupal_add_http_header('Status', '503 Service unavailable');
					drupal_set_page_content(
						variable_get(
							'maintenance_mode_message',
							t(
								'@site is currently under maintenance. We should be back shortly. Thank you for your patience.',
								['@site' => variable_get('site_name', 'Drupal')],
							),
						),
					);
					print drupal_render_page(element_info('page'));
					break;
			}
		} elseif (isset($pageCallbackResult)) {
			print drupal_render_page($pageCallbackResult);
		}

		drupal_page_footer();
	}
}

if (!function_exists('entity_form_field_validate')) {
	/**
	 * Validates an entity form's fields against a pseudo entity, as Drupal 7's entity_form_field_validate() did.
	 */
	function entity_form_field_validate($entity_type, $form, &$form_state)
	{
		$pseudo_entity = (object) $form_state['values'];
		field_attach_form_validate($entity_type, $pseudo_entity, $form, $form_state);
	}
}

if (!function_exists('archiver_get_extensions')) {
	/**
	 * Returns the archive extensions as one space-separated string, as Drupal 7's function did.
	 *
	 * Drupal 11 deprecates the archiver plugin manager with no replacement, scheduled for removal
	 * in Drupal 12. This port will need its own extension list when that happens.
	 *
	 * @return string
	 *   The extensions, such as "tar gz bz2 zip".
	 */
	function archiver_get_extensions()
	{
		return \Drupal::service('plugin.manager.archiver')->getExtensions();
	}
}

if (!function_exists('archiver_get_archiver')) {
	/**
	 * Creates the archiver for a local archive file, as Drupal 7's function did.
	 *
	 * @param string $file
	 *   The archive's path or stream wrapper URI. Remote paths are not supported.
	 *
	 * @return object|false
	 *   The archiver bound to the file, or false when no archiver matches its extension.
	 *
	 * @throws Exception
	 *   When the path is not a local file.
	 */
	function archiver_get_archiver($file)
	{
		$filepath = drupal_realpath($file);
		if ($filepath === false || !is_file($filepath)) {
			throw new Exception(
				(string) t('Archivers can only operate on local files: %file not supported', [
					'%file' => $file,
				]),
			);
		}
		return \Drupal::service('plugin.manager.archiver')->getInstance([
			'filepath' => $filepath,
		]) ?? false;
	}
}

if (!function_exists('_filter_xss_attributes')) {
	/**
	 * Filters the attributes of an HTML tag, as Drupal 7's _filter_xss_attributes() did.
	 *
	 * Style, event handler attributes and overlong names are dropped. URL attributes pass through
	 * filter_xss_bad_protocol().
	 *
	 * @param string $attr
	 *   The attribute string of a tag.
	 *
	 * @return string[]
	 *   The safe attributes, such as 'href="/node"' or a bare attribute name.
	 */
	function _filter_xss_attributes($attr)
	{
		$attrarr = [];
		$mode = 0;
		$attrname = '';
		$skip = false;

		while (strlen($attr) != 0) {
			$working = 0;

			switch ($mode) {
				case 0:
					if (preg_match('/^([-a-zA-Z]+)/', $attr, $match)) {
						$attrname = strtolower($match[1]);
						$skip =
							$attrname == 'style' ||
							substr($attrname, 0, 2) == 'on' ||
							substr($attrname, 0, 1) == '-' ||
							strlen($attrname) > 96;
						$working = $mode = 1;
						$attr = preg_replace('/^[-a-zA-Z]+/', '', $attr);
					}
					break;

				case 1:
					if (preg_match('/^\s*=\s*/', $attr)) {
						$working = 1;
						$mode = 2;
						$attr = preg_replace('/^\s*=\s*/', '', $attr);
						break;
					}
					if (preg_match('/^\s+/', $attr)) {
						$working = 1;
						$mode = 0;
						if (!$skip) {
							$attrarr[] = $attrname;
						}
						$attr = preg_replace('/^\s+/', '', $attr);
					}
					break;

				case 2:
					if (preg_match('/^"([^"]*)"(\s+|$)/', $attr, $match)) {
						$thisval = filter_xss_bad_protocol($match[1]);
						if (!$skip) {
							$attrarr[] = "$attrname=\"$thisval\"";
						}
						$working = 1;
						$mode = 0;
						$attr = preg_replace('/^"[^"]*"(\s+|$)/', '', $attr);
						break;
					}
					if (preg_match("/^'([^']*)'(\s+|$)/", $attr, $match)) {
						$thisval = filter_xss_bad_protocol($match[1]);
						if (!$skip) {
							$attrarr[] = "$attrname='$thisval'";
						}
						$working = 1;
						$mode = 0;
						$attr = preg_replace("/^'[^']*'(\s+|$)/", '', $attr);
						break;
					}
					if (preg_match("%^([^\s\"']+)(\s+|$)%", $attr, $match)) {
						$thisval = filter_xss_bad_protocol($match[1]);
						if (!$skip) {
							$attrarr[] = "$attrname=\"$thisval\"";
						}
						$working = 1;
						$mode = 0;
						$attr = preg_replace("%^[^\s\"']+(\s+|$)%", '', $attr);
					}
					break;
			}

			if ($working == 0) {
				// Not well formed; drop one attribute and try again.
				$attr = preg_replace('/^("[^"]*("|$)|\'[^\']*(\'|$)|\S)*\s*/', '', $attr);
				$mode = 0;
			}
		}

		// A valueless attribute at the end, such as "selected".
		if ($mode == 1 && !$skip) {
			$attrarr[] = $attrname;
		}
		return $attrarr;
	}
}

if (!function_exists('drupal_unlink')) {
	/**
	 * Deletes a file by path or stream URI, as Drupal 7's drupal_unlink() did.
	 */
	function drupal_unlink($uri, $context = null)
	{
		return \Drupal::service('file_system')->unlink($uri, $context);
	}
}

if (!function_exists('drupal_load_stylesheet')) {
	/**
	 * Reads a stylesheet, as Drupal 7's drupal_load_stylesheet() did; imports stay as written.
	 */
	function drupal_load_stylesheet($file, $optimize = null, $reset_basepath = true)
	{
		return (string) file_get_contents($file);
	}
}

if (!function_exists('drupal_install_schema')) {
	/**
	 * Creates the tables a module's hook_schema() describes and that do not exist yet.
	 */
	function drupal_install_schema($module)
	{
		\Drupal::moduleHandler()->loadInclude($module, 'install');
		$schema = \Drupal::database()->schema();
		foreach (\Drupal::moduleHandler()->invoke($module, 'schema') ?? [] as $name => $table) {
			if (!$schema->tableExists($name)) {
				$schema->createTable($name, $table);
			}
		}
	}
}

if (!function_exists('file_create_filename')) {
	/**
	 * Gives a name not yet used in a directory, as Drupal 7's file_create_filename() did.
	 */
	function file_create_filename($basename, $directory)
	{
		return \Drupal::service('file_system')->createFilename($basename, $directory);
	}
}

if (!function_exists('user_check_password')) {
	/**
	 * Checks a password against an account's stored hash, as Drupal 7's did.
	 */
	function user_check_password($password, $account)
	{
		$hash = method_exists($account, 'getPassword') ? $account->getPassword() : $account->pass;
		return \Drupal::service('password')->check($password, (string) $hash);
	}
}
