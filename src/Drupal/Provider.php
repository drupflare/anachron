<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\Core\Routing\RouteProvider;
use Drupal\Core\Template\Loader\FilesystemLoader;
use Drupal\file\Upload\FormFileUploader;
use Drupflare\Anachron\Drupal\Asset\RetrofitJsCollectionRenderer;
use Drupflare\Anachron\Drupal\Asset\RetrofitLibraryDiscovery;
use Drupflare\Anachron\Drupal\Breadcrumb\LegacyBreadcrumbBuilder;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSubscriber;
use Drupflare\Anachron\Drupal\Controller\RetrofitTitleResolver;
use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\FilesAutoloaderPass;
use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\IncludeHooksPass;
use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\MemoryCacheFactoryPass;
use Drupflare\Anachron\Drupal\Entity\EntityTypeManager;
use Drupflare\Anachron\Drupal\Entity\LegacyQueryFactory;
use Drupflare\Anachron\Drupal\EventSubscriber\HookExit;
use Drupflare\Anachron\Drupal\EventSubscriber\HookInit;
use Drupflare\Anachron\Drupal\EventSubscriber\HookStreamWrappers;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Extension\CompatibilityLog;
use Drupflare\Anachron\Drupal\Extension\DeliveredModules;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Drupflare\Anachron\Drupal\Extension\LegacyModuleInstaller;
use Drupflare\Anachron\Drupal\Extension\LegacyModuleExtensionList;
use Drupflare\Anachron\Drupal\Extension\LegacyInfoParser;
use Drupflare\Anachron\Drupal\Extension\LegacyUpdateHookRegistry;
use Drupflare\Anachron\Drupal\Field\FieldTypePluginManager;
use Drupflare\Anachron\Drupal\Field\FormatterPluginManager;
use Drupflare\Anachron\Drupal\Field\WidgetPluginManager;
use Drupflare\Anachron\Drupal\Filter\FilterPluginManager;
use Drupflare\Anachron\Drupal\Form\FormBuilder;
use Drupflare\Anachron\Drupal\Form\FormValidator;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Language\GlobalLanguageSetter;
use Drupflare\Anachron\Drupal\Menu\LocalActionManager;
use Drupflare\Anachron\Drupal\Menu\LocalTaskManager;
use Drupflare\Anachron\Drupal\Menu\MenuLinkManager;
use Drupflare\Anachron\Drupal\Migrate\ProcessPluginManager;
use Drupflare\Anachron\Drupal\ParamConverter\PageArgumentsConverter;
use Drupflare\Anachron\Drupal\Path\CurrentPathStack;
use Drupflare\Anachron\Drupal\Render\AttachmentResponseSubscriber;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use Drupflare\Anachron\Drupal\Render\LegacyRenderer;
use Drupflare\Anachron\Drupal\Render\RetrofitHtmlResponseAttachmentsProcessor;
use Drupflare\Anachron\Drupal\Routing\HookAdminPaths;
use Drupflare\Anachron\Drupal\Routing\HookMenuRegistry;
use Drupflare\Anachron\Drupal\Routing\HookMenuRoutes;
use Drupflare\Anachron\Drupal\Routing\ViewsUiRouteProvider;
use Drupflare\Anachron\Drupal\Template\RetrofitExtension;
use Drupflare\Anachron\Drupal\Theme\Registry;
use Drupflare\Anachron\Drupal\Translation\LegacyTranslationManager;
use Drupflare\Anachron\Drupal\User\GlobalUserSetter;
use Drupflare\Anachron\Drupal\User\HookPermissions;
use Drupflare\Anachron\Php\PhaseTrace;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Reference;

