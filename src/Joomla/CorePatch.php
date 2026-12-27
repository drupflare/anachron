<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla;

use JLoader;

/**
 * Puts back Joomla 3 behaviour that lives inside a Joomla class, by editing its source as it loads.
 *
 * `MenuItem::$params` can be read and written again, `Factory`, `HtmlView` and a few helpers have
 * their removed methods, the application makes its document on first use, a function-based
 * component router need not consume its segments, and the MySQL drivers default to the empty
 * `sql_mode` that Joomla 3 set.
 * A class whose source no longer has the expected shape loads as it is, and so does one a host maps
 * to a file of its own.
 */
final class CorePatch
{
	/**
	 * Patched classes and their files under the libraries folder, the first that exists.
	 */
	public const FILES = [
		'Joomla\\CMS\\Menu\\MenuItem' => 'src/Menu/MenuItem.php',
		'Joomla\\CMS\\Factory' => 'src/Factory.php',
		'Joomla\\CMS\\Application\\CMSApplication' => 'src/Application/CMSApplication.php',
		'Joomla\\CMS\\Application\\ConsoleApplication' => 'src/Application/ConsoleApplication.php',
		'Joomla\\CMS\\Image\\Image' => 'src/Image/Image.php',
		'Joomla\\CMS\\Language\\LanguageHelper' => 'src/Language/LanguageHelper.php',
		'Joomla\\CMS\\Encrypt\\Aes' => 'src/Encrypt/Aes.php',
		'Joomla\\Database\\DatabaseQuery' => 'vendor/joomla/database/src/DatabaseQuery.php',
		'Joomla\\DI\\Container' => 'vendor/joomla/di/src/Container.php',
		'Joomla\\String\\Inflector' => 'vendor/joomla/string/src/Inflector.php',
		'Joomla\\CMS\\Access\\Access' => 'src/Access/Access.php',
		'Joomla\\CMS\\Utility\\Utility' => 'src/Utility/Utility.php',
		'Joomla\\CMS\\Application\\ApplicationHelper' => 'src/Application/ApplicationHelper.php',
		'Joomla\\CMS\\HTML\\Helpers\\Behavior' => 'src/HTML/Helpers/Behavior.php',
		// joomla 4 and 5 keep it in libraries, joomla 6 in the compat6 plugin
		'Joomla\\CMS\\Filesystem\\File' => [
			'src/Filesystem/File.php',
			'../plugins/behaviour/compat6/classes/Filesystem/File.php',
		],
		'Joomla\\CMS\\Component\\Router\\RouterLegacy' => 'src/Component/Router/RouterLegacy.php',
		'Joomla\\CMS\\MVC\\View\\HtmlView' => 'src/MVC/View/HtmlView.php',
		'Joomla\\CMS\\Application\\WebApplication' => 'src/Application/WebApplication.php',
		'Joomla\\Database\\Mysqli\\MysqliDriver' =>
			'vendor/joomla/database/src/Mysqli/MysqliDriver.php',
		'Joomla\\Database\\Mysql\\MysqlDriver' =>
			'vendor/joomla/database/src/Mysql/MysqlDriver.php',
	];

	/**
	 * The accessors Joomla 3 had for the protected `params`.
	 */
	private const PARAMS = <<<'PHP'
		public function __get($name)
		{
			return $name === 'params' ? $this->getParams() : $this->$name;
		}

		public function __set($name, $value)
		{
			if ($name === 'params') {
				$this->setParams($value);
			} else {
				$this->$name = $value;
			}
		}

		public function __isset($name)
		{
			return $name === 'params';
		}

	PHP;

	/**
	 * The public `Factory` methods Joomla 6 removed.
	 *
	 * They are spliced into Joomla's file, so they name classes in full rather than through `use`.
	 */
	private const FACTORY = <<<'PHP'
		public static function getUri($uri = 'SERVER')
		{
			return \Joomla\CMS\Uri\Uri::getInstance($uri);
		}

		public static function getXml($data, $isFile = true)
		{
			libxml_use_internal_errors(true);

			return $isFile ? simplexml_load_file($data) : simplexml_load_string($data);
		}

		public static function getAcl()
		{
			static $acl;

			return $acl ??= new \Joomla\CMS\Access\Access();
		}

		public static function getEditor($editor = null)
		{
			return \Joomla\CMS\Editor\Editor::getInstance(
				$editor ?? self::getApplication()->get('editor', 'none'),
			);
		}

	PHP;

	/**
	 * The template variable methods Joomla 3 views had.
	 */
	private const VIEW = <<<'PHP'
		public function assign()
		{
			$args = func_get_args();

			if (is_object($args[0] ?? null) || is_array($args[0] ?? null)) {
				$values = is_object($args[0]) ? get_object_vars($args[0]) : $args[0];
			} elseif (is_string($args[0] ?? null) && count($args) > 1 && $args[0][0] !== '_') {
				$values = [$args[0] => $args[1]];
			} else {
				return false;
			}

			foreach ($values as $key => $value) {
				if (!str_starts_with((string) $key, '_')) {
					$this->$key = $value;
				}
			}

			return true;
		}

