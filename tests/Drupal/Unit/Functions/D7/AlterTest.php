<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Extension\ModuleHandlerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class AlterTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	private function theme(bool $active): object
	{
		return new class ($active) {
			public int $alters = 0;

			public function __construct(private readonly bool $active) {}

			public function alter(mixed ...$args): void
			{
				$this->alters++;
			}

			public function hasActiveTheme(): bool
			{
				return $this->active;
			}
		};
	}

	/**
	 * @return array{0: object, 1: int}
	 */
	private function alterWith(bool $themeActive): array
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->expects($this->once())->method('alter');
		$theme = $this->theme($themeActive);
		$container = new ContainerBuilder();
		$container->set('module_handler', $handler);
		$container->set('theme.manager', $theme);
		\Drupal::setContainer($container);

		$data = ['x' => 1];
		drupal_alter('ctools_plugin_pre', $data);

		return [$theme, $theme->alters];
	}

	public function testTheModuleAltersRunAndTheThemeAltersRunOnceAThemeIsActive(): void
	{
		[, $alters] = $this->alterWith(true);

		self::assertSame(1, $alters);
	}

	public function testNoThemeAlterRunsBeforeAThemeIsActive(): void
	{
		[, $alters] = $this->alterWith(false);

		self::assertSame(0, $alters);
	}
}
