<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Migrate;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupflare\Anachron\Drupal\Role\RoleTables;
use Throwable;

/**
 * Converts what Drupal 7 core kept.
 *
 * Settings, roles, users, formats, content types, vocabularies, terms, nodes and their revisions,
 * comments, image styles, menus and custom blocks. Field definitions and values follow in
 * `DrupalSevenContribData`, onto the entities made here. Ids are kept, so Drupal 7 code and stored
 * references still point at the same things.
 */
final class DrupalSevenContent
{
	private const MENUS = [
		'main-menu' => 'main',
		'management' => 'admin',
		'navigation' => 'tools',
		'user-menu' => 'account',
	];

	/**
	 * Entities made, by kind, and the reason for each thing left behind.
	 *
	 * @var array{imported: array<string, int>, skipped: array<string, string>}
	 */
	private array $report = ['imported' => [], 'skipped' => []];

	/**
	 * The Drupal 11 role id by Drupal 7 role number.
	 *
	 * @var array<int, string>
	 */
	private array $roles = [1 => 'anonymous', 2 => 'authenticated'];

	/**
	 * Takes the Drupal 7 database.
	 */
	public function __construct(private readonly Connection $source) {}

	/**
	 * Converts each kind in the order its references need.
	 *
	 * @return array{imported: array<string, int>, skipped: array<string, string>}
	 *   What was made and what was not.
	 */
	public function run(): array
	{
		$steps = [
			'settings' => $this->settings(...),
			'roles' => $this->roles(...),
			'formats' => $this->formats(...),
			'users' => $this->users(...),
			'content types' => $this->nodeTypes(...),
			'vocabularies' => $this->vocabularies(...),
			'terms' => $this->terms(...),
			'nodes' => $this->nodes(...),
			'comments' => $this->comments(...),
			'image styles' => $this->imageStyles(...),
			'menus' => $this->menus(...),
			'blocks' => $this->blocks(...),
		];
		foreach ($steps as $name => $step) {
			try {
				$step();
			} catch (Throwable $e) {
				$this->report['skipped'][$name] =
					$e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
			}
		}
		return $this->report;
	}

	/**
	 * Reads every row of a source table, or none when the table is absent.
	 *
	 * @return list<object>
	 *   The rows.
	 */
	private function rows(string $table, string ...$order): array
	{
		if (!$this->source->schema()->tableExists($table)) {
			return [];
		}
		$query = $this->source->select($table, 't')->fields('t');
		foreach ($order as $column) {
			$query->orderBy($column);
		}
		return $query->execute()->fetchAll();
	}

	/**
	 * Creates an entity, or updates the one installing the site already made under that id.
	 *
	 * @param string $type
	 *   The entity type.
	 * @param int|string $id
	 *   The id to keep.
	 * @param array<string, mixed> $values
	 *   The values, without the id.
	 */
	private function write(string $type, int|string $id, array $values): void
	{
		try {
			$storage = \Drupal::entityTypeManager()->getStorage($type);
			$entity = $storage->load($id);
			if ($entity === null) {
				$key = $storage->getEntityType()->getKey('id');
				$entity = $storage->create([$key => $id] + $values);
				$values = [];
			}
			assert(
				$entity instanceof ContentEntityInterface ||
					$entity instanceof ConfigEntityInterface,
			);
			foreach ($values as $name => $value) {
				$entity->set($name, $value);
			}
			$entity->setSyncing(true)->save();
			$this->report['imported'][$type] = ($this->report['imported'][$type] ?? 0) + 1;
		} catch (Throwable $e) {
			$this->report['skipped']["$type $id"] = $e->getMessage();
		}
	}

	/**
	 * Carries the site name, front page, error pages, time zone and registration setting.
	 */
	private function settings(): void
	{
		$variables = [];
		foreach ($this->rows('variable') as $row) {
			$variables[$row->name] = unserialize($row->value, ['allowed_classes' => false]);
		}
		$path = static fn(mixed $value): string => $value ? '/' . ltrim((string) $value, '/') : '';
		$this->configure('system.site', $variables, [
			'name' => ['site_name', 'strval'],
			'mail' => ['site_mail', 'strval'],
			'slogan' => ['site_slogan', 'strval'],
			'page.front' => ['site_frontpage', $path],
			'page.403' => ['site_403', $path],
			'page.404' => ['site_404', $path],
		]);
		if (($variables['site_frontpage'] ?? 'node') === 'node') {
			\Drupal::configFactory()
				->getEditable('system.site')
				->set('page.front', '/node')
				->save();
		}
		$this->configure('system.date', $variables, [
			'timezone.default' => ['date_default_timezone', 'strval'],
			'first_day' => ['date_first_day', 'intval'],
		]);
		$this->configure('user.settings', $variables, [
			'register' => [
				'user_register',
				static fn(mixed $value): string => match ((int) $value) {
					0 => 'admin_only',
					1 => 'visitors',
					default => 'visitors_admin_approval',
				},
			],
		]);
	}