class Provider extends ServiceProviderBase
{
	public function register(ContainerBuilder $container)
	{
		$namespaces = $container->getParameter('container.namespaces');
		$namespaces['Drupflare\Anachron\Drupal'] = __DIR__;
		$container->setParameter('container.namespaces', $namespaces);
		$modules = DeliveredModules::prefer(
			$container->getParameter('container.modules'),
			$container->getParameter('app.root'),
		);
		$container->setParameter('container.modules', $modules);
		BuildModules::record($modules, $container->getParameter('app.root'));
		CompatibilityLog::listen();
		if (Switches::on(Switches::TRACE_PHASES)) {
			PhaseTrace::enable(static function (string $line): void {
				// error_log survives a rolled back request, the dblog row does not
				error_log("anachron-trace $line");
				if (\Drupal::hasContainer()) {
					\Drupal::logger('anachron')->notice($line);
				}
			});
		}

		$container
			->register(HookMenuRegistry::class)
			->addArgument(new Reference('module_handler'))
			->addArgument(new Reference('cache.data'));

		$container
			->register(HookMenuRoutes::class)
			->addArgument(new Reference('module_handler'))
			->setAutowired(true)
			->addTag('event_subscriber');

		$container
			->register(GlobalUserSetter::class)
			->addTag('event_subscriber')
			->addTag('drupflare.reset');

		$container
			->register(GlobalLanguageSetter::class)
			->addArgument(new Reference('language_manager'))
			->addArgument(new Reference('module_handler'))
			->addTag('event_subscriber')
			->addTag('drupflare.reset');

		$container->register(PageArgumentsConverter::class)->addTag('paramconverter');

		$container->setDefinition(
			LegacyInfoParser::class,
			(new ChildDefinition('info_parser'))
				->setClass(LegacyInfoParser::class)
				->setDecoratedService('info_parser'),
		);

		$container->setDefinition(
			LegacyAlterModuleHandler::class,
			(new ChildDefinition('module_handler'))
				->setClass(LegacyAlterModuleHandler::class)
				->setDecoratedService('module_handler'),
		);

		$container->setDefinition(
			LegacyModuleInstaller::class,
			(new ChildDefinition('module_installer'))
				->setClass(LegacyModuleInstaller::class)
				->setDecoratedService('module_installer'),
		);

		$container->setDefinition(
			LegacyUpdateHookRegistry::class,
			(new ChildDefinition('update.update_hook_registry'))
				->setClass(LegacyUpdateHookRegistry::class)
				->setDecoratedService('update.update_hook_registry'),
		);

		// drupal 11.5 added this service and code written for it asks by class name
		if (
			$container->hasDefinition('file.upload_handler') &&
			!$container->has(FormFileUploader::class)
		) {
			$container->register(FormFileUploader::class, FormFileUploader::class);
		}

		$container
			->register(LegacyQueryFactory::class, LegacyQueryFactory::class)
			->setDecoratedService('entity.query.sql')
			->addArgument(new Reference(LegacyQueryFactory::class . '.inner'));

		$container->setDefinition(
			MenuLinkManager::class,
			(new ChildDefinition('plugin.manager.menu.link'))->setDecoratedService(
				'plugin.manager.menu.link',
			),
		);

		$container->setDefinition(
			LocalActionManager::class,
			(new ChildDefinition('plugin.manager.menu.local_action'))->setDecoratedService(
				'plugin.manager.menu.local_action',
			),
		);

		$container->setDefinition(
			LocalTaskManager::class,
			(new ChildDefinition('plugin.manager.menu.local_task'))->setDecoratedService(
				'plugin.manager.menu.local_task',
			),
		);

		$container->setDefinition(
			Registry::class,
			(new ChildDefinition('theme.registry'))->setDecoratedService('theme.registry'),
		);

		$container->setDefinition(
			FilesystemLoader::class,
			(new ChildDefinition('twig.loader.filesystem'))
				->setDecoratedService('twig.loader.filesystem')
				->addMethodCall('addPath', [__DIR__ . '/../templates', 'retrofit']),
		);

		$container
			->register(RetrofitExtension::class)
			->addArgument(new Reference('theme.registry'))
			->addTag('twig.extension');

		if ($container->has('user.permissions')) {
			$container
				->register(HookPermissions::class)
				->setDecoratedService('user.permissions')
				->addArgument(new Reference(HookPermissions::class . '.inner'))
				->addArgument(new Reference('module_handler'));
		}

		$container
			->register(RetrofitHtmlResponseAttachmentsProcessor::class)
			->setDecoratedService('html_response.attachments_processor')
			->addArgument(new Reference(RetrofitHtmlResponseAttachmentsProcessor::class . '.inner'))
			->addArgument(new Reference('asset.js.collection_renderer'))
			->setAutowired(true);

		$container->setDefinition(
			LegacyRenderer::class,
			(new ChildDefinition('renderer'))->setDecoratedService('renderer'),
		);

		$container->register(AttachmentResponseSubscriber::class)->addTag('event_subscriber');

		$container->register(LegacyCacheCollector::class);
		$container
			->register(LegacyCacheSubscriber::class)
			->addArgument(new Reference(LegacyCacheCollector::class))
			->addTag('event_subscriber');

		$container
			->register(RetrofitLibraryDiscovery::class)
			->setDecoratedService('library.discovery')
			->setAutowired(true);

		$container
			->register(RetrofitJsCollectionRenderer::class)
			->setDecoratedService('asset.js.collection_renderer')
			->setAutowired(true);

		$container->setDefinition(
			FieldTypePluginManager::class,
			(new ChildDefinition('plugin.manager.field.field_type'))->setDecoratedService(
				'plugin.manager.field.field_type',
			),
		);

		foreach (
			[
				'plugin.manager.field.formatter' => FormatterPluginManager::class,
				'plugin.manager.field.widget' => WidgetPluginManager::class,
			]
			as $id => $class
		) {
			$container->setDefinition(
				$class,
				(new ChildDefinition($id))->setClass($class)->setDecoratedService($id),
			);
		}

		if ($container->has('plugin.manager.filter')) {
			$container->setDefinition(
				FilterPluginManager::class,
				(new ChildDefinition('plugin.manager.filter'))
					->setClass(FilterPluginManager::class)
					->setDecoratedService('plugin.manager.filter'),
			);
		}

		if ($container->has('plugin.manager.migrate.process')) {
			$container->setDefinition(
				ProcessPluginManager::class,
				(new ChildDefinition('plugin.manager.migrate.process'))
					->setClass(ProcessPluginManager::class)
					->setDecoratedService('plugin.manager.migrate.process'),
			);
		}

		$container
			->register(RetrofitTitleResolver::class)
			->setDecoratedService('title_resolver')
			->addArgument(new Reference(RetrofitTitleResolver::class . '.inner'))
			->addArgument(new Reference('request_stack'));

		$container->setDefinition(
			FormBuilder::class,
			(new ChildDefinition('form_builder'))->setDecoratedService('form_builder'),
		);

		$container->setDefinition(
			FormValidator::class,
			(new ChildDefinition('form_validator'))
				->setClass(FormValidator::class)
				->setDecoratedService('form_validator'),
		);

		$container->setDefinition(
			CurrentPathStack::class,
			(new ChildDefinition('path.current'))->setDecoratedService('path.current'),
		);

		$container->setDefinition(
			EntityTypeManager::class,
			(new ChildDefinition('entity_type.manager'))->setDecoratedService(
				'entity_type.manager',
			),
		);

		$container
			->register(HookExit::class)
			->addArgument(new Reference('module_handler'))
			->setAutowired(true)
			->addTag('event_subscriber');

		$container
			->register(HookInit::class)
			->addArgument(new Reference('module_handler'))
			->setAutowired(true)
			->addTag('event_subscriber');

		$container
			->register(HookStreamWrappers::class)
			->addArgument(new Reference('module_handler'))
			->addArgument(new Reference('stream_wrapper_manager'))
			->addTag('event_subscriber');

		$container->register(LegacyResponseHeaders::class)->addTag('event_subscriber');

		$container->register(LegacyPageState::class)->addTag('event_subscriber');

		$container
			->register(LegacyBreadcrumbBuilder::class)
			->addTag('breadcrumb_builder', ['priority' => 1000]);

		$container
			->register(HookAdminPaths::class)
			->addArgument(new Reference('state'))
			->setAutowired(true)
			->addTag('event_subscriber');

		$container->addCompilerPass(new FilesAutoloaderPass());
		$container->addCompilerPass(new MemoryCacheFactoryPass());
		$container->addCompilerPass(new IncludeHooksPass());
	}

	public function alter(ContainerBuilder $container)
	{
		if ($container->hasDefinition('string_translation')) {
			$container
				->getDefinition('string_translation')
				->setClass(LegacyTranslationManager::class);
		}
		// the kernel test proxy takes no constructor arguments, so it keeps its class.
		if (
			$container->hasDefinition('router.route_provider') &&
			$container->getDefinition('router.route_provider')->getClass() === RouteProvider::class
		) {
			$container
				->getDefinition('router.route_provider')
				->setClass(ViewsUiRouteProvider::class);
		}
		if ($container->hasDefinition('extension.list.module')) {
			$container
				->getDefinition('extension.list.module')
				->setClass(LegacyModuleExtensionList::class);
		}
	}
}
