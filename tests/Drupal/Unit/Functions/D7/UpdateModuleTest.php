<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\State\StateInterface;

final class UpdateModuleTest extends TestCase
{
	private string $tempRoot = '';

	protected function setUp(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$this->tearDownCore();
		$this->tearDownTailFile();
	}

	public function testThemeUpdateReportRendersTheProjectRows(): void
	{
		$state = $this->stateWithDefaults();
		$date = $this->createMock(DateFormatterInterface::class);
		$date->method('format')->willReturn('Dec 3');
		$this->useServices([
			'string_translation' => $this->createStringTranslation(),
			'state' => $state,
			'date.formatter' => $date,
		]);

		$html = theme_update_report([
			'data' => [
				[
					'title' => 'Anachron',
					'existing_version' => '0.1',
					'latest_version' => '0.2',
					'status' => 'Update',
				],
			],
		]);

		$this->assertStringContainsString(
			'<td>Anachron</td><td>0.1</td><td>0.2</td><td>Update</td>',
			$html,
		);
	}

	public function testUpdateStatusReturnsTheControllerRenderArray(): void
	{
		$controller = $this->createMock(\Drupal\update\Controller\UpdateController::class);
		$controller->method('updateStatus')->willReturn(['#theme' => 'update_report']);
		$resolver = $this->createMock(
			\Drupal\Core\DependencyInjection\ClassResolverInterface::class,
		);
		$resolver->method('getInstanceFromDefinition')->willReturn($controller);
		$this->services(['class_resolver' => $resolver]);
		$this->assertSame(['#theme' => 'update_report'], update_status());
	}

	public function testUpdateManagerBatchFinishedReportsAFatalError(): void
	{
		$messenger = $this->createMock(\Drupal\Core\Messenger\MessengerInterface::class);
		$messenger
			->expects($this->once())
			->method('addMessage')
			->with($this->anything(), 'error', true);
		$messenger->method('all')->willReturn([]);
		$this->services(['messenger' => $messenger]);
		update_manager_download_batch_finished(false, []);
	}

	protected function tearDownCore(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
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

	private function createStringTranslation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(fn($markup) => $markup->getUntranslatedString());
		return $translation;
	}

	private function stateWithDefaults(): StateInterface
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		return $state;
	}

	protected function tearDownTailFile(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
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
		return $translation;
	}
}
