<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

use Drupal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Asset\AssetQueryString;
use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Cron;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Render\ElementInfoManagerInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Template\Attribute;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Breadcrumb\LegacyBreadcrumbBuilder;
use Drupflare\Anachron\Drupal\Controller\PageCallbackController;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use Drupflare\Anachron\Php\CompatibilityRecord;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;

final class CommonTest extends TestCase
{
	private const ENTITY_TYPES = [
		FieldConfig::class => 'field_config',
		FieldStorageConfig::class => 'field_storage_config',
		EntityViewDisplay::class => 'entity_view_display',
		NodeType::class => 'node_type',
		Node::class => 'node',
		Vocabulary::class => 'taxonomy_vocabulary',
	];

	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	public static function setUpBeforeClass(): void
	{
		require_once dirname(__DIR__, 5) . '/vendor/drupal/core/includes/common.inc';
	}

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
		CompatibilityRecord::reset();
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
		Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testElementChildrenOfNullIsEmpty(): void
	{
		$elements = null;

		$this->assertSame([], element_children($elements));
	}

	public function testDrupalHtmlIdCleansAndKeepsIdsUnique(): void
	{
		$first = drupal_html_id('Foo Bar_baz');
		$this->assertSame('foo-bar-baz', $first);
		$this->assertNotSame($first, drupal_html_id('Foo Bar_baz'));
	}

	public function testFormatUsernameRunsTheUsernameAlter(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('getDisplayName')->willReturn('alice');
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->expects($this->once())
			->method('alter')
			->with('username', $this->anything(), $account);
		$this->useServices(['module_handler' => $handler]);

		$this->assertSame('alice', format_username($account));
	}

	public function testDrupalExplodeTagsKeepsQuotedCommas(): void
	{
		$this->assertSame(
			['foo', 'somecompany, llc', 'bar'],
			drupal_explode_tags('foo, "somecompany, llc", bar'),
		);
		$this->assertSame(['a', 'b'], drupal_explode_tags('a,,b,a'));
	}

	public function testDrupalExplodeTagsReadsANullAsAnEmptyString(): void
	{
		$this->assertSame([], drupal_explode_tags(null));
	}

	public function testDrupalParseUrlSplitsPathQueryAndFragment(): void
	{
		$parts = drupal_parse_url('node/1?a=b#c');
		$this->assertSame('node/1', $parts['path']);
		$this->assertSame(['a' => 'b'], $parts['query']);
		$this->assertSame('c', $parts['fragment']);
	}

	public function testDrupalParseDependencyReadsVersionOperators(): void
	{
		$this->assertSame(
			[
				'project' => 'drupal',
				'name' => 'views',
				'original_version' => ' (>=7.x-3.0)',
				'versions' => [['op' => '>=', 'version' => '3.0']],
			],
			drupal_parse_dependency('drupal:views (>=7.x-3.0)'),
		);
		$this->assertSame(
			[
				'name' => 'foo',
				'original_version' => ' (2.x)',
				'versions' => [
					['op' => '<', 'version' => '3.x'],
					['op' => '>=', 'version' => '2.x'],
				],
			],
			drupal_parse_dependency('foo (2.x)'),
		);
	}

	public function testDrupalAttributesReadsAnAttributeObject(): void
	{
		$attribute = new Attribute(['class' => ['a', 'b'], 'id' => 'x', 'hidden' => true]);

		$this->assertSame(' class="a b" id="x" hidden', drupal_attributes($attribute));
	}

	public function testDrupalAttributesTakesAnObjectThatPrintsAsAString(): void
	{
		$title = new class {
			public function __toString(): string
			{
				return 'a "title"';
			}
		};

		$this->assertSame(' title="a &quot;title&quot;"', drupal_attributes(['title' => $title]));
	}

	public function testLLinksATitleThatIsMarkupObjectAsItsString(): void
	{
		$title = new class {
			public function __toString(): string
			{
				return 'Edit view';
			}
		};

		$this->assertSame('<a href="/node/1">Edit view</a>', l($title, 'node/1'));
	}