		public function assignRef($key, &$val)
		{
			if (!is_string($key) || str_starts_with($key, '_')) {
				return false;
			}

			$this->$key = &$val;

			return true;
		}

	PHP;

	/**
	 * The removed `Access::getActions()`.
	 */
	private const ACCESS = <<<'PHP'
		public static function getActions($component, $section = 'component')
		{
			return self::getActionsFromFile(
				JPATH_ADMINISTRATOR . '/components/' . $component . '/access.xml',
				"/access/section[@name='" . $section . "']/",
			) ?: [];
		}

	PHP;

	/**
	 * The `JUtility` helpers that moved elsewhere.
	 */
	private const UTILITY = <<<'PHP'
		public static function getHash($seed)
		{
			return \Joomla\CMS\Application\ApplicationHelper::getHash($seed);
		}

		public static function getToken($forceNew = false)
		{
			return \Joomla\CMS\Session\Session::getFormToken($forceNew);
		}

	PHP;

	/**
	 * The removed `JApplicationHelper::parseXMLInstallFile()`.
	 */
	private const HELPER = <<<'PHP'
		public static function parseXMLInstallFile($path)
		{
			return \Joomla\CMS\Installer\Installer::parseXMLInstallFile($path);
		}

	PHP;

	/**
	 * The behaviors called directly, which go to the registered `behavior.*` keys.
	 */
	private const BEHAVIOR = <<<'PHP'
		public static function framework(...$args)
		{
			return \Joomla\CMS\HTML\HTMLHelper::_('behavior.framework', ...$args);
		}

		public static function tooltip(...$args)
		{
			return \Joomla\CMS\HTML\HTMLHelper::_('behavior.tooltip', ...$args);
		}

		public static function modal(...$args)
		{
			return \Joomla\CMS\HTML\HTMLHelper::_('behavior.modal', ...$args);
		}

		public static function formvalidation(...$args)
		{
			return \Joomla\CMS\HTML\HTMLHelper::_('behavior.formvalidation', ...$args);
		}

	PHP;

	/**
	 * The `JFile` methods Joomla 6 dropped.
	 */
	private const FILE = <<<'PHP'
		public static function getName($file)
		{
			$file = str_replace('\\', '/', $file);
			$slash = strrpos($file, '/');

			return $slash === false ? $file : substr($file, $slash + 1);
		}

		public static function read(
			$filename,
			$incpath = false,
			$amount = 0,
			$chunksize = 8192,
			$offset = 0,
		) {
			return is_readable($filename)
				? file_get_contents($filename, $incpath, null, $offset, $amount ?: null)
				: false;
		}

	PHP;

	/**
	 * Methods Joomla 4 and 5 had, by class, each a few lines over what replaced it.
	 */
	private const NOT_CLI = <<<'PHP'
		public function isCli()
		{
			return false;
		}

	PHP;

	private const CLI = <<<'PHP'
		public function isCli()
		{
			return true;
		}

	PHP;

	private const THUMBS = <<<'PHP'
		public function createThumbs($thumbSizes, $creationMethod = self::SCALE_INSIDE, $thumbsFolder = null)
		{
			return $this->createThumbnails($thumbSizes, $creationMethod, $thumbsFolder, false);
		}

	PHP;

	private const TAG = <<<'PHP'
		public static function isValidTag($lang): bool
		{
			return \is_string($lang) && preg_match('/^[a-z]{2,3}-[A-Z]{2}$/D', $lang) === 1;
		}

	PHP;

	private const PBKDF2 = <<<'PHP'
		public static function hash_pbkdf2($algo, $password, $salt, $count, $length = 0, $raw = false)
		{
			return \hash_pbkdf2($algo, $password, $salt, $count, $length, $raw);
		}

	PHP;

	private const CAST = <<<'PHP'
		public function castAsChar($value)
		{
			return $this->castAs('CHAR', $value);
		}

	PHP;

	private const EXISTS = <<<'PHP'
		public function exists($key)
		{
			return $this->has($key);
		}

	PHP;

	private const INFLECTOR = <<<'PHP'
		public static function getInstance($new = false)
		{
			static $instance;

			return $new ? new static() : ($instance ??= new static());
		}

		public function toPlural($word)
		{
			return static::pluralize($word);
		}

		public function toSingular($word)
		{
			return static::singularize($word);
		}

		public function addWord($singular, $plural = '')
		{
			$rules = $plural === '' ? ['uninflected' => [$singular]] : ['irregular' => [$plural => $singular]];
			static::rules('plural', $rules);
			static::rules('singular', $plural === '' ? $rules : ['irregular' => [$singular => $plural]]);

			return $this;
		}

		public function addPluraliseRule($data)
		{
			static::rules('plural', (array) $data);

			return $this;
		}

		public function addSingulariseRule($data)
		{
			static::rules('singular', (array) $data);

			return $this;
		}

