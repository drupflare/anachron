<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Migrate;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use RuntimeException;
use Throwable;

/**
 * Converts a Drupal 7 to 12 database into a freshly installed site on the shipped core.
 *
 * Drupal 7 has another data model, so its entities are made one kind at a time and then its contrib
 * data copied. Drupal 8 and later share one model, so their configuration is imported through core's
 * config entities and their rows are copied table by table. Nothing of the site's code is changed.
 */
final class SiteConverter
{
	private const BATCH = 500;
	// rebuilt by the site itself, or about the running site and not its content
	private const DERIVED =
		'/^(cache|sessions$|watchdog$|queue$|semaphore$|router$|menu_tree$|batch$|flood$' .
		'|key_value|config$|search_|help_search|sqlite_)/';
	private const RENAMED_MODULES = [
		'ckeditor' => 'ckeditor5',
		'list' => 'options',
		'menu' => 'menu_ui',
	];

	/**
	 * What the run did, by kind.
	 *
	 * @var array<string, mixed>
	 */
	private array $report = [
		'version' => 0,
		'modules' => [],
		'config' => 0,
		'tables' => [],
		'entities' => [],
		'skipped' => [],
	];

	/**
	 * Takes the source database; the target is the site's own.
	 *
	 * With $replace, content the target already holds is deleted first instead of refused.
	 */
	public function __construct(
		private readonly Connection $source,
		private readonly bool $replace = false,
	) {}

	/**
	 * Converts the source into this site.
	 *
	 * @return array<string, mixed>
	 *   The source version, the modules enabled, the configuration objects written, the rows per
	 *   table, the entities made, and everything skipped with the reason.
	 */
	public function convert(): array
	{
		$version = $this->version();
		$this->report['version'] = $version;
		// drupal 7 modules declare no core version, so the served site must accept them
		$this->report['switches'] = $version === 7 ? ['anachron_ignore_core_requirement'] : [];
		$this->replace ? $this->clearContent() : $this->requireFreshSite();
		$version === 7 ? $this->drupalSeven() : $this->modern();
		return $this->report;
	}

	/**
	 * Rebuilds what the converted site derives from its data.
	 *
	 * Run it in a new process: the one that converted still holds lists from before the modules were
	 * enabled, and a Drupal 7 default view built from them fails.
	 */
	public static function rebuild(): void
	{
		// drupal 7 cache tables are not among the bins core's flush clears
		$database = \Drupal::database();
		foreach ($database->schema()->findTables('cache%') as $table) {
			$database->truncate($table)->execute();
		}
		drupal_flush_all_caches();
		if (\Drupal::moduleHandler()->moduleExists('node')) {
			node_access_rebuild();
		}
	}

	/**
	 * Reads the major version the source database was last updated by.
	 */
	private function version(): int
	{
		$schema = $this->source->schema();
		if ($schema->tableExists('key_value')) {
			// system's own number lags the core version, so the newest of all modules is read
			$values = $this->source
				->select('key_value', 'k')
				->fields('k', ['value'])
				->condition('collection', 'system.schema')
				->execute()
				->fetchCol();
			$installed = max([
				0,
				...array_map(
					static fn(string $value): int => (int) unserialize($value, [
						'allowed_classes' => false,
					]),
					$values,
				),
			]);
			if ($installed >= 8000) {
				return intdiv($installed, 1000);
			}
		}
		if ($schema->tableExists('system')) {
			$installed = (int) $this->source
				->select('system', 's')
				->fields('s', ['schema_version'])
				->condition('name', 'system')
				->execute()
				->fetchField();
			if (intdiv($installed, 1000) === 7) {
				return 7;
			}
		}
		throw new RuntimeException('the source is not a Drupal 7 or later database');
	}

	/**
	 * Refuses a site that has content, which the copy would replace.
	 */
	private function requireFreshSite(): void
	{
		foreach (['node', 'file_managed', 'taxonomy_term_data'] as $table) {
			$database = \Drupal::database();
			if (
				$database->schema()->tableExists($table) &&
				$database->select($table)->countQuery()->execute()->fetchField() > 0
			) {
				throw new RuntimeException("the site is not fresh: $table has rows");
			}
		}
	}

	/**
	 * Removes the content a target ships with, so the source's ids are free.
	 *
	 * File records are truncated; deleting file entities would delete the files themselves.
	 */
	private function clearContent(): void
	{
		$entities = \Drupal::entityTypeManager();
		foreach (
			[
				'comment',
				'node',
				'taxonomy_term',
				'media',
				'block_content',
				'menu_link_content',
				'path_alias',
			]
			as $type
		) {
			if ($entities->hasDefinition($type)) {
				$storage = $entities->getStorage($type);
				$storage->delete($storage->loadMultiple());
			}
		}
		$database = \Drupal::database();
		foreach (['file_managed', 'file_usage'] as $table) {
			if ($database->schema()->tableExists($table)) {
				$database->truncate($table)->execute();
			}
		}
	}