	public function testCheckUrlStripsProtocolsAndEscapes(): void
	{
		$this->assertSame('alert(&quot;x&quot;)', check_url('javascript:alert("x")'));
		$this->assertSame(
			'http://example.com/?a=1&amp;b=2',
			check_url('http://example.com/?a=1&b=2'),
		);
	}

	public function testUrlIsExternalDetectsSchemesAndProtocolRelativeUrls(): void
	{
		$this->assertTrue(url_is_external('//example.com/x'));
		$this->assertTrue(url_is_external('http://example.com/x'));
		$this->assertFalse(url_is_external('node/1'));
		$this->assertFalse(url_is_external('node/1:2'));
	}

	public function testValidUrlChecksFormat(): void
	{
		$this->assertTrue(valid_url('http://example.com/path', true));
		$this->assertFalse(valid_url('not a url', true));
		$this->assertTrue(valid_url('node/1'));
	}

	public function testDrupalSetTimeLimitLeavesUnlimitedScriptsAlone(): void
	{
		$this->assertNull(drupal_set_time_limit(30));
	}

	public function testDrupalSystemListingKeysModulesByName(): void
	{
		$modules = $this->createMock(ExtensionList::class);
		$modules->method('getList')->willReturn([
			'node' => $this->extension('core/modules/node/node.info.yml', ['name' => 'Node']),
			'user' => $this->extension('core/modules/user/user.info.yml', ['name' => 'User']),
		]);
		$this->useServices(['extension.list.module' => $modules]);

		$listing = drupal_system_listing('/^node\.info$/', 'modules', 'name');

		$this->assertSame(['node'], array_keys($listing));
		$this->assertSame('core/modules/node/node.info.yml', $listing['node']->uri);
		$this->assertSame('node.info', $listing['node']->filename);
	}

	public function testDrupalAddHtmlHeadAndLinkReachTheResponseAttachments(): void
	{
		drupal_add_html_head(['#tag' => 'meta', '#attributes' => ['name' => 'x']], 'x-meta');
		drupal_add_html_head_link(['rel' => 'canonical', 'href' => '/a'], true);
		drupal_add_tabledrag('tbl', 'order', 'sibling', 'weight');

		$response = new HtmlResponse();
		$event = new ResponseEvent(
			$this->createMock(HttpKernelInterface::class),
			new Request(),
			HttpKernelInterface::MAIN_REQUEST,
			$response,
		);
		(new LegacyPageState())->onResponse($event);
		$attachments = $response->getAttachments();

		$this->assertSame(
			[
				[
					['#tag' => 'meta', '#attributes' => ['name' => 'x'], '#type' => 'html_tag'],
					'x-meta',
				],
			],
			$attachments['html_head'],
		);
		$this->assertSame(
			[[['rel' => 'canonical', 'href' => '/a'], true]],
			$attachments['html_head_link'],
		);
		$this->assertSame(
			[
				'target' => 'weight',
				'source' => 'weight',
				'relationship' => 'sibling',
				'action' => 'order',
				'hidden' => true,
				'limit' => 0,
			],
			$attachments['drupalSettings']['tableDrag']['tbl']['weight'][0],
		);
		$this->assertContains('core/drupal.tabledrag', $attachments['library']);
	}

	public function testDrupalAddFeedStoresTheFeedAndItsHeadLink(): void
	{
		drupal_add_feed('http://example.com/rss.xml', 'News');

		$this->assertArrayHasKey('http://example.com/rss.xml', drupal_add_feed());
		$this->assertStringContainsString(
			'feed-icon',
			drupal_add_feed()['http://example.com/rss.xml'],
		);
	}

	public function testDrupalSetBreadcrumbStoresTheTrailAndGetReturnsIt(): void
	{
		drupal_set_breadcrumb(['<a href="/node">Node</a>']);

		$this->assertSame(['<a href="/node">Node</a>'], drupal_get_breadcrumb());
	}

