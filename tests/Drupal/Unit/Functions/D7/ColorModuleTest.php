<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

spl_autoload_register(static function (string $class): void {
	foreach (['image', 'system', 'update', 'field', 'file'] as $module) {
		$prefix = 'Drupal\\' . $module . '\\';
		if (str_starts_with($class, $prefix)) {
			$path =
				dirname(__DIR__, 5) .
				'/vendor/drupal/core/modules/' .
				$module .
				'/src/' .
				str_replace('\\', '/', substr($class, strlen($prefix))) .
				'.php';
			if (is_file($path)) {
				require $path;
			}
			return;
		}
	}
});

use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ColorModuleTest extends TestCase
{
	private string $tempRoot = '';

	protected function tearDown(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	public function testColorUnpackSplitsShortAndLongHex(): void
	{
		$this->assertSame([255, 128, 0], _color_unpack('#ff8000'));
		$this->assertSame([255, 136, 0], _color_unpack('#f80'));
	}

	public function testColorUnpackNormalizesToUnitRange(): void
	{
		[$red, $green, $blue] = _color_unpack('#ff8000', true);
		$this->assertEqualsWithDelta(1.0, $red, 0.0001);
		$this->assertEqualsWithDelta(128 / 255, $green, 0.0001);
		$this->assertSame(0, $blue);
	}

	public function testColorGdPacksTheTruecolorIndex(): void
	{
		$this->assertSame(0xff8001, _color_gd(null, '#ff8001'));
	}

	public function testColorBlendTruncatesEachChannel(): void
	{
		$this->assertSame(0x7f7f7f, _color_blend(null, '#000000', '#ffffff', 0.5));
	}

	public function testColorHtmlAlterSwapsMatchingStylesheet(): void
	{
		$this->services([
			'theme.manager' => $this->themeManager('mytheme'),
			'state' => $this->state(['color_mytheme_stylesheets' => ['/color/css/style.css']]),
		]);
		$vars = [
			'css' => ['/themes/mytheme/css/style.css' => ['data' => 'x'], '/misc/other.css' => []],
		];
		_color_html_alter($vars);
		$this->assertSame(
			'/color/css/style.css',
			$vars['css']['/themes/mytheme/css/style.css']['data'],
		);
		$this->assertSame([], $vars['css']['/misc/other.css']);
	}

	public function testColorPageAlterKeepsLogoWhenThemeHasNoColorLogo(): void
	{
		$this->services([
			'theme.manager' => $this->themeManager('mytheme'),
			'state' => $this->state([]),
		]);
		$vars = ['logo' => '/themes/mytheme/logo.png'];
		_color_page_alter($vars);
		$this->assertSame('/themes/mytheme/logo.png', $vars['logo']);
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

	private function themeManager(string $name): object
	{
		$theme = $this->createMock(\Drupal\Core\Theme\ActiveTheme::class);
		$theme->method('getName')->willReturn($name);
		$manager = $this->createMock(\Drupal\Core\Theme\ThemeManagerInterface::class);
		$manager->method('getActiveTheme')->willReturn($theme);
		return $manager;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function state(array $values): object
	{
		$state = $this->createMock(\Drupal\Core\State\StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $key, mixed $default = null): mixed => $values[$key] ?? $default,
			);
		return $state;
	}
}
