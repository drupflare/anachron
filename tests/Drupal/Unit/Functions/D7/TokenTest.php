<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Utility\Token;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

require_once __DIR__ . '/../../../../../src/Drupal/constants/bootstrap.php';
// The unit bootstrap does not map the filter module's namespace.
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/FilterFormatInterface.php';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/Entity/FilterFormat.php';
// Global functions, because hooks are called by name.
require_once __DIR__ . '/fixtures/hooks.php';

final class TokenTest extends TestCase
{
	public function testTokenGenerateForwardsToCoreService(): void
	{
		$token = $this->createMock(Token::class);
		$token
			->expects($this->once())
			->method('generate')
			->with('node', ['title' => '[node:title]'], ['node' => 'n'], ['clear' => true])
			->willReturn(['[node:title]' => 'Hello']);
		$this->container(['token' => $token]);

		self::assertSame(
			['[node:title]' => 'Hello'],
			token_generate('node', ['title' => '[node:title]'], ['node' => 'n'], ['clear' => true]),
		);
	}

	public function testTokenReplaceClearsUnknownTokens(): void
	{
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('invokeAll')->willReturn([]);
		$token = new Token(
			$moduleHandler,
			$this->createMock(CacheBackendInterface::class),
			$this->createMock(LanguageManagerInterface::class),
			$this->createMock(CacheTagsInvalidatorInterface::class),
			$this->createMock(RendererInterface::class),
		);
		$this->container(['token' => $token]);

		self::assertSame('Hi ', token_replace('Hi [node:title]', [], ['clear' => true]));
		self::assertSame('Hi [node:title]', token_replace('Hi [node:title]'));
	}

	public function testTokenReplaceHandsACallbackStringsAndEscapesTheResult(): void
	{
		$this->container(['token' => $this->tokenReturning('A & B')]);
		$seen = [];
		$callback = function (array &$replacements) use (&$seen): void {
			$seen = $replacements;
			$replacements['[node:title]'] = strtolower($replacements['[node:title]']);
		};

		$result = token_replace('[node:title]', [], ['callback' => $callback]);

		self::assertSame(['[node:title]' => 'A &amp; B'], $seen);
		self::assertSame('a &amp; b', $result);
	}

	public function testTokenReplaceWithSanitizeFalseLeavesValuesRaw(): void
	{
		$this->container(['token' => $this->tokenReturning('A & B')]);
		$seen = [];
		$callback = function (array &$replacements) use (&$seen): void {
			$seen = $replacements;
		};

		$result = token_replace('[node:title]', [], ['sanitize' => false, 'callback' => $callback]);

		self::assertSame(['[node:title]' => 'A & B'], $seen);
		self::assertSame('A & B', $result);
	}

	public function testTokenReplaceStopsPassingSanitizeToTheHooks(): void
	{
		$options = null;
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAll')
			->willReturnCallback(function (string $hook, array $args) use (&$options): array {
				$options = $args[3] ?? null;
				return [];
			});
		$this->container(['token' => $this->realToken($moduleHandler)]);

		token_replace('[node:title]', [], ['sanitize' => true, 'clear' => true]);

		self::assertSame(['clear' => true], $options);
	}

	public function testTokenScanAndFindWithPrefix(): void
	{
		$token = $this->createMock(Token::class);
		$token
			->method('scan')
			->with('[node:author:name] [node:title]')
			->willReturn([
				'node' => ['author:name' => '[node:author:name]', 'title' => '[node:title]'],
			]);
		$token->method('findWithPrefix')->willReturnCallback(
			fn(array $tokens, string $prefix, string $delimiter) => [
				'name' => '[node:author:name]',
			],
		);
		$this->container(['token' => $token]);

		self::assertSame(
			['node' => ['author:name' => '[node:author:name]', 'title' => '[node:title]']],
			token_scan('[node:author:name] [node:title]'),
		);
		self::assertSame(
			['name' => '[node:author:name]'],
			token_find_with_prefix(['author:name' => '[node:author:name]'], 'author'),
		);
	}

	public function testTokenInfoReturnsServiceInfo(): void
	{
		$token = $this->createMock(Token::class);
		$token->method('getInfo')->willReturn(['types' => ['node' => ['name' => 'Nodes']]]);
		$this->container(['token' => $token]);

		self::assertSame(['types' => ['node' => ['name' => 'Nodes']]], token_info());
	}

	private function tokenReturning(string $value): Token
	{
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAll')
			->willReturnCallback(
				fn(string $hook): array => $hook === 'tokens' ? ['[node:title]' => $value] : [],
			);
		return $this->realToken($moduleHandler);
	}

	private function realToken(ModuleHandlerInterface $moduleHandler): Token
	{
		return new Token(
			$moduleHandler,
			$this->createMock(CacheBackendInterface::class),
			$this->createMock(LanguageManagerInterface::class),
			$this->createMock(CacheTagsInvalidatorInterface::class),
			$this->createMock(RendererInterface::class),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			fn(string $class) => match ($class) {
				Role::class => 'user_role',
				FilterFormat::class => 'filter_format',
				default => 'user',
			},
		);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$services += [
			'entity_type.repository' => $repository,
			'module_handler' => $moduleHandler,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}
}