	public function testLegacyBreadcrumbBuilderAppliesOnlyWhenATrailIsSet(): void
	{
		$contexts = $this->createMock(CacheContextsManager::class);
		$contexts->method('assertValidTokens')->willReturn(true);
		$this->useServices(['cache_contexts_manager' => $contexts]);
		$builder = new LegacyBreadcrumbBuilder();
		$route = $this->createMock(RouteMatchInterface::class);

		$this->assertFalse($builder->applies($route));

		drupal_set_breadcrumb(['Home']);
		$this->assertTrue($builder->applies($route));
		$breadcrumb = $builder->build($route);
		$this->assertInstanceOf(Breadcrumb::class, $breadcrumb);
		$this->assertCount(1, $breadcrumb->getLinks());
		$this->assertContains('url.path', $breadcrumb->getCacheContexts());
	}

	public function testDrupalSetPageContentIsReturnedByThePageCallback(): void
	{
		drupal_set_page_content(['main' => ['#markup' => 'set']]);
		$route = new Route('/x', ['_menu_callback' => static fn() => 'callback text']);
		$routeMatch = $this->createMock(RouteMatchInterface::class);
		$routeMatch->method('getRouteObject')->willReturn($route);

		$page = (new PageCallbackController())->getPage($routeMatch, new Request());

		$this->assertSame(['main' => ['#markup' => 'set']], $page);
	}

	public function testATitleCallbackThatReturnsNothingGivesAnEmptyTitle(): void
	{
		$route = new Route('/x', ['_custom_title_callback' => static fn() => null]);
		$routeMatch = $this->createMock(RouteMatchInterface::class);
		$routeMatch->method('getRouteObject')->willReturn($route);

		$this->assertSame('', (new PageCallbackController())->getTitle($routeMatch));
	}

	public function testAPageCallbackThatReturnsNothingGivesAnEmptyRenderArray(): void
	{
		$route = new Route('/x', ['_menu_callback' => static fn() => null]);
		$routeMatch = $this->createMock(RouteMatchInterface::class);
		$routeMatch->method('getRouteObject')->willReturn($route);

		$page = (new PageCallbackController())->getPage($routeMatch, new Request());

		$this->assertSame([], $page);
	}

	public function testDrupalJsonOutputSetsContentTypeAndPrintsJson(): void
	{
		$this->expectOutputString('{"a":1}');

		drupal_json_output(['a' => 1]);

		$this->assertSame('application/json', drupal_get_http_header('Content-Type'));
	}

	public function testDrupalExitRunsTheExitHookWithItsDestinationBeforeExiting(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->expects($this->once())
			->method('invokeAll')
			->with('exit', ['node/1'])
			->willThrowException(new RuntimeException('exit hook ran'));
		$this->useServices(['module_handler' => $handler]);

		$this->expectExceptionMessage('exit hook ran');
		drupal_exit('node/1');
	}

	public function testDrupalPageFooterRunsTheExitHook(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->expects($this->once())->method('invokeAll')->with('exit')->willReturn([]);
		$this->useServices(['module_handler' => $handler, 'request_stack' => new RequestStack()]);

		drupal_page_footer();
	}

	public function testDrupalHttpRequestReturnsD7ResultShapeFromGuzzle(): void
	{
		$history = [];
		$stack = HandlerStack::create(
			new MockHandler([new Psr7Response(200, ['Content-Type' => 'text/plain'], 'hello')]),
		);
		$stack->push(Middleware::history($history));
		$this->useServices([
			'http_client' => new GuzzleClient(['handler' => $stack]),
			'state' => $this->stateWithDefaults(),
		]);

		$result = drupal_http_request('http://example.com/feed', [
			'method' => 'post',
			'data' => ['a' => 1],
		]);

		$this->assertSame(200, $result->code);
		$this->assertSame('OK', $result->status_message);
		$this->assertSame('hello', $result->data);
		$this->assertSame('text/plain', $result->headers['content-type']);
		$this->assertSame('HTTP/1.1', $result->protocol);
		$this->assertFalse(isset($result->error));
		$this->assertSame('POST', $history[0]['request']->getMethod());
		$this->assertSame('a=1', (string) $history[0]['request']->getBody());
	}

	public function testDrupalHttpRequestReportsConnectionFailureAsCodeMinusOne(): void
	{
		$stack = HandlerStack::create(
			new MockHandler([
				new ConnectException('boom', new Psr7Request('GET', 'http://example.com/')),
			]),
		);
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$state->expects($this->once())->method('set')->with('drupal_http_request_fails', true);
		$this->useServices([
			'http_client' => new GuzzleClient(['handler' => $stack]),
			'state' => $state,
		]);

		$result = drupal_http_request('http://example.com/');

		$this->assertSame(-1, $result->code);
		$this->assertSame('boom', $result->error);
	}