	/**
	 * Enables the source's modules, then converts its content and copies the rest.
	 */
	private function drupalSeven(): void
	{
		$enabled = $this->source
			->select('system', 's')
			->fields('s', ['name'])
			->condition('type', 'module')
			->condition('status', 1)
			->execute()
			->fetchCol();
		// what drupal 7 did in core or did not need: old password hashes, and blocks, links and
		// aliases as entities
		$this->enable(
			[...$enabled, 'phpass', 'block_content', 'menu_link_content', 'menu_ui', 'path_alias'],
			[],
		);
		// drupal 7's node listing and admin lists are optional core views on drupal 11
		try {
			\Drupal::service('config.installer')->installOptionalConfig();
		} catch (Throwable $e) {
			$this->report['skipped']['optional config'] =
				$e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
		}
		$this->files();
		$content = (new DrupalSevenContent($this->source))->run();
		$this->report['entities'] = $content['imported'];
		$this->report['skipped'] += $content['skipped'];
		$this->nodeFrontPage();
		$carried = (new DrupalSevenContribData($this->source, \Drupal::database(), true))->carry();
		$this->report['tables'] += $carried['tables'];
		$this->report['fields'] = $carried['fields'];
		$this->report['skipped'] += $carried['skipped'];
		$this->sourceAliases();
	}

	/**
	 * Makes the site's path aliases exactly the source's.
	 *
	 * Pathauto runs on every record a migration saves and adds aliases the old site never had.
	 */
	private function sourceAliases(): void
	{
		if (
			!$this->source->schema()->tableExists('url_alias') ||
			!\Drupal::entityTypeManager()->hasDefinition('path_alias')
		) {
			return;
		}
		$database = \Drupal::database();
		$database->truncate('path_alias')->execute();
		$database->truncate('path_alias_revision')->execute();
		$storage = \Drupal::entityTypeManager()->getStorage('path_alias');
		$storage->resetCache();
		$rows = $this->source->select('url_alias', 'u')->fields('u')->orderBy('pid')->execute();
		$written = 0;
		foreach ($rows as $row) {
			$storage
				->create([
					'path' => "/$row->source",
					'alias' => "/$row->alias",
					'langcode' => $row->language ?: 'und',
				])
				->save();
			$written++;
		}
		$this->report['tables']['url_alias'] = $written;
	}