	/**
	 * Sets each key of a configuration object the source has a variable for.
	 *
	 * @param string $name
	 *   The object name.
	 * @param array<string, mixed> $variables
	 *   The source's variables.
	 * @param array<string, array{string, callable}> $map
	 *   The variable and its conversion, by configuration key.
	 */
	private function configure(string $name, array $variables, array $map): void
	{
		$config = \Drupal::configFactory()->getEditable($name);
		foreach ($map as $key => [$variable, $convert]) {
			if (array_key_exists($variable, $variables)) {
				$config->set($key, $convert($variables[$variable]));
			}
		}
		$config->save();
	}

	/**
	 * Makes the roles with the permissions this site declares, and records their Drupal 7 numbers.
	 */
	private function roles(): void
	{
		$names = [];
		foreach ($this->rows('role', 'rid') as $role) {
			$rid = (int) $role->rid;
			$this->roles[$rid] ??= RoleTables::machineId($role->name);
			$names[$rid] = $role;
		}
		$declared = \Drupal::service('user.permissions')->getPermissions();
		$granted = [];
		foreach ($this->rows('role_permission') as $row) {
			if (isset($declared[$row->permission])) {
				$granted[(int) $row->rid][] = $row->permission;
			}
		}
		foreach ($names as $rid => $role) {
			$this->write('user_role', $this->roles[$rid], [
				'label' => $role->name,
				'weight' => (int) ($role->weight ?? 0),
				'permissions' => $granted[$rid] ?? [],
			]);
		}
		\Drupal::state()->set('anachron.d7_role_ids', $this->roles);
	}

	/**
	 * Makes the text formats with the filters the site has.
	 */
	private function formats(): void
	{
		$plugins = \Drupal::service('plugin.manager.filter');
		$filters = [];
		$missing = [];
		foreach ($this->rows('filter', 'weight') as $filter) {
			if (!$filter->status) {
				continue;
			}
			if (!$plugins->hasDefinition($filter->name)) {
				$this->report['skipped']["filter $filter->format.$filter->name"] =
					'the site has no such filter';
				$missing[$filter->format] = true;
				continue;
			}
			$filters[$filter->format][$filter->name] = [
				'id' => $filter->name,
				'provider' => $plugins->getDefinition($filter->name)['provider'],
				'status' => true,
				'weight' => (int) $filter->weight,
				'settings' => (array) unserialize($filter->settings ?: 'a:0:{}', [
					'allowed_classes' => false,
				]),
			];
		}
		foreach ($this->rows('filter_format') as $format) {
			if (!$format->status) {
				continue;
			}
			$kept = $filters[$format->format] ?? [];
			// the missing filter may have been what made the markup safe, so escape it
			if (
				isset($missing[$format->format]) &&
				!isset($kept['filter_html']) &&
				!isset($kept['filter_html_escape'])
			) {
				$filters[$format->format]['filter_html_escape'] = [
					'id' => 'filter_html_escape',
					'provider' => 'filter',
					'status' => true,
					'weight' => -100,
					'settings' => [],
				];
				$this->report['skipped']["format $format->format"] =
					'HTML is shown escaped until the missing filter is replaced';
			}
			$this->write('filter_format', $format->format, [
				'name' => $format->name,
				'weight' => (int) $format->weight,
				'filters' => $filters[$format->format] ?? [],
			]);
		}
	}

	/**
	 * Makes the accounts with their ids, roles and password hashes.
	 */
	private function users(): void
	{
		$roles = [];
		foreach ($this->rows('users_roles') as $row) {
			$roles[(int) $row->uid][] = $this->roles[(int) $row->rid] ?? null;
		}
		foreach ($this->rows('users', 'uid') as $user) {
			if ((int) $user->uid === 0) {
				continue;
			}
			$this->write('user', (int) $user->uid, [
				'name' => $user->name,
				'mail' => $user->mail,
				// the old hash is stored as it is; phpass checks it at the first login
				'pass' => ['value' => $user->pass, 'pre_hashed' => true],
				'status' => (int) $user->status,
				'created' => (int) $user->created,
				'access' => (int) $user->access,
				'login' => (int) $user->login,
				'init' => $user->init,
				'timezone' => $user->timezone ?: '',
				'roles' => array_values(array_filter($roles[(int) $user->uid] ?? [])),
			]);
		}
	}