	public function testDrupalHttpRequestRejectsUnsupportedSchemes(): void
	{
		$this->useServices(['state' => $this->stateWithDefaults()]);

		$result = drupal_http_request('ftp://example.com/file');

		$this->assertSame(-1003, $result->code);
		$this->assertSame('invalid schema ftp', $result->error);
	}

	public function testElementInfoAddsTypeAndReturnsEmptyForUnknownTypes(): void
	{
		$manager = $this->createMock(ElementInfoManagerInterface::class);
		$manager->method('hasDefinition')->willReturnMap([['textfield', true], ['nope', false]]);
		$manager
			->method('getInfo')
			->with('textfield')
			->willReturn(['#input' => true]);
		$this->useServices(['plugin.manager.element_info' => $manager]);

		$this->assertSame(['#input' => true, '#type' => 'textfield'], element_info('textfield'));
		$this->assertSame([], element_info('nope'));
		$this->assertTrue(element_info_property('textfield', '#input'));
		$this->assertSame('x', element_info_property('textfield', '#missing', 'x'));
	}

	public function testElementChildAndVisibleChildren(): void
	{
		$this->assertFalse(element_child('#title'));
		$this->assertTrue(element_child('name'));
		$this->assertSame(
			['a'],
			element_get_visible_children([
				'a' => ['#type' => 'textfield'],
				'b' => ['#access' => false],
				'c' => ['#type' => 'hidden'],
				'#title' => 'x',
			]),
		);
	}

	public function testFloodFunctionsPassArgumentsToTheFloodService(): void
	{
		$flood = $this->createMock(FloodInterface::class);
		$flood
			->expects($this->once())
			->method('isAllowed')
			->with('login', 5, 3600, '1.2.3.4')
			->willReturn(true);
		$flood->expects($this->once())->method('register')->with('login', 60, '1.2.3.4');
		$this->useServices(['flood' => $flood]);

		$this->assertTrue(flood_is_allowed('login', 5, 3600, '1.2.3.4'));
		flood_register_event('login', 60, '1.2.3.4');
	}

	public function testDrupalAccessDeniedThrowsAccessDenied(): void
	{
		$this->expectException(AccessDeniedHttpException::class);
		drupal_access_denied();
	}

	public function testDrupalNotFoundThrowsNotFound(): void
	{
		$this->expectException(NotFoundHttpException::class);
		drupal_not_found();
	}

	public function testEntityPrepareViewRunsTheHooksOncePerEntity(): void
	{
		$entity = $this->createMock(ContentEntityInterface::class);
		$calls = [];
		$this->wire([], ['module_handler' => $this->recordingHandler($calls)]);

		entity_prepare_view('node', [4 => $entity], 'en');
		entity_prepare_view('node', [4 => $entity], 'en');

		$this->assertCount(1, $calls);
		$this->assertSame('entity_prepare_view', $calls[0][0]);
		$this->assertSame([[4 => $entity], 'node', 'en'], $calls[0][1]);
	}

	public function testEntityViewModePrepareAltersOnlyEntitiesNotPreparedYet(): void
	{
		$alters = 0;
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('alter')
			->willReturnCallback(static function (string $type, mixed &$data) use (&$alters): void {
				$alters++;
				$data = 'full';
			});
		$this->wire(
			[],
			[
				'module_handler' => $handler,
				'theme.manager' => $this->createMock(ThemeManagerInterface::class),
			],
		);
		$fresh = $this->createMock(ContentEntityInterface::class);
		$prepared = $this->createMock(ContentEntityInterface::class);
		anachron_d7_prepare_state($prepared, 'entity_view', true);

		$this->assertSame(
			['full' => [1 => $fresh]],
			entity_view_mode_prepare('node', [1 => $fresh], 'teaser', 'en'),
		);
		$this->assertSame(
			['teaser' => [2 => $prepared]],
			entity_view_mode_prepare('node', [2 => $prepared], 'teaser', 'en'),
		);
		$this->assertSame(1, $alters);
	}

