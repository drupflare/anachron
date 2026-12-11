<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyProfile;
use PHPUnit\Framework\TestCase;

final class LegacyProfileTest extends TestCase
{
	public function testTheInstalledProfileStandsWhenNoProfileWasDelivered(): void
	{
		$paths = ['standard' => 'core/profiles/standard', 'minimal' => 'core/profiles/minimal'];

		self::assertSame('standard', LegacyProfile::pick('standard', $paths));
	}

	public function testASingleDeliveredProfileIsTheOneLegacyCodeSees(): void
	{
		$paths = [
			'standard' => 'core/profiles/standard',
			'panopoly' => 'profiles/panopoly',
		];

		self::assertSame('panopoly', LegacyProfile::pick('standard', $paths));
	}

	public function testTwoDeliveredProfilesLeaveTheInstalledOne(): void
	{
		$paths = [
			'standard' => 'core/profiles/standard',
			'panopoly' => 'profiles/panopoly',
			'other' => 'profiles/other',
		];

		self::assertSame('standard', LegacyProfile::pick('standard', $paths));
	}

	public function testAnInstalledProfileThatWasDeliveredIsKept(): void
	{
		$paths = ['panopoly' => 'profiles/panopoly', 'other' => 'profiles/other'];

		self::assertSame('panopoly', LegacyProfile::pick('panopoly', $paths));
	}

	public function testAContainerWithNoProfileListFallsBackToTheInstalledName(): void
	{
		self::assertSame('standard', LegacyProfile::current('standard'));
	}
}