	/**
	 * Makes the content types, keeping the base module Drupal 7 dispatched node hooks to.
	 */
	private function nodeTypes(): void
	{
		$bases = [];
		foreach ($this->rows('node_type') as $type) {
			if ($type->disabled) {
				continue;
			}
			$bases[$type->type] = $type->base;
			$this->write('node_type', $type->type, [
				'name' => $type->name,
				'description' => $type->description,
				'help' => $type->help,
			]);
		}
		\Drupal::state()->set('anachron.d7_node_base', $bases);
	}

	/**
	 * Makes the vocabularies under their machine names.
	 */
	private function vocabularies(): void
	{
		foreach ($this->rows('taxonomy_vocabulary') as $vocabulary) {
			$this->write('taxonomy_vocabulary', $vocabulary->machine_name, [
				'name' => $vocabulary->name,
				'description' => $vocabulary->description,
				'weight' => (int) $vocabulary->weight,
			]);
		}
	}

	/**
	 * Makes the terms with their ids and parents.
	 */
	private function terms(): void
	{
		$vocabularies = [];
		foreach ($this->rows('taxonomy_vocabulary') as $vocabulary) {
			$vocabularies[$vocabulary->vid] = $vocabulary->machine_name;
		}
		$parents = [];
		foreach ($this->rows('taxonomy_term_hierarchy') as $row) {
			$parents[$row->tid][] = (int) $row->parent;
		}
		foreach ($this->rows('taxonomy_term_data', 'tid') as $term) {
			$this->write('taxonomy_term', (int) $term->tid, [
				'vid' => $vocabularies[$term->vid],
				'name' => $term->name,
				'description' => ['value' => $term->description, 'format' => $term->format],
				'weight' => (int) $term->weight,
				'parent' => $parents[$term->tid] ?? [0],
			]);
		}
	}

	/**
	 * Makes each node, one revision at a time so its history and ids are kept.
	 */
	private function nodes(): void
	{
		$revisions = [];
		foreach ($this->rows('node_revision', 'vid') as $revision) {
			$revisions[$revision->nid][] = $revision;
		}
		$storage = \Drupal::entityTypeManager()->getStorage('node');
		foreach ($this->rows('node', 'nid') as $node) {
			$history = $revisions[$node->nid] ?? [];
			// the current revision goes last, so it is the default one
			usort(
				$history,
				static fn(object $a, object $b): int => [$a->vid === $node->vid, $a->vid] <=> [
					$b->vid === $node->vid,
					$b->vid,
				],
			);
			try {
				$entity = null;
				foreach ($history as $revision) {
					if ($entity === null) {
						$entity = $storage->create([
							'nid' => (int) $node->nid,
							'vid' => (int) $revision->vid,
							'type' => $node->type,
							'langcode' => $node->language ?: 'und',
							'created' => (int) $node->created,
						]);
					} else {
						$entity->setNewRevision();
						$entity->set('vid', (int) $revision->vid);
					}
					$entity->set('title', $revision->title);
					$entity->set('uid', (int) $node->uid);
					$entity->set('status', (int) $revision->status);
					$entity->set('promote', (int) $revision->promote);
					$entity->set('sticky', (int) $revision->sticky);
					$entity->set('changed', (int) $revision->timestamp);
					$entity->setRevisionUserId((int) $revision->uid);
					$entity->setRevisionCreationTime((int) $revision->timestamp);
					$entity->setRevisionLogMessage((string) $revision->log);
					$entity->isDefaultRevision(true);
					$entity->setSyncing(true)->save();
				}
				if ($entity !== null) {
					$this->report['imported']['node'] =
						($this->report['imported']['node'] ?? 0) + 1;
				}
			} catch (Throwable $e) {
				$this->report['skipped']["node $node->nid"] = $e->getMessage();
			}
		}
	}