	/**
	 * Serves `/node` again when it is the front page, through the view core ships disabled.
	 */
	private function nodeFrontPage(): void
	{
		$front = \Drupal::config('system.site')->get('page.front');
		if ($front !== '/node' || !\Drupal::entityTypeManager()->hasDefinition('view')) {
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage('view');
		$view = $storage->load('promoted_content') ?? $storage->load('frontpage');
		if ($view === null) {
			$this->report['skipped']['front page'] = 'no core view serves /node';
			return;
		}
		$view->setStatus(true)->save();
	}

	/**
	 * Copies the Drupal 7 file records with their ids; the host moves the files themselves.
	 */
	private function files(): void
	{
		if (!\Drupal::moduleHandler()->moduleExists('file')) {
			return;
		}
		$target = \Drupal::database();
		$uuid = \Drupal::service('uuid');
		$copied = 0;
		foreach ($this->source->select('file_managed', 'f')->fields('f')->execute() as $file) {
			$target
				->insert('file_managed')
				->fields([
					'fid' => $file->fid,
					'uuid' => $uuid->generate(),
					'langcode' => 'en',
					'uid' => $file->uid,
					'filename' => $file->filename,
					'uri' => $file->uri,
					'filemime' => $file->filemime,
					'filesize' => $file->filesize,
					'status' => $file->status,
					'created' => $file->timestamp,
					'changed' => $file->timestamp,
				])
				->execute();
			$copied++;
		}
		$this->report['tables']['file_managed'] = $copied;
	}

	/**
	 * Imports a Drupal 8 or later site: its modules, its configuration, then its rows.
	 */
	private function modern(): void
	{
		$extension = $this->sourceConfig()['core.extension'] ?? null;
		if ($extension === null) {
			throw new RuntimeException('the source has no core.extension configuration');
		}
		$modules = array_keys($extension['module'] ?? []);
		// drupal 8 and 9 hashed passwords with the scheme drupal 11 keeps in its own module
		if ($this->hasPhpassHashes()) {
			$modules[] = 'phpass';
		}
		$this->enable(
			array_values(array_diff($modules, [$extension['profile'] ?? ''])),
			array_keys($extension['theme'] ?? []),
		);
		$this->configuration($this->sourceConfig());
		$this->rows();
		$this->urlAliases();
	}

	/**
	 * Installs the modules and themes the shipped core or the site's code provides.
	 *
	 * @param list<string> $modules
	 *   The source's module names.
	 * @param list<string> $themes
	 *   The source's theme names.
	 */
	private function enable(array $modules, array $themes): void
	{
		$available = \Drupal::service('extension.list.module');
		$install = [];
		foreach ($modules as $module) {
			$module = self::RENAMED_MODULES[$module] ?? $module;
			// a drupal 7 module sharing a core name ships renamed, and the site may need both
			$names = array_filter(
				[$module, ModuleAliases::TABLE[$module] ?? null],
				static fn(?string $name): bool => $name !== null && $available->exists($name),
			);
			if ($names === []) {
				$this->report['skipped']["module $module"] = 'neither the core nor the site has it';
			}
			array_push($install, ...array_values($names));
		}
		$install = array_values(array_unique($install));
		$installer = \Drupal::service('module_installer');
		try {
			$installer->install($install);
		} catch (Throwable) {
			// one module that cannot install must not keep the others out
			foreach ($install as $module) {
				try {
					$installer->install([$module]);
				} catch (Throwable $e) {
					$this->report['skipped']["module $module"] = $e->getMessage();
				}
			}
		}
		$this->report['modules'] = array_values(
			array_filter(
				$install,
				static fn(string $module): bool => \Drupal::moduleHandler()->moduleExists($module),
			),
		);
		$themeList = \Drupal::service('extension.list.theme');
		foreach ($themes as $theme) {
			try {
				if ($themeList->exists($theme)) {
					\Drupal::service('theme_installer')->install([$theme]);
				} else {
					$this->report['skipped']["theme $theme"] =
						'neither the core nor the site has it';
				}
			} catch (Throwable $e) {
				$this->report['skipped']["theme $theme"] = $e->getMessage();
			}
		}
	}

	/**
	 * Reads every configuration object of the source.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The data by name.
	 */
	private function sourceConfig(): array
	{
		$rows = $this->source
			->select('config', 'c')
			->fields('c', ['name', 'data'])
			->condition('collection', '')
			->execute();
		$config = [];
		foreach ($rows as $row) {
			$config[$row->name] = (array) unserialize($row->data, ['allowed_classes' => false]);
		}
		return $config;
	}

	/**
	 * Writes the configuration, each object after the ones it depends on.
	 *
	 * Config entities go through their storage, so core's presave fills what an older core lacked.
	 *
	 * @param array<string, array<string, mixed>> $config
	 *   The source's configuration.
	 */
	private function configuration(array $config): void
	{
		unset($config['core.extension']);
		$prefixes = [];
		foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $type) {
			if ($type instanceof ConfigEntityTypeInterface) {
				$prefixes[$type->getConfigPrefix() . '.'] = $id;
			}
		}
		$done = [];
		$write = function (string $name) use (&$write, &$done, $config, $prefixes): void {
			if (isset($done[$name]) || !isset($config[$name])) {
				return;
			}
			$done[$name] = true;
			foreach ($config[$name]['dependencies']['config'] ?? [] as $dependency) {
				$write($dependency);
			}
			try {
				$this->writeConfig($name, $config[$name], $prefixes);
			} catch (Throwable $e) {
				$this->report['skipped']["config $name"] =
					$e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
			}
		};
		foreach (array_keys($config) as $name) {
			$write($name);
		}
	}

	/**
	 * Writes one configuration object.
	 *
	 * @param string $name
	 *   The object name.
	 * @param array<string, mixed> $data
	 *   Its data.
	 * @param array<string, string> $prefixes
	 *   The config entity type by name prefix.
	 */
	private function writeConfig(string $name, array $data, array $prefixes): void
	{
		foreach ($prefixes as $prefix => $type) {
			if (!str_starts_with($name, $prefix)) {
				continue;
			}
			$storage = \Drupal::entityTypeManager()->getStorage($type);
			assert($storage instanceof ConfigEntityStorageInterface);
			$id = substr($name, strlen($prefix));
			$existing = $storage->load($id);
			if ($type === 'editor') {
				$data = $this->editor($name, $data);
			}
			$entity = $storage->createFromStorageRecord($data);
			if ($existing !== null) {
				$entity->enforceIsNew(false);
				$entity->setOriginalId($id);
				$entity->set('uuid', $existing->uuid());
			}
			$entity->setSyncing(true)->save();
			$this->report['config']++;
			return;
		}
		$owner = explode('.', $name)[0];
		if (
			$owner !== 'core' &&
			!\Drupal::moduleHandler()->moduleExists($owner) &&
			!\Drupal::service('theme_handler')->themeExists($owner)
		) {
			$this->report['skipped']["config $name"] = "$owner is not enabled";
			return;
		}
		\Drupal::configFactory()->getEditable($name)->setData($data)->save(true);
		$this->report['config']++;
	}

