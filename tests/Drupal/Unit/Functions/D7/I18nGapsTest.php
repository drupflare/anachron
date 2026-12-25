<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/language/src/LanguageNegotiatorInterface.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/language/src/LanguageSwitcherInterface.php';
require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/src/StringInterface.php';
require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/src/StringBase.php';
require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/src/TranslationString.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/locale/src/StringStorageInterface.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/path_alias/src/AliasManagerInterface.php';
if (is_file(dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/src/LocaleXss.php')) {
	require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/src/LocaleXss.php';
}
require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/locale/locale.module';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/language/src/ConfigurableLanguageManagerInterface.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/language/src/ConfigurableLanguageInterface.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/language/src/Entity/ConfigurableLanguage.php';

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\LanguageNegotiatorInterface;
use Drupal\language\LanguageSwitcherInterface;
use Drupal\locale\StringStorageInterface;
use Drupal\locale\TranslationString;
use Drupal\taxonomy\TermInterface;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class I18nGapsTest extends TestCase
{
	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$memory = $this->createMock(CacheBackendInterface::class);
		$memory->method('get')->willReturn(false);
		$services += ['string_translation' => $this->translation(), 'cache.memory' => $memory];
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => array_key_exists($id, $services));
		$container
			->method('get')
			->willReturnCallback(static fn(string $id): object => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString(),
			);
		return $translation;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function state(array &$values): StateInterface
	{
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				fn(string $key, mixed $default = null) => $values[$key] ?? $default,
			);
		$state
			->method('set')
			->willReturnCallback(function (string $key, mixed $value) use (&$values): void {
				$values[$key] = $value;
			});
		return $state;
	}

	/**
	 * @param array<int|string, object> $loaded
	 */
	private function storage(array $loaded): EntityStorageInterface
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn($id) => $loaded[$id] ?? null);
		$storage
			->method('loadMultiple')
			->willReturnCallback(
				fn(?array $ids = null) => $ids === null
					? $loaded
					: array_intersect_key($loaded, array_flip($ids)),
			);
		return $storage;
	}

	/**
	 * @param array<string, EntityStorageInterface> $storages
	 */
	private function entityTypeManager(array $storages): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->willReturnCallback(fn($type) => $storages[$type]);
		return $manager;
	}

	private function entityTypeRepository(string $entityTypeId): EntityTypeRepositoryInterface
	{
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturn($entityTypeId);
		return $repository;
	}

	private function themeManager(): ThemeManagerInterface
	{
		$theme = $this->createMock(ThemeManagerInterface::class);
		$theme->method('hasActiveTheme')->willReturn(false);
		return $theme;
	}

	private function moduleHandler(bool $forumEnabled = false): ModuleHandlerInterface
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('moduleExists')
			->willReturnCallback(fn(string $module) => $module === 'forum' && $forumEnabled);
		return $handler;
	}

	protected function setUp(): void
	{
		CompatibilityRecord::reset();
		$_SESSION = [];
	}

	public function testEveryFunctionIsDefined(): void
	{
		foreach (
			[
				'menu_load_all',
				'_menu_parent_depth_limit',
				'_menu_parents_recurse',
				'menu_edit_item_validate',
				'forum_forum_load',
				'_forum_node_check_node_type',
				'language_negotiation_get_switch_links',
				'locale_translate_edit_form_validate',
				'locale_translate_edit_form_submit',
				'_locale_translate_seek_query',
				'_field_invoke_get_instances',
				'taxonomy_field_formatter_prepare_view',
				'taxonomy_term_view',
				'locale_string_is_safe',
				'_locale_invalidate_js',
			]
			as $name
		) {
			self::assertTrue(function_exists($name), $name);
		}
	}

	public function testMenuLoadAllKeysMenusByD7Name(): void
	{
		$menu = new class {
			public function id(): string
			{
				return 'main';
			}

			public function label(): string
			{
				return 'Main';
			}

			public function getDescription(): string
			{
				return 'Site links';
			}
		};
		$this->services([
			'entity_type.manager' => $this->entityTypeManager([
				'menu' => $this->storage(['main' => $menu]),
			]),
		]);

		self::assertSame(
			[
				'main-menu' => [
					'menu_name' => 'main-menu',
					'title' => 'Main',
					'description' => 'Site links',
				],
			],
			menu_load_all(),
		);
	}

	public function testParentDepthLimitIsTheMaximumWhenNoChildren(): void
	{
		$this->services([]);
		self::assertSame(
			MENU_MAX_DEPTH - 1,
			_menu_parent_depth_limit(['mlid' => 0, 'has_children' => 0]),
		);
		self::assertSame(
			MENU_MAX_DEPTH - 1,
			_menu_parent_depth_limit(['mlid' => 5, 'has_children' => 0]),
		);
	}

	public function testParentsRecurseListsLinksWithLabelsAndStopsAtTheDepthLimit(): void
	{
		$this->services([]);
		$link = fn(int $mlid, int $depth, array $extra = []) => array_merge(
			[
				'mlid' => $mlid,
				'depth' => $depth,
				'hidden' => 0,
				'link_title' => 'Item ' . $mlid,
				'link_path' => 'node/' . $mlid,
				'module' => 'menu',
			],
			$extra,
		);
		$tree = [
			['link' => $link(1, 1), 'below' => [['link' => $link(2, 2), 'below' => []]]],
			['link' => $link(3, 1, ['hidden' => 1]), 'below' => []],
			['link' => $link(4, 1), 'below' => []],
			['link' => $link(5, 3), 'below' => []],
		];
		$options = [];

		_menu_parents_recurse($tree, 'main-menu', '', $options, 4, 2);

		self::assertSame(
			[
				'main-menu:1' => ' Item 1',
				'main-menu:2' => '-- Item 2',
				'main-menu:3' => ' Item 3 (disabled)',
			],
			$options,
		);
	}

	public function testEditItemValidateReportsAnEmptyPath(): void
	{
		$aliases = $this->createMock(AliasManagerInterface::class);
		$aliases->method('getPathByAlias')->willReturn('/');
		$this->services([
			'path_alias.manager' => $aliases,
			'module_handler' => $this->moduleHandler(),
			'theme.manager' => $this->themeManager(),
		]);
		$state = ['values' => ['link_path' => '', 'options' => []]];

		menu_edit_item_validate([], $state);

		self::assertArrayHasKey('link_path', form_set_error(null));
		self::assertSame('', $state['values']['link_path']);
	}

	public function testForumLoadIsFalseAndRefusesWhenForumIsEnabled(): void
	{
		$this->services(['module_handler' => $this->moduleHandler(false)]);
		self::assertFalse(forum_forum_load());
		self::assertSame([], CompatibilityRecord::all());

		$this->services(['module_handler' => $this->moduleHandler(true)]);
		self::assertFalse(forum_forum_load(1));
		self::assertSame(CompatibilityRecord::REFUSED, CompatibilityRecord::all()[0]['outcome']);
	}

	public function testForumNodeCheckFollowsTheForumField(): void
	{
		$this->services([
			'entity_type.manager' => $this->entityTypeManager([
				'field_config' => $this->storage([]),
			]),
		]);
		self::assertFalse(_forum_node_check_node_type((object) ['type' => 'article']));

		$this->services([
			'entity_type.manager' => $this->entityTypeManager([
				'field_config' => $this->storage([
					'node.article.taxonomy_forums' => $this->createMock(FieldConfig::class),
				]),
			]),
		]);
		self::assertTrue(_forum_node_check_node_type((object) ['type' => 'article']));
	}

	public function testSwitchLinksTakeTheFirstProviderThatGivesLinks(): void
	{
		$switcher = $this->createMock(LanguageSwitcherStub::class);
		$switcher->method('getLanguageSwitchLinks')->willReturn(['fr' => ['href' => '/fr/node/1']]);
		$negotiator = $this->createMock(LanguageNegotiatorInterface::class);
		$negotiator->method('getNegotiationMethods')->willReturn([
			'language-url' => ['class' => LanguageSwitcherStub::class],
			'language-selected' => ['class' => PlainNegotiationStub::class],
		]);
		$negotiator->method('getNegotiationMethodInstance')->willReturn($switcher);
		$requests = new RequestStack();
		$requests->push(new Request());
		$url = $this->createMock(Url::class);
		$url->method('getOptions')->willReturn([]);
		$validator = $this->createMock(PathValidatorInterface::class);
		$validator->method('getUrlIfValidWithoutAccessCheck')->willReturn($url);
		$this->services([
			'language_negotiator' => $negotiator,
			'module_handler' => $this->moduleHandler(),
			'request_stack' => $requests,
			'path.validator' => $validator,
		]);

		$links = language_negotiation_get_switch_links('language', 'node/1');

		self::assertSame('locale-url', $links->provider);
		self::assertSame(
			['fr' => ['href' => '/fr/node/1', 'attributes' => ['xml:lang' => 'fr']]],
			$links->links,
		);
	}

	public function testLocaleStringIsSafeRejectsScripts(): void
	{
		$this->services([]);
		self::assertFalse(locale_string_is_safe('<script>alert(1)</script>'));
		self::assertTrue(locale_string_is_safe('Hello [node:title] there'));
		self::assertTrue(locale_string_is_safe('<em>kept</em>'));
	}

	public function testTranslateEditValidateFlagsDisallowedHtml(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('log');
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory->method('get')->willReturn($logger);
		$this->services(['logger.factory' => $factory]);
		$state = [
			'values' => [
				'textgroup' => 'default',
				'translations' => ['fr' => '<script>x</script>'],
			],
		];

		locale_translate_edit_form_validate([], $state);

		self::assertStringContainsString(
			'disallowed HTML',
			(string) form_set_error(null)['translations'],
		);
	}

	public function testTranslateEditSubmitUpdatesInsertsAndRemoves(): void
	{
		$existing = $this->createMock(TranslationString::class);
		$existing->method('setString')->willReturnSelf();
		$existing->method('getString')->willReturn('old');
		$existing->expects(self::once())->method('save');
		$created = $this->createMock(TranslationString::class);
		$created->expects(self::once())->method('save');

		$storage = $this->createMock(StringStorageInterface::class);
		$storage
			->method('findTranslation')
			->willReturnCallback(fn(array $c) => $c['language'] === 'de' ? null : $existing);
		$storage->method('createTranslation')->willReturn($created);
		$storage
			->expects(self::once())
			->method('deleteTranslations')
			->with(['lid' => 7, 'language' => 'es']);

		$messenger = $this->createMock(MessengerInterface::class);
		$messenger->expects(self::once())->method('addMessage');
		$messenger->method('all')->willReturn([]);
		$cache = $this->createMock(CacheBackendInterface::class);
		$cache->expects(self::once())->method('deleteAll');
		$values = [];
		$languageManager = $this->createMock(ConfigurableLanguageManagerInterface::class);
		$languageManager->method('getLanguages')->willReturn([]);
		$settings = $this->createMock(ImmutableConfig::class);
		$settings->method('get')->willReturn(false);
		$config = $this->createMock(ConfigFactoryInterface::class);
		$config->method('get')->willReturn($settings);
		$this->services([
			'config.factory' => $config,
			'Drupal\\locale\\LocaleJs' => new class {
				public function invalidate(?string $langcode = null): array
				{
					return [];
				}
			},
			'language_manager' => $languageManager,
			'entity_type.repository' => $this->entityTypeRepository('configurable_language'),
			'entity_type.manager' => $this->entityTypeManager([
				'configurable_language' => $this->storage([]),
			]),
			'locale.storage' => $storage,
			'messenger' => $messenger,
			'state' => $this->state($values),
			'cache.default' => $cache,
		]);
		$state = [
			'values' => [
				'lid' => 7,
				'translations' => ['fr' => 'Bonjour', 'de' => 'Hallo', 'es' => ''],
			],
		];

		locale_translate_edit_form_submit([], $state);

		self::assertSame('admin/config/regional/translate/translate', $state['redirect']);
	}

	public function testSeekQueryReadsTheSessionFilters(): void
	{
		$_SESSION['locale_translation_filter'] = ['string' => 'hello', 'group' => 'default'];

		self::assertSame(
			['string' => 'hello', 'group' => 'default'],
			_locale_translate_seek_query(),
		);
	}

	public function testFieldInvokeGetInstancesByNameAndDeleted(): void
	{
		$repository = $this->entityTypeRepository('field_config');
		$values = [];
		$this->services([
			'state' => $this->state($values),
			'entity_type.repository' => $repository,
			'entity_type.manager' => $this->entityTypeManager([
				'field_config' => $this->storage([
					'node.article.field_tags' => $this->createMock(FieldConfig::class),
				]),
			]),
		]);

		$named = _field_invoke_get_instances('node', 'article', [
			'deleted' => false,
			'field_name' => 'field_tags',
		]);
		self::assertCount(1, $named);
		self::assertInstanceOf(LegacyFieldInstance::class, $named[0]);

		$this->services([
			'state' => $this->state($values),
			'entity_type.repository' => $repository,
			'entity_type.manager' => $this->entityTypeManager([
				'field_config' => $this->storage([]),
			]),
		]);
		$deleted = _field_invoke_get_instances('node', 'article', ['deleted' => true]);
		self::assertSame([], $deleted);
		self::assertSame(CompatibilityRecord::CHANGED, CompatibilityRecord::all()[0]['outcome']);
	}

	public function testPrepareViewAttachesTermsAndDropsMissingOnes(): void
	{
		$term = $this->createMock(TermInterface::class);
		$this->services([
			'entity_type.manager' => $this->entityTypeManager([
				'taxonomy_term' => $this->storage([1 => $term]),
			]),
		]);
		$items = [10 => [['tid' => 1], ['tid' => 99], ['tid' => 'autocreate']]];

		taxonomy_field_formatter_prepare_view(
			'node',
			[10 => (object) []],
			[],
			[],
			'en',
			$items,
			[],
		);

		self::assertSame($term, $items[10][0]['taxonomy_term']->getEntity());
		self::assertSame(['tid' => 'autocreate'], $items[10][1]);
	}

	public function testTermViewUsesTheViewBuilderAndRefusesNonEntities(): void
	{
		$builder = $this->createMock(EntityViewBuilderInterface::class);
		$builder->method('view')->willReturn(['#theme' => 'taxonomy_term']);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getViewBuilder')->with('taxonomy_term')->willReturn($builder);
		$this->services(['entity_type.manager' => $manager]);

		$term = $this->createMock(TermInterface::class);
		self::assertSame(['#theme' => 'taxonomy_term'], taxonomy_term_view($term, 'full', 'en'));

		self::assertSame([], taxonomy_term_view('not a term'));
		self::assertSame(CompatibilityRecord::REFUSED, CompatibilityRecord::all()[1]['outcome']);
	}

	public function testPhpEvalIsLeftToTheModuleThatDeclaresIt(): void
	{
		self::assertFalse(function_exists('php_eval'));
	}
}

class LanguageSwitcherStub implements LanguageSwitcherInterface
{
	public function getLanguageSwitchLinks(Request $request, $type, Url $url)
	{
		return [];
	}
}

final class PlainNegotiationStub {}