	/**
	 * Makes the comments with their ids and threads, on a comment field per content type.
	 */
	private function comments(): void
	{
		if (!\Drupal::moduleHandler()->moduleExists('comment')) {
			return;
		}
		// drupal 7 gave every content type its comment bundle, whether or not anyone commented
		foreach ($this->rows('node_type') as $nodeType) {
			if (!$nodeType->disabled) {
				$this->commentField($nodeType->type);
			}
		}
		$types = [];
		foreach ($this->rows('node', 'nid') as $node) {
			$types[$node->nid] = $node->type;
		}
		foreach ($this->rows('comment', 'cid') as $comment) {
			if (!isset($types[$comment->nid])) {
				continue;
			}
			$type = $types[$comment->nid];
			$this->write('comment', (int) $comment->cid, [
				'comment_type' => "comment_node_$type",
				'field_name' => "comment_node_$type",
				'entity_type' => 'node',
				'entity_id' => (int) $comment->nid,
				'pid' => (int) $comment->pid ?: null,
				'uid' => (int) $comment->uid,
				'subject' => $comment->subject,
				'name' => $comment->name,
				'mail' => $comment->mail,
				'homepage' => $comment->homepage,
				'hostname' => $comment->hostname,
				'created' => (int) $comment->created,
				'changed' => (int) $comment->changed,
				'status' => (int) $comment->status,
				'thread' => $comment->thread,
				'langcode' => $comment->language ?: 'und',
			]);
		}
	}

