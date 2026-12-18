<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyConfigExportRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyConfigExportRewriterTest extends TestCase
{
	private const SCHEMA = <<<'YAML'
	# comment
	uc_country.settings:
	  type: config_object
	  mapping:
	    ignored:
	      type: string

	uc_country.country.*:
	  type: config_entity
	  label: 'Country'
	  mapping:
	    name:
	      type: label
	    alpha_2:
	      type: string
	    zones:
	      type: sequence
	      sequence:
	        type: label
	    status:
	      type: boolean

	other.thing:
	  mapping:
	    nope:
	      type: string
	YAML;

	private function entity(
		string $annotation,
		string $namespace = 'Drupal\uc_country\Entity',
	): string {
		return "<?php\n\nnamespace $namespace;\n\n/**\n * @ConfigEntityType(\n$annotation * )\n */\nclass Country {}\n";
	}

	public function testTheKeyListsTheSchemaMappingOnTheConfigPrefixLine(): void
	{
		$code = $this->entity(
			" *   id = \"uc_country\",\n *   config_prefix = \"country\",\n *   admin_permission = \"x\",\n",
		);

		$out = (new LegacyConfigExportRewriter())->rewrite($code, self::SCHEMA);

		self::assertStringContainsString(
			'config_export = {"name", "alpha_2", "zones", "status"}, config_prefix = "country",',
			$out,
		);
		self::assertSame(substr_count($code, "\n"), substr_count($out, "\n"));
	}

	public function testAnAnnotationThatHasTheKeyIsLeftAlone(): void
	{
		$code = $this->entity(
			" *   config_export = {\"name\"},\n *   config_prefix = \"country\",\n",
		);

		self::assertSame($code, (new LegacyConfigExportRewriter())->rewrite($code, self::SCHEMA));
	}

	public function testAnEntityWithNoSchemaEntryIsLeftAlone(): void
	{
		$code = $this->entity(" *   config_prefix = \"missing\",\n");

		self::assertSame($code, (new LegacyConfigExportRewriter())->rewrite($code, self::SCHEMA));
	}

	public function testAClassOutsideAModuleNamespaceIsLeftAlone(): void
	{
		$code = $this->entity(" *   config_prefix = \"country\",\n", 'Vendor\Thing');

		self::assertSame($code, (new LegacyConfigExportRewriter())->rewrite($code, self::SCHEMA));
	}

	public function testAQuotedSchemaKeyAndAPrefixWithNoTrailingCommaAreRead(): void
	{
		$schema = str_replace('uc_country.country.*:', "'uc_country.country.*':", self::SCHEMA);
		$code = $this->entity(" *   config_prefix = \"country\"\n");

		$out = (new LegacyConfigExportRewriter())->rewrite($code, $schema);

		self::assertStringContainsString(
			'config_export = {"name", "alpha_2", "zones", "status"}, config_prefix = "country"',
			$out,
		);
	}
}
