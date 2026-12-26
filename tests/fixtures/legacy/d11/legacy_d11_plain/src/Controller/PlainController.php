<?php

declare(strict_types=1);

namespace Drupal\legacy_d11_plain\Controller;

use Drupal\Core\Controller\ControllerBase;

final class PlainController extends ControllerBase
{
	public function answer(): array
	{
		return ['#markup' => 'Answer from D11'];
	}
}
