<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyServiceRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyServiceRewriterTest extends TestCase
{
	public function testTheMenuTokenOverrideTakesCallableResolver(): void
	{
		$code = <<<'PHP'
		<?php
		$definition = $container->getDefinition('menu.link_tree');
		$definition->setArguments([new Reference('menu.active_trail'), new Reference('controller_resolver')]);
		PHP;
		$expected = <<<'PHP'
		<?php
		$definition = $container->getDefinition('menu.link_tree');
		$definition->setArguments([new Reference('menu.active_trail'), new Reference('callable_resolver')]);
		PHP;
		$refused = [];
		$out = (new LegacyServiceRewriter())->rewritePhp($code, $refused);
		self::assertSame($expected, $out);
		self::assertSame([], $refused);
		$this->assertLints($out);
	}

	public function testDoubleQuotedIdsAndALeadingBackslashAreMatched(): void
	{
		$code = <<<'PHP'
		<?php
		$d = $c->getDefinition("menu.link_tree");
		$d->setArguments([new \Reference("controller_resolver")]);
		PHP;
		$expected = <<<'PHP'
		<?php
		$d = $c->getDefinition("menu.link_tree");
		$d->setArguments([new \Reference("callable_resolver")]);
		PHP;
		$out = (new LegacyServiceRewriter())->rewritePhp($code);
		self::assertSame($expected, $out);
		$this->assertLints($out);
	}

	public function testASourceThatDoesNotNameTheIdIsLeftAlone(): void
	{
		$code = <<<'PHP'
		<?php
		$d->setArguments([new Reference('controller_resolver')]);
		PHP;
		$refused = [];
		self::assertSame($code, (new LegacyServiceRewriter())->rewritePhp($code, $refused));
		self::assertSame([], $refused);
	}

	public function testAReferenceForAnotherServiceChangesWhenTheFileNamesTheId(): void
	{
		$code = <<<'PHP'
		<?php
		$helper = new Reference('controller_resolver');
		$c->getDefinition('menu.link_tree');
		PHP;
		$expected = <<<'PHP'
		<?php
		$helper = new Reference('callable_resolver');
		$c->getDefinition('menu.link_tree');
		PHP;
		$out = (new LegacyServiceRewriter())->rewritePhp($code);
		self::assertSame($expected, $out);
		$this->assertLints($out);
	}

	public function testADynamicReferenceIsLeftAndRefused(): void
	{
		$code = <<<'PHP'
		<?php
		$c->getDefinition('menu.link_tree');
		$helper = new Reference($id);
		PHP;
		$refused = [];
		$out = (new LegacyServiceRewriter())->rewritePhp($code, $refused);
		self::assertSame($code, $out);
		self::assertSame(
			[['line' => 3, 'reason' => 'the reference argument is not a string literal']],
			$refused,
		);
		$this->assertLints($out);
	}

	public function testACommentIsLeftAlone(): void
	{
		$code = <<<'PHP'
		<?php
		// new Reference('controller_resolver') for 'menu.link_tree'
		$c->getDefinition('menu.link_tree');
		PHP;
		self::assertSame($code, (new LegacyServiceRewriter())->rewritePhp($code));
	}

	public function testTheYamlOverrideInTheMiddleOfOtherServicesChangesOnlyItsArgument(): void
	{
		$code = <<<'YAML'
		services:
		  menu.tree_storage:
		    class: MenuTreeStorage
		    arguments: ['@database', '@plugin.manager.menu.link']
		  menu.link_tree:
		    class: MenuLinkTreeMenuToken
		    arguments: ['@menu.tree_storage', '@controller_resolver']
		  menu.active_trail:
		    class: MenuActiveTrail
		YAML;
		$expected = <<<'YAML'
		services:
		  menu.tree_storage:
		    class: MenuTreeStorage
		    arguments: ['@database', '@plugin.manager.menu.link']
		  menu.link_tree:
		    class: MenuLinkTreeMenuToken
		    arguments: ['@menu.tree_storage', '@callable_resolver']
		  menu.active_trail:
		    class: MenuActiveTrail
		YAML;
		$refused = [];
		self::assertSame($expected, (new LegacyServiceRewriter())->rewriteYaml($code, $refused));
		self::assertSame([], $refused);
	}

	public function testABlockListAndAnUnquotedReferenceChange(): void
	{
		$code = <<<'YAML'
		services:
		  menu.link_tree:
		    class: MenuLinkTreeMenuToken
		    arguments:
		      - "@menu.tree_storage"
		      - "@controller_resolver"
		  other:
		    arguments: [ '@menu.tree_storage', @controller_resolver ]
		YAML;
		$expected = <<<'YAML'
		services:
		  menu.link_tree:
		    class: MenuLinkTreeMenuToken
		    arguments:
		      - "@menu.tree_storage"
		      - "@callable_resolver"
		  other:
		    arguments: [ '@menu.tree_storage', @controller_resolver ]
		YAML;
		self::assertSame($expected, (new LegacyServiceRewriter())->rewriteYaml($code));
	}

	public function testAnUnrelatedServiceAndACommentAreLeftAlone(): void
	{
		$code = <<<'YAML'
		services:
		  router.builder:
		    arguments: ['@controller_resolver']
		  menu.link_tree:
		    # arguments: ['@controller_resolver']
		    arguments: ['@menu.tree_storage']
		YAML;
		$refused = [];
		self::assertSame($code, (new LegacyServiceRewriter())->rewriteYaml($code, $refused));
		self::assertSame([], $refused);
	}

	public function testAReferenceOutsideTheArgumentsIsRefused(): void
	{
		$code = <<<'YAML'
		services:
		  menu.link_tree:
		    class: MenuLinkTreeMenuToken
		    factory: ['@controller_resolver', 'create']
		YAML;
		$refused = [];
		self::assertSame($code, (new LegacyServiceRewriter())->rewriteYaml($code, $refused));
		self::assertSame(
			[['line' => 4, 'reason' => 'the reference is outside the service arguments']],
			$refused,
		);
	}

	public function testAKeyAfterTheArgumentsListIsNotAnArgument(): void
	{
		$code = <<<'YAML'
		services:
		  menu.link_tree:
		    arguments: ['@menu.tree_storage']
		    tags: ['@controller_resolver']
		YAML;
		$refused = [];
		self::assertSame($code, (new LegacyServiceRewriter())->rewriteYaml($code, $refused));
		self::assertSame(
			[['line' => 4, 'reason' => 'the reference is outside the service arguments']],
			$refused,
		);
	}

	private function assertLints(string $code): void
	{
		$file = tempnam(sys_get_temp_dir(), 'svc');
		file_put_contents($file, $code);
		exec(
			escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1',
			$output,
			$status,
		);
		unlink($file);
		self::assertSame(0, $status, implode("\n", $output));
	}
}
