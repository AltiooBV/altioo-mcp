<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Helper\ProfileNames;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The profile 2.2.0 renamed: the name is written in three places that cannot share a constant, and a list
 * written with the former name is read as the current one.
 */
class ProfileNamesTest extends TestCase
{
	private const ROOT = __DIR__.'/../../..';

	public function testTheDatamodelAndTheInstallerNameTheSameProfile(): void
	{
		$oProfile = simplexml_load_file(self::ROOT.'/datamodel.altioo-mcp.xml')->xpath('//profile[@id="2100"]');
		$this->assertCount(1, $oProfile, 'the id carries the grants across the rename, and must not change');
		$this->assertSame(ProfileNames::SERVICES_USER, (string)$oProfile[0]->name);

		$sModule = (string)file_get_contents(self::ROOT.'/module.altioo-mcp.php');
		$this->assertStringContainsString("public const PROFILE = '".ProfileNames::SERVICES_USER."';", $sModule);
		$this->assertStringContainsString("public const FORMER_PROFILE = '".ProfileNames::FORMER_SERVICES_USER."';", $sModule);
		$this->assertStringContainsString("'installer' => 'AltiooMCPInstaller',", $sModule);
	}

	public function testTheFormerNameIsReplacedAndNothingElse(): void
	{
		$this->assertSame(
			['Administrator', ProfileNames::SERVICES_USER, 'Support Agent', 3],
			ProfileNames::Current(['Administrator', ProfileNames::FORMER_SERVICES_USER, 'Support Agent', 3])
		);
	}

	public function testAnExemptionWrittenWithTheFormerNameIsHonoured(): void
	{
		$this->assertSame(
			['profiles' => [ProfileNames::SERVICES_USER], 'problem' => null],
			ExclusionSettings::ParseExempt([' '.ProfileNames::FORMER_SERVICES_USER, ProfileNames::SERVICES_USER])
		);
	}
}
