<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

require_once __DIR__ . '/../../../../src/Drupal/functions/d8-alpha.php';

final class D8AlphaTest extends TestCase
{
	protected function tearDown(): void
	{
		Drupal::unsetContainer();
	}

	public function testSystemConfigFormReturnsTheSettingsFormWithItsSaveButton(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(fn($markup) => $markup->getUntranslatedString());
		$this->useServices([
			'string_translation' => $translation,
			'request_stack' => new RequestStack(),
		]);

		$formState = new ArrayAccessFormState();
		$form = system_config_form(['site_name' => ['#type' => 'textfield']], $formState);

		self::assertSame('submit', $form['actions']['submit']['#type']);
		self::assertContains('system_settings_form_submit', $form['#submit']);
		self::assertSame('system_settings_form', $form['#theme']);
	}

	public function testEntityGetBundlesAsksTheBundleInfoServiceForOneTypeOrAll(): void
	{
		$info = $this->createMock(EntityTypeBundleInfoInterface::class);
		$info
			->method('getBundleInfo')
			->with('node')
			->willReturn(['page' => ['label' => 'Page']]);
		$info
			->method('getAllBundleInfo')
			->willReturn(['node' => ['page' => ['label' => 'Page']], 'user' => ['user' => []]]);
		$this->useServices(['entity_type.bundle.info' => $info]);

		self::assertSame(['page' => ['label' => 'Page']], entity_get_bundles('node'));
		self::assertSame(['node', 'user'], array_keys(entity_get_bundles()));
	}

	public function testEntityDisplaysComeFromTheDisplayRepository(): void
	{
		$view = $this->createMock(EntityViewDisplayInterface::class);
		$form = $this->createMock(EntityFormDisplayInterface::class);
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getViewDisplay')->with('node', 'page', 'teaser')->willReturn($view);
		$repository->method('getFormDisplay')->with('node', 'page', 'default')->willReturn($form);
		$this->useServices(['entity_display.repository' => $repository]);

		self::assertSame($view, entity_get_display('node', 'page', 'teaser'));
		self::assertSame($form, entity_get_form_display('node', 'page', 'default'));
	}

	public function testEntityDeleteMultipleLoadsTheIdsAndDeletesThem(): void
	{
		$entities = [1 => new stdClass(), 2 => new stdClass()];
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->expects(self::once())
			->method('loadMultiple')
			->with([1, 2])
			->willReturn($entities);
		$storage->expects(self::once())->method('delete')->with($entities);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with('node')->willReturn($storage);
		$this->useServices(['entity_type.manager' => $manager]);

		legacy_entity_delete_multiple('node', [1, 2]);
		// the drupal 7 entity module declares this name, so anachron must leave it free
		self::assertFalse(function_exists('entity_delete_multiple'));
	}

	public function testCacheReturnsTheBackendOfTheBin(): void
	{
		$backend = $this->createMock(CacheBackendInterface::class);
		$this->useServices(['cache.menu' => $backend]);

		self::assertSame($backend, cache('menu'));
	}

	public function testConfigReturnsTheEditableObjectForTheName(): void
	{
		$config = $this->createMock(Config::class);
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory
			->expects($this->once())
			->method('getEditable')
			->with('nivo_slider.settings')
			->willReturn($config);
		$this->useServices(['config.factory' => $factory]);

		self::assertSame($config, config('nivo_slider.settings'));
	}

	public function testConfigStorageNamesWithPrefixListsTheStoragePrefix(): void
	{
		$storage = $this->createMock(StorageInterface::class);
		$storage
			->expects($this->once())
			->method('listAll')
			->with('breakpoints.')
			->willReturn(['breakpoints.theme.olivero']);
		$this->useServices(['config.storage' => $storage]);

		self::assertSame(
			['breakpoints.theme.olivero'],
			config_get_storage_names_with_prefix('breakpoints.'),
		);
	}

	public function testConfigStorageNamesWithoutAPrefixListsEverything(): void
	{
		$storage = $this->createMock(StorageInterface::class);
		$storage
			->expects($this->once())
			->method('listAll')
			->with('')
			->willReturn(['system.site']);
		$this->useServices(['config.storage' => $storage]);

		self::assertSame(['system.site'], config_get_storage_names_with_prefix());
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}
}
