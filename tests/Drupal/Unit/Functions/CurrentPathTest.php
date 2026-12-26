<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupflare\Anachron\Drupal\Path\CurrentPathStack;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class CurrentPathTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testThePathHasNoLeadingSlashAndIsEmptyWithoutARequest(): void
	{
		$requests = new RequestStack();
		$container = new ContainerBuilder();
		$container->set('request_stack', $requests);
		$container->set('path.current', new CurrentPathStack($requests));
		\Drupal::setContainer($container);

		self::assertSame('', current_path());
		$requests->push(Request::create('/node/1'));
		self::assertSame('node/1', current_path());
	}
}
