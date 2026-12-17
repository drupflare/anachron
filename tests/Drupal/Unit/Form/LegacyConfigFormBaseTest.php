<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Form;

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupflare\Anachron\Drupal\Form\LegacyConfigFormBase;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class LegacyConfigFormBaseTest extends TestCase
{
	protected function tearDown(): void
	{
		Drupal::unsetContainer();
	}

	private function form(mixed ...$args): LegacyConfigFormBase
	{
		return new class (...$args) extends LegacyConfigFormBase {
			public function getFormId(): string
			{
				return 'test';
			}

			public function buildForm(array $form, FormStateInterface $form_state): array
			{
				return $form;
			}

			protected function getEditableConfigNames(): array
			{
				return [];
			}
		};
	}

	private function typedProperty(ConfigFormBase $form): mixed
	{
		return (new ReflectionProperty(ConfigFormBase::class, 'typedConfigManager'))->getValue(
			$form,
		);
	}

	public function testAFormThatNamesNoEditableConfigHasNone(): void
	{
		$form = new class (
			$this->createMock(ConfigFactoryInterface::class),
			$this->createMock(TypedConfigManagerInterface::class),
		) extends LegacyConfigFormBase {
			public function getFormId(): string
			{
				return 'bare';
			}

			public function buildForm(array $form, FormStateInterface $form_state): array
			{
				return $form;
			}

			public function names(): array
			{
				return $this->getEditableConfigNames();
			}
		};
		$overridden = new class (
			$this->createMock(ConfigFactoryInterface::class),
			$this->createMock(TypedConfigManagerInterface::class),
		) extends LegacyConfigFormBase {
			public function getFormId(): string
			{
				return 'overridden';
			}

			public function buildForm(array $form, FormStateInterface $form_state): array
			{
				return $form;
			}

			public function getEditableConfigNames()
			{
				return ['x.settings'];
			}
		};
		$this->assertSame(['x.settings'], $overridden->getEditableConfigNames());

		$this->assertSame([], $form->names());
	}

	public function testOneArgumentTakesTypedConfigFromContainer(): void
	{
		$typed = $this->createMock(TypedConfigManagerInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with('config.typed')->willReturn($typed);
		Drupal::setContainer($container);

		$form = $this->form($this->createMock(ConfigFactoryInterface::class));

		$this->assertSame($typed, $this->typedProperty($form));
	}

	public function testTwoArgumentsUseTheGivenTypedConfig(): void
	{
		$given = $this->createMock(TypedConfigManagerInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		Drupal::setContainer($container);

		$form = $this->form($this->createMock(ConfigFactoryInterface::class), $given);

		$this->assertSame($given, $this->typedProperty($form));
	}
}
