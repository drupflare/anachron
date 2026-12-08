<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ConfirmFormTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	public function testTheCancelLinkRendersWithItsTarget(): void
	{
		$form = confirm_form([], 'Delete it?', 'node/1');
		$cancel = $form['actions']['cancel'];

		$html = (string) $this->container->get('renderer')->renderInIsolation($cancel);

		self::assertStringContainsString('href="/node/1"', $html);
	}

	public function testTheCancelLinkKeepsTheQueryOfAPathArray(): void
	{
		$form = confirm_form([], 'Delete it?', [
			'path' => 'admin/content',
			'query' => ['page' => '2'],
		]);

		$html = (string) $this->container
			->get('renderer')
			->renderInIsolation($form['actions']['cancel']);

		self::assertStringContainsString('href="/admin/content?page=2"', $html);
	}
}
