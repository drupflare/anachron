<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class SystemInfoAlterTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['system_info_example', 'system_info_typed_example'];
	}

	private function alter(): array
	{
		$info = ['name' => 'System'];
		$extension = \Drupal::service('extension.list.module')->get('system');
		$type = 'module';
		\Drupal::moduleHandler()->alter('system_info', $info, $extension, $type);
		return $info;
	}

	public function testADrupalSevenImplementationReadsTheFileObject(): void
	{
		self::assertSame('system:module:System', $this->alter()['legacy_seen']);
	}

	public function testAnImplementationTypedOnExtensionGetsCoresObject(): void
	{
		self::assertSame('system', $this->alter()['typed_seen']);
	}
}