	PHP;

	/**
	 * Methods added before a class's closing brace.
	 *
	 * Each has the method whose presence means the class already has them.
	 */
	private const APPEND = [
		'Joomla\\CMS\\Menu\\MenuItem' => ['function __get(', self::PARAMS],
		'Joomla\\CMS\\Factory' => ['function getUri(', self::FACTORY],
		'Joomla\\CMS\\Application\\CMSApplication' => ['function isCli(', self::NOT_CLI],
		'Joomla\\CMS\\Application\\ConsoleApplication' => ['function isCli(', self::CLI],
		'Joomla\\CMS\\Image\\Image' => ['function createThumbs(', self::THUMBS],
		'Joomla\\CMS\\Language\\LanguageHelper' => ['function isValidTag(', self::TAG],
		'Joomla\\CMS\\Encrypt\\Aes' => ['function hash_pbkdf2(', self::PBKDF2],
		'Joomla\\Database\\DatabaseQuery' => ['function castAsChar(', self::CAST],
		'Joomla\\DI\\Container' => ['function exists(', self::EXISTS],
		'Joomla\\String\\Inflector' => ['function toPlural(', self::INFLECTOR],
		'Joomla\\CMS\\Access\\Access' => ['function getActions(', self::ACCESS],
		'Joomla\\CMS\\Utility\\Utility' => ['function getHash(', self::UTILITY],
		'Joomla\\CMS\\Application\\ApplicationHelper' => [
			'function parseXMLInstallFile(',
			self::HELPER,
		],
		'Joomla\\CMS\\HTML\\Helpers\\Behavior' => ['function framework(', self::BEHAVIOR],
		'Joomla\\CMS\\Filesystem\\File' => ['function read(', self::FILE],
		'Joomla\\CMS\\MVC\\View\\HtmlView' => ['function assignRef(', self::VIEW],
	];

	/**
	 * Lines replaced, each of which the class has exactly once.
	 */
	private const REPLACE = [
		// joomla 3 had a document from the first request for one, not only from dispatch
		'Joomla\\CMS\\Application\\WebApplication' => [
			'return $this->document;',
			'return $this->document ??= Factory::getDocument();',
		],
		// joomla 3 allowed a parse function to leave segments behind; joomla 4 answers 404 for them
		'Joomla\\CMS\\Component\\Router\\RouterLegacy' => [
			'return $function($segments);',
			'return [$function($segments), $segments = []][0];',
		],
		'Joomla\\Database\\Mysqli\\MysqliDriver' => [': $sqlModes;', ": [''];"],
		'Joomla\\Database\\Mysql\\MysqlDriver' => [': $sqlModes;', ": [''];"],
	];

	/**
	 * Edits the source of one patched class.
	 *
	 * @param string $class
	 *   The class, as a key of FILES.
	 * @param string $code
	 *   Its source.
	 *
	 * @return string|null
	 *   The edited source, or null when the source does not have the expected shape.
	 */
	public static function patch(string $class, string $code): ?string
	{
		if (isset(self::APPEND[$class])) {
			[$present, $methods] = self::APPEND[$class];
			$end = strrpos($code, '}');

			return $end === false || str_contains($code, $present)
				? null
				: substr_replace($code, $methods, $end, 0);
		}

		[$search, $replace] = self::REPLACE[$class];
		$patched = str_replace($search, $replace, $code, $count);

		return $count === 1 ? $patched : null;
	}

	/**
	 * Declares a patched class from the site's own copy of it.
	 *
	 * @param string $class
	 *   The class being autoloaded.
	 * @param string $libraries
	 *   The site's libraries folder.
	 */
	public static function load(string $class, string $libraries): void
	{
		$file = '';

		foreach ((array) (self::FILES[$class] ?? []) as $path) {
			if (is_file($libraries . '/' . $path)) {
				$file = $libraries . '/' . $path;

				break;
			}
		}

		$mapped = self::mapped($class, $libraries);

		// a host that maps the class to its own file, as a database bridge does, keeps it
		if ($file === '' || ($mapped !== null && realpath($mapped) !== realpath($file))) {
			return;
		}

		$patched = self::patch($class, (string) file_get_contents($file));

		if ($patched !== null) {
			// the input is joomla's own class file with a fixed edit, nothing from a request
			eval('?>' . $patched);
		}
	}

	/**
	 * The file JLoader or Composer would load for a class, or null when neither maps it.
	 */
	private static function mapped(string $class, string $libraries): ?string
	{
		if (class_exists('JLoader', false)) {
			$registered = JLoader::getClassList()[strtolower($class)] ?? null;

			if ($registered !== null) {
				return $registered;
			}
		}

		$composer = $libraries . '/vendor/autoload.php';

		if (!is_file($composer)) {
			return null;
		}

		// joomla unregisters composer's loader and wraps it; requiring again gives that instance
		$loader = require $composer;

		return $loader->findFile($class) ?: null;
	}
}
