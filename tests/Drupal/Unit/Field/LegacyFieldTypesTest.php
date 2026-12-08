<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Field;

use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupflare\Anachron\Drupal\Field\LegacyFieldTypes;
use PHPUnit\Framework\TestCase;

final class LegacyFieldTypesTest extends TestCase
{
	public function testADefinitionWithoutALabelOrProviderStillDescribesTheType(): void
	{
		$types = $this->createMock(FieldTypePluginManagerInterface::class);
		$types->method('getDefinitions')->willReturn(['retrofit_field:bare' => []]);
		$types->method('getDefaultStorageSettings')->willReturn([]);
		$types->method('getDefaultFieldSettings')->willReturn([]);
		$fieldTypes = new LegacyFieldTypes(
			$types,
			$this->createMock(DiscoveryInterface::class),
			$this->createMock(DiscoveryInterface::class),
		);

		$info = $fieldTypes->fieldTypes('bare');

		self::assertSame('retrofit_field:bare', $info['label']);
		self::assertSame('', $info['module']);
	}
}