	/**
	 * Makes the comment type and field one content type's comments hang on.
	 */
	private function commentField(string $type): void
	{
		$name = "comment_node_$type";
		$this->write('comment_type', $name, [
			'label' => "$type comment",
			'target_entity_type_id' => 'node',
		]);
		\Drupal::service('comment.manager')->addBodyField($name);
		$manager = \Drupal::entityTypeManager();
		if ($manager->getStorage('field_storage_config')->load("node.$name") === null) {
			$manager
				->getStorage('field_storage_config')
				->create([
					'field_name' => $name,
					'entity_type' => 'node',
					'type' => 'comment',
					'settings' => ['comment_type' => $name],
				])
				->save();
		}
		// the list of storages a field is checked against can predate the one just made
		\Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
		if ($manager->getStorage('field_config')->load("node.$type.$name") === null) {
			$manager
				->getStorage('field_config')
				->create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => $type])
				->save();
		}
	}

	/**
	 * Makes the image styles with the effects the site has.
	 */
	private function imageStyles(): void
	{
		if (!\Drupal::entityTypeManager()->hasDefinition('image_style')) {
			return;
		}
		$plugins = \Drupal::service('plugin.manager.image.effect');
		$effects = [];
		foreach ($this->rows('image_effects', 'weight') as $effect) {
			if (!$plugins->hasDefinition($effect->name)) {
				$this->report['skipped']["image effect $effect->name"] =
					'the site has no such effect';
				continue;
			}
			$uuid = \Drupal::service('uuid')->generate();
			$effects[$effect->isid][$uuid] = [
				'uuid' => $uuid,
				'id' => $effect->name,
				'weight' => (int) $effect->weight,
				'data' => (array) unserialize($effect->data, ['allowed_classes' => false]),
			];
		}
		foreach ($this->rows('image_styles') as $style) {
			$this->write('image_style', $style->name, [
				'label' => $style->label ?: $style->name,
				'effects' => $effects[$style->isid] ?? [],
			]);
		}
	}

	/**
	 * Makes the menus and the links people added to them.
	 *
	 * Links a module declared come back from that module, so only `menu` module links are read.
	 */
	private function menus(): void
	{
		if (!\Drupal::entityTypeManager()->hasDefinition('menu_link_content')) {
			return;
		}
		foreach ($this->rows('menu_custom') as $menu) {
			$this->write('menu', self::MENUS[$menu->menu_name] ?? $menu->menu_name, [
				'label' => $menu->title,
				'description' => $menu->description,
			]);
		}
		$storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
		$made = [];
		foreach ($this->rows('menu_links', 'depth', 'mlid') as $link) {
			if ($link->module !== 'menu') {
				continue;
			}
			// drupal 7 flagged <front> as external
			$uri = match (true) {
				$link->link_path === '<front>' => 'internal:/',
				(bool) $link->external => $link->link_path,
				default => "internal:/$link->link_path",
			};
			$options = (array) unserialize($link->options, ['allowed_classes' => false]);
			$entity = $storage->create([
				'title' => $link->link_title,
				'menu_name' => self::MENUS[$link->menu_name] ?? $link->menu_name,
				'link' => [
					'uri' => $uri,
					'options' => $options,
				],
				'parent' => $made[$link->plid] ?? '',
				'weight' => (int) $link->weight,
				'expanded' => (bool) $link->expanded,
				'enabled' => !$link->hidden,
			]);
			try {
				$entity->save();
				$made[$link->mlid] = 'menu_link_content:' . $entity->uuid();
				$this->report['imported']['menu_link_content'] =
					($this->report['imported']['menu_link_content'] ?? 0) + 1;
			} catch (Throwable $e) {
				$this->report['skipped']["menu link $link->mlid"] = $e->getMessage();
			}
		}
	}

	/**
	 * Gives the Drupal 7 default theme's machine name.
	 */
	private function sourceTheme(): string
	{
		foreach ($this->rows('variable') as $row) {
			if ($row->name === 'theme_default') {
				return (string) unserialize($row->value, ['allowed_classes' => false]);
			}
		}
		return 'bartik';
	}

	/**
	 * Gives the conditions that show a block to the people and pages Drupal 7 showed it to.
	 *
	 * @param object $block
	 *   The Drupal 7 block row.
	 * @param list<string|null>|null $roles
	 *   The roles it was limited to, or null when it was not.
	 *
	 * @return array<string, array<string, mixed>>|null
	 *   The conditions, or null when they cannot be expressed.
	 */
	private function visibility(object $block, ?array $roles): ?array
	{
		$conditions = [];
		if ($roles !== null) {
			$roles = array_values(array_filter($roles));
			if ($roles === []) {
				return null;
			}
			$conditions['user_role'] = [
				'id' => 'user_role',
				'roles' => array_combine($roles, $roles),
				'negate' => false,
				'context_mapping' => ['user' => '@user.current_user_context:current_user'],
			];
		}
		// 2 is php code that decided, which has no drupal 11 condition
		if ((int) $block->visibility === 2) {
			return null;
		}
		$pages = preg_split('/\R/', (string) $block->pages, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		if ($pages !== []) {
			$conditions['request_path'] = [
				'id' => 'request_path',
				'pages' => implode(
					"\n",
					array_map(
						static fn(string $page): string => $page === '<front>'
							? $page
							: '/' . trim($page),
						$pages,
					),
				),
				'negate' => (int) $block->visibility === 0,
			];
		}
		return $conditions;
	}

	/**
	 * Makes the custom blocks and places each where the default theme had it.
	 */
	private function blocks(): void
	{
		$custom = $this->rows('block_custom', 'bid');
		if ($custom === [] || !\Drupal::entityTypeManager()->hasDefinition('block_content')) {
			return;
		}
		$manager = \Drupal::entityTypeManager();
		if ($manager->getStorage('block_content_type')->load('basic') === null) {
			$this->write('block_content_type', 'basic', ['label' => 'Basic block']);
			\Drupal::service('plugin.cache_clearer')->clearCachedDefinitions();
		}
		if ($manager->getStorage('field_config')->load('block_content.basic.body') === null) {
			block_content_add_body_field('basic');
		}
		$theme = \Drupal::config('system.theme')->get('default');
		$regions = system_region_list($theme);
		$placed = [];
		foreach ($this->rows('block') as $block) {
			if (
				$block->module === 'block' &&
				$block->theme === $this->sourceTheme() &&
				$block->status &&
				$block->region !== '-1'
			) {
				$placed[(int) $block->delta] = $block;
			}
		}
		$restricted = [];
		foreach ($this->rows('block_role') as $role) {
			if ($role->module === 'block') {
				$restricted[(int) $role->delta][] = $this->roles[(int) $role->rid] ?? null;
			}
		}
		foreach ($custom as $row) {
			$content = $manager->getStorage('block_content')->create([
				'type' => 'basic',
				'info' => $row->info,
				'body' => ['value' => $row->body, 'format' => $row->format],
			]);
			$content->save();
			$this->report['imported']['block_content'] =
				($this->report['imported']['block_content'] ?? 0) + 1;
			$block = $placed[(int) $row->bid] ?? null;
			if ($block === null) {
				continue;
			}
			$visibility = $this->visibility($block, $restricted[(int) $row->bid] ?? null);
			if ($visibility === null) {
				$this->report['skipped']["block $row->bid"] =
					'not placed: who saw it cannot be carried over';
				continue;
			}
			$this->write('block', "d7_block_$row->bid", [
				'visibility' => $visibility,
				'theme' => $theme,
				'region' => isset($regions[$block->region]) ? $block->region : 'content',
				'weight' => (int) $block->weight,
				'plugin' => 'block_content:' . $content->uuid(),
				'settings' => [
					'id' => 'block_content:' . $content->uuid(),
					'label' =>
						($block->title === '<none>' ? $row->info : $block->title) ?: $row->info,
					'label_display' => $block->title === '<none>' ? '0' : 'visible',
				],
			]);
		}
	}
}