	public function testEntityFormSubmitBuildEntityRunsTheBuildersBeforeTheFieldValues(): void
	{
		$entity = $this->createMock(FieldableEntityInterface::class);
		$entity->method('bundle')->willReturn('page');
		$entity->method('hasField')->willReturnMap([['title', true], ['extra', false]]);
		$state = $this->createMock(FormStateInterface::class);
		$state->method('getValues')->willReturn(['title' => 'Hi', 'extra' => 'x']);
		$order = [];
		$form = [
			'#entity_builders' => [
				static function () use (&$order): void {
					$order[] = 'builder';
				},
			],
		];
		$display = $this->createMock(EntityFormDisplayInterface::class);
		$display
			->method('extractFormValues')
			->willReturnCallback(static function () use (&$order): void {
				$order[] = 'fields';
			});
		$this->wire(
			[],
			[
				'entity_display.repository' => $this->formDisplayFor('page', $display),
				'module_handler' => $this->moduleHandler(),
			],
		);

		entity_form_submit_build_entity('node', $entity, $form, $state);

		$this->assertSame(['builder', 'fields'], $order);
		$entry = CompatibilityRecord::all()[0];
		$this->assertSame('entity_form_submit_build_entity()', $entry['shim']);
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function emailProvider(): array
	{
		return [
			'plain' => ['user@example.com', true],
			'no at sign' => ['user.example.com', false],
			'space' => ['user name@example.com', false],
		];
	}

	#[DataProvider('emailProvider')]
	public function testValidEmailAddress(string $mail, bool $valid): void
	{
		self::assertSame($valid, valid_email_address($mail));
	}

	public function testFormatXmlElementsEscapesValuesAndNestsChildren(): void
	{
		$xml = format_xml_elements([
			'title' => 'a<b',
			0 => ['key' => 'item', 'attributes' => ['id' => 'x'], 'value' => 'v'],
		]);
		self::assertSame(" <title>a&lt;b</title>\n <item id=\"x\">v</item>\n", $xml);
	}

	public function testArrayDiffAssocRecursiveReturnsChangedEntries(): void
	{
		$diff = drupal_array_diff_assoc_recursive(
			['a' => 1, 'b' => ['c' => 2, 'd' => 3], 'e' => 4],
			['a' => 1, 'b' => ['c' => 2, 'd' => 9], 'e' => '4'],
		);
		self::assertSame(['b' => ['d' => 3], 'e' => 4], $diff);
	}

	public function testDrupalCheckIncompatibilityReturnsOriginalVersionWhenFailing(): void
	{
		$requirement = [
			'original_version' => '>=2.0',
			'versions' => [['op' => '>=', 'version' => '2.0']],
		];
		self::assertSame('>=2.0', drupal_check_incompatibility($requirement, '1.9'));
		self::assertNull(drupal_check_incompatibility($requirement, '2.1'));
	}

	public function testDrupalGetFeedsJoinsRegisteredFeeds(): void
	{
		LegacyPageState::reset();
		LegacyPageState::addFeed('https://example.test/feed.xml', '<a>feed</a>');
		LegacyPageState::addFeed('https://example.test/two.xml', '<a>two</a>');
		self::assertSame('<a>feed</a>|<a>two</a>', drupal_get_feeds('|'));
	}

	public function testDrupalProcessAttachedDispatchesCallbacks(): void
	{
		$sink = __NAMESPACE__ . '\common_test_anachron_test_attach_sink';
		$elements = ['#attached' => [$sink => [['first', 'second']]]];
		$GLOBALS['anachron_attach_calls'] = [];
		self::assertTrue(drupal_process_attached($elements));
		self::assertSame([['first', 'second']], $GLOBALS['anachron_attach_calls']);
	}

	public function testDrupalGetJsWritesOnlyItemsInScope(): void
	{
		self::assertSame('', drupal_get_js());
		$items = [
			['type' => 'file', 'data' => 'misc/a.js', 'scope' => 'header'],
			['type' => 'file', 'data' => 'b.js', 'scope' => 'footer'],
		];
		self::assertSame(
			"<script src=\"misc/a.js\"></script>\n",
			drupal_get_js('header', $items, true),
		);
	}

	public function testDrupalGetCssWritesStylesheetLinks(): void
	{
		self::assertSame('', drupal_get_css());
		$items = [['type' => 'file', 'data' => 'a.css', 'media' => 'all']];
		self::assertSame(
			"<link rel=\"stylesheet\" href=\"a.css\" media=\"all\" />\n",
			drupal_get_css($items, true),
		);
	}

	public function testDrupalRenderOfAKeyThatDoesNotExistIsEmpty(): void
	{
		$form = [];

		self::assertSame('', drupal_render($form['missing']));
	}

	public function testDrupalRenderCidCreateJoinsKeys(): void
	{
		self::assertSame(
			'node:5:teaser',
			drupal_render_cid_create(['#cache' => ['keys' => ['node', '5', 'teaser']]]),
		);
		self::assertSame('custom', drupal_render_cid_create(['#cache' => ['cid' => 'custom']]));
		self::assertFalse(drupal_render_cid_create([]));
	}

	public function testDrupalRenderCacheSetSkipsNonReadRequests(): void
	{
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$markup = '<p>x</p>';
		self::assertFalse(drupal_render_cache_set($markup, ['#cache' => ['keys' => ['a']]]));
	}

	public function testElementSetAttributesCopiesPropertiesWithoutOverwriting(): void
	{
		$element = ['#size' => 10, '#maxlength' => 20, '#attributes' => ['size' => 'keep']];
		element_set_attributes($element, ['#size' => 'size', 'maxlength']);

		$this->assertSame(['size' => 'keep', 'maxlength' => 20], $element['#attributes']);
	}

	public function testDrupalGetPrivateKeyReadsTheKeyService(): void
	{
		$privateKey = $this->createMock(PrivateKey::class);
		$privateKey->method('get')->willReturn('private-key-value');
		$this->useServicesKeyed(['private_key' => $privateKey]);

		$this->assertSame('private-key-value', drupal_get_private_key());
	}

	public function testFlushCssJsResetsTheQueryString(): void
	{
		$asset = $this->createMock(AssetQueryString::class);
		$asset->expects($this->once())->method('reset');
		$this->useServicesKeyed(['asset.query_string' => $asset]);

		_drupal_flush_css_js();
	}

	public function testClearCssCacheDeletesOnlyStaleFiles(): void
	{
		$stale = tempnam(sys_get_temp_dir(), 'tailb');
		touch($stale, time() - 3000000);
		$fresh = tempnam(sys_get_temp_dir(), 'tailb');

		$fileSystem = $this->createMock(FileSystemInterface::class);
		$fileSystem->method('scanDirectory')->willReturn([$stale => [], $fresh => []]);
		$fileSystem->expects($this->once())->method('delete')->with($stale);
		$this->useServicesKeyed([
			'file_system' => $fileSystem,
			'datetime.time' => $this->time(),
			'state' => $this->createMock(StateInterface::class),
		]);

		drupal_clear_css_cache();

		unlink($fresh);
	}

	public function testClearJsCacheDeletesOnlyStaleFiles(): void
	{
		$stale = tempnam(sys_get_temp_dir(), 'tailb');
		touch($stale, time() - 3000000);
		$fileSystem = $this->createMock(FileSystemInterface::class);
		$fileSystem->method('scanDirectory')->willReturn([$stale => []]);
		$fileSystem->expects($this->once())->method('delete')->with($stale);
		$this->useServicesKeyed([
			'file_system' => $fileSystem,
			'datetime.time' => $this->time(),
			'state' => $this->createMock(StateInterface::class),
		]);

		drupal_clear_js_cache();
	}

	public function testDrupalImplodeTagsQuotesTagsWithCommasAndQuotes(): void
	{
		$this->assertSame(
			'plain, "a, b", "say ""hi"""',
			drupal_implode_tags(['plain', 'a, b', 'say "hi"']),
		);
	}

	public function testSchemaInitializeSetsModuleAndNameAndDropsDescriptions(): void
	{
		$schema = [
			'tail_b' => [
				'description' => 'x',
				'fields' => ['id' => ['type' => 'int', 'description' => 'y']],
			],
		];
		_drupal_schema_initialize($schema, 'tail_b_module');

		$this->assertSame(
			[
				'fields' => ['id' => ['type' => 'int']],
				'module' => 'tail_b_module',
				'name' => 'tail_b',
			],
			$schema['tail_b'],
		);
	}

	public function testDrupalCronRunReturnsTheCronResult(): void
	{
		$cron = $this->createMock(Cron::class);
		$cron->method('run')->willReturn(true);
		$this->useServicesKeyed(['cron' => $cron]);

		$this->assertTrue(drupal_cron_run());
	}

	public function testDeliverHtmlPageEndsTheRequestForANotFoundStatus(): void
	{
		$language = $this->createMock(LanguageInterface::class);
		$language->method('getId')->willReturn('en');
		$languageManager = $this->createMock(LanguageManagerInterface::class);
		$languageManager->method('getCurrentLanguage')->willReturn($language);
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$this->useServicesKeyed(['language_manager' => $languageManager, 'state' => $state]);

		$this->expectException(NotFoundHttpException::class);
		drupal_deliver_html_page(MENU_NOT_FOUND);
	}

	public function testArchiverGetExtensionsDelegatesToTheManager(): void
	{
		$manager = $this->createMock(\Drupal\Core\Archiver\ArchiverManager::class);
		$manager->method('getExtensions')->willReturn('tar gz bz2 zip');
		$this->services(['plugin.manager.archiver' => $manager]);
		$this->assertSame('tar gz bz2 zip', archiver_get_extensions());
	}

	public function testArchiverGetArchiverRejectsRemotePaths(): void
	{
		$fileSystem = $this->createMock(\Drupal\Core\File\FileSystemInterface::class);
		$fileSystem->method('realpath')->willReturn(false);
		$this->services(['file_system' => $fileSystem]);
		$this->expectException(\Exception::class);
		archiver_get_archiver('remote://x.zip');
	}

	public function testXssAttributesDropsStyleAndEventHandlers(): void
	{
		$this->assertSame(
			['href="/a"', 'class="c"'],
			_filter_xss_attributes('href="/a" onclick="x()" style="a:b" class="c"'),
		);
	}

	public function testDrupalUninstallSchemaWithoutTablesDropsNothing(): void
	{
		$handler = new class {
			public function loadInclude($module, $type)
			{
				return true;
			}

			public function invoke($module, $hook)
			{
				return null;
			}
		};
		$this->container(['module_handler' => $handler]);
		self::assertNull(drupal_uninstall_schema('anachron_no_such_module'));
	}

	public function testDrupalDeliverPageCallsTheDeliveryCallback(): void
	{
		$alter = new class {
			public function alter(...$args) {}

			public function hasActiveTheme(): bool
			{
				return true;
			}
		};
		$this->container(['module_handler' => $alter, 'theme.manager' => $alter]);
		$GLOBALS['anachron_delivered'] = null;
		drupal_deliver_page('page body', __NAMESPACE__ . '\common_test_anachron_test_deliver_sink');
		self::assertSame('page body', $GLOBALS['anachron_delivered']);
	}

	public function testHttpProxyIsSkippedOnlyForTheExceptionHosts(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $key, mixed $default = null): mixed => $key === 'proxy_exceptions'
					? ['intranet.example']
					: $default,
			);
		$this->useServices(['state' => $state]);
		$this->assertFalse(_drupal_http_use_proxy('Intranet.example'));
		$this->assertTrue(_drupal_http_use_proxy('example.com'));
	}

	public function testDangerousProtocolsAreRemovedAndAllowedOnesKept(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$this->useServices(['state' => $state]);
		$this->assertSame('alert(1)', drupal_strip_dangerous_protocols('javascript:alert(1)'));
		$this->assertSame(
			'https://example.com/',
			drupal_strip_dangerous_protocols('https://example.com/'),
		);
	}

	public function testPageSetCacheRecordsARefusalAndReturnsNull(): void
	{
		$this->assertNull(drupal_page_set_cache());
		$entries = CompatibilityRecord::all();
		$this->assertSame('drupal_page_set_cache()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	public function testElementSortOrdersByWeightAndAnElementWithoutOneWeighsZero(): void
	{
		$elements = ['b' => ['#weight' => 2], 'none' => [], 'a' => ['#weight' => -1]];

		uasort($elements, 'element_sort');

		$this->assertSame(['a', 'none', 'b'], array_keys($elements));
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesKeyed(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function time(): TimeInterface
	{
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn((float) time());
		return $time;
	}

	private function stateWithDefaults(): StateInterface
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		return $state;
	}

	/**
	 * @param array<string, mixed> $info
	 */
	private function extension(string $pathname, array $info): Extension
	{
		$extension = (new ReflectionClass(Extension::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty(Extension::class, 'pathname'))->setValue($extension, $pathname);
		$extension->info = $info;
		return $extension;
	}

	/**
	 * @param array<string, object> $storages
	 * @param array<string, object> $services
	 * @param array<string, EntityTypeInterface> $definitions
	 */
	private function wire(
		array $storages = [],
		array $services = [],
		array $definitions = [],
	): EntityTypeManagerInterface&MockObject {
		$types = $this->createMock(EntityTypeManagerInterface::class);
		$types
			->method('getStorage')
			->willReturnCallback(
				fn(string $id): EntityStorageInterface => $storages[$id] ??
					$this->createMock(EntityStorageInterface::class),
			);
		$types
			->method('getDefinition')
			->willReturnCallback(fn(string $id) => $definitions[$id] ?? null);
		$types
			->method('hasDefinition')
			->willReturnCallback(fn(string $id) => isset($definitions[$id]));
		$types->method('getDefinitions')->willReturn($definitions);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(fn(string $class) => self::ENTITY_TYPES[$class]);
		$services += [
			'entity_field.manager' => $this->createMock(EntityFieldManagerInterface::class),
			'entity_type.bundle.info' => $this->createMock(EntityTypeBundleInfoInterface::class),
		];
		$container = new Container();
		$container->set('entity_type.manager', $types);
		$container->set('entity_type.repository', $repository);
		foreach ($services as $id => $service) {
			$container->set($id, $service);
		}
		\Drupal::setContainer($container);
		return $types;
	}

	private function moduleHandler(): ModuleHandlerInterface
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		return $handler;
	}

	private function recordingHandler(array &$calls): ModuleHandlerInterface&MockObject
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAll')
			->willReturnCallback(static function (string $hook, array $args) use (&$calls): array {
				$calls[] = [$hook, array_values($args)];
				return [];
			});
		return $handler;
	}

	private function formDisplayFor(
		string $bundle,
		EntityFormDisplayInterface $display,
	): EntityDisplayRepositoryInterface&MockObject {
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getFormDisplay')->with('node', $bundle)->willReturn($display);
		return $repository;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['string_translation'] ??= $this->translation();
		$services['entity_type.repository'] ??= $this->entityTypeRepository();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => isset($services[$id]));
		$container
			->method('get')
			->willReturnCallback(
				static fn(string $id): object => $services[$id] ??
					throw new \LogicException('No service ' . $id),
			);
		\Drupal::setContainer($container);
	}

	private function entityTypeRepository(): EntityTypeRepositoryInterface
	{
		$types = [
			'Drupal\image\Entity\ImageStyle' => 'image_style',
			'Drupal\field\Entity\FieldStorageConfig' => 'field_storage_config',
			'Drupflare\Anachron\Drupal\Entity\Role' => 'user_role',
			'Drupal\file\Entity\File' => 'file',
		];
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(static fn(string $class): string => $types[$class] ?? 'node');
		return $repository;
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString(),
			);
		return $translation;
	}
}

if (!function_exists('common_test_anachron_test_attach_sink')) {
	/**
	 * Records calls made by drupal_process_attached() in the test.
	 */
	function common_test_anachron_test_attach_sink(...$args): void
	{
		$GLOBALS['anachron_attach_calls'][] = $args;
	}
}

if (!function_exists('common_test_anachron_test_deliver_sink')) {
	/**
	 * Records the page passed to the delivery callback.
	 */
	function common_test_anachron_test_deliver_sink($page): void
	{
		$GLOBALS['anachron_delivered'] = $page;
	}
}