	/**
	 * Gives an older text editor's settings the shape the shipped core reads.
	 *
	 * Drupal 11 removed CKEditor 4 and its upgrade, so such an editor gets the CKEditor 5 toolbar
	 * core builds from the text format's allowed HTML. Early CKEditor 5 kept the list options one
	 * level up.
	 *
	 * @param string $name
	 *   The object name.
	 * @param array<string, mixed> $data
	 *   The editor's data.
	 *
	 * @return array<string, mixed>
	 *   The data to save.
	 */
	private function editor(string $name, array $data): array
	{
		if ($data['editor'] === 'ckeditor') {
			$format = \Drupal::entityTypeManager()
				->getStorage('filter_format')
				->load($data['format']);
			[$built] = \Drupal::service(
				'ckeditor5.smart_default_settings',
			)->computeSmartDefaultSettings(null, $format);
			$this->report['skipped']["toolbar of $name"] =
				'CKEditor 4 layout not kept; the toolbar follows the format\'s allowed HTML';
			return ['settings' => $built->getSettings(), 'editor' => 'ckeditor5'] + $data;
		}
		$list = $data['settings']['plugins']['ckeditor5_list'] ?? null;
		if ($data['editor'] === 'ckeditor5' && $list !== null && !isset($list['properties'])) {
			$data['settings']['plugins']['ckeditor5_list'] = [
				'properties' => [
					'reversed' => (bool) ($list['reversed'] ?? false),
					'startIndex' => (bool) ($list['startIndex'] ?? true),
				],
				'multiBlock' => true,
			];
		}
		return $data;
	}

	/**
	 * Replaces each site table with the source's rows, for the columns both have.
	 */
	private function rows(): void
	{
		$target = \Drupal::database();
		// the source is always sqlite, and core's findTables() sees only the default connection
		$tables = $this->source
			->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")
			->fetchCol();
		foreach ($tables as $table) {
			if (preg_match(self::DERIVED, $table) === 1 || preg_match('/^\w+$/', $table) !== 1) {
				continue;
			}
			$rows = $this->batch($table, 0);
			if ($rows === []) {
				continue;
			}
			if (!$target->schema()->tableExists($table)) {
				$this->report['skipped']["table $table"] = 'the site has no such table';
				continue;
			}
			$columns = [];
			foreach (array_keys($rows[0]) as $column) {
				if ($target->schema()->fieldExists($table, $column)) {
					$columns[] = $column;
				} else {
					$this->report['skipped']["column $table.$column"] =
						'the site has no such column';
				}
			}
			if ($columns === []) {
				continue;
			}
			// what a fresh install put there, such as the first user, gives way to the source's
			$target->truncate($table)->execute();
			$copied = 0;
			$offset = 0;
			while ($rows !== []) {
				$insert = $target->insert($table)->fields($columns);
				foreach ($rows as $row) {
					$insert->values(array_intersect_key($row, array_flip($columns)));
				}
				$insert->execute();
				$copied += count($rows);
				$offset += self::BATCH;
				$rows = count($rows) === self::BATCH ? $this->batch($table, $offset) : [];
			}
			$this->report['tables'][$table] = $copied;
		}
	}

	/**
	 * Reads one batch of a source table.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows.
	 */
	private function batch(string $table, int $offset): array
	{
		return $this->source
			->queryRange('SELECT * FROM {' . $table . '}', $offset, self::BATCH)
			->fetchAll(FetchAs::Associative);
	}

	/**
	 * Makes path aliases from the table Drupal 8.0 to 8.7 kept them in.
	 */
	private function urlAliases(): void
	{
		if (
			!$this->source->schema()->tableExists('url_alias') ||
			!\Drupal::entityTypeManager()->hasDefinition('path_alias')
		) {
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage('path_alias');
		$rows = $this->source->select('url_alias', 'u')->fields('u')->orderBy('pid')->execute();
		foreach ($rows as $row) {
			$storage
				->create([
					'path' => $row->source,
					'alias' => $row->alias,
					'langcode' => $row->langcode,
				])
				->save();
			$this->report['tables']['url_alias'] = ($this->report['tables']['url_alias'] ?? 0) + 1;
		}
	}

	/**
	 * Tells whether the source holds password hashes only the phpass module can check.
	 */
	private function hasPhpassHashes(): bool
	{
		$query = $this->source->select('users_field_data', 'u');
		$query->addExpression('1');
		$query->condition('pass', $this->source->escapeLike('$S$') . '%', 'LIKE');
		return $query->range(0, 1)->execute()->fetchField() !== false;
	}
}
