<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Utils;

final class CoreFieldHookStub
{
	public function alter(array &$data, object $field): void
	{
		$data[] = 'core';
	}
}
