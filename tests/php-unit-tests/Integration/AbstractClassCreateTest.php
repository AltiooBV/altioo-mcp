<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Service\Read\ClassCatalog;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * Creating an abstract class names the classes under it that could be created instead (profile pass 2026-12-04, PF-5):
 * the console's "New contact" and "New CI" menus open a choice of subclass, and the answer used to be "Cannot create an
 * instance of abstract class 'Contact'." and nothing more.
 */
class AbstractClassCreateTest extends ItopDataTestCaseAlias
{
	private string $sSuffix;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['Contact', 'Person', 'Team', 'FunctionalCI'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}
		$this->sSuffix = bin2hex(random_bytes(4));
		$this->exclude([]);
	}

	protected function tearDown(): void
	{
		$this->exclude([]);
		parent::tearDown();
	}

	/** @param array<int, string> $aClasses */
	private function exclude(array $aClasses): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, []);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_EXEMPT_PROFILES, []);
		ExclusionPolicy::Forget();
	}

	private function refusalOf(callable $fCall): string
	{
		try {
			$fCall();
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail('the call was served');
	}

	/** @return array<int, string> The classes the refusal names. */
	private static function named(string $sRefusal): array
	{
		return preg_match('/Name one of its subclasses: ([^.(]*?)(?:, and \d+ more[^.]*)?\./', $sRefusal, $aMatch) === 1 ? explode(', ', $aMatch[1]) : [];
	}

	public function testAnAbstractContactNamesPersonAndTeam(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectCreate::execute('Contact'));

		$this->assertStringStartsWith("Cannot create an instance of abstract class 'Contact'.", $sRefusal);
		$aNamed = self::named($sRefusal);
		$this->assertContains('Person', $aNamed);
		$this->assertContains('Team', $aNamed);
		foreach ($aNamed as $sClass) {
			$this->assertFalse(MetaModel::IsAbstract($sClass), "{$sClass} is a class that can be created");
			$this->assertTrue(is_a($sClass, 'Contact', true), "{$sClass} is under Contact");
		}
	}

	public function testTheBulkCreateSaysTheSame(): void
	{
		$sSingle = $this->refusalOf(fn () => ObjectCreate::execute('Contact'));

		$sBulk = $this->refusalOf(fn () => ObjectBulkCreate::execute('Contact', [['name' => 'Bulk '.$this->sSuffix]]));

		$this->assertSame($sSingle, $sBulk);
	}

	/** The bulk update and delete act on objects that have a class, so they keep telling a caller to act on it. */
	public function testTheOtherBulkToolsKeepTheirOwnWords(): void
	{
		$sRefusal = $this->refusalOf(fn () => \Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete::execute('Contact', [1]));

		$this->assertStringContainsString('is abstract; act on the final class of each object instead.', $sRefusal);
		$this->assertStringNotContainsString('Name one of its subclasses', $sRefusal);
	}

	public function testALongListIsCutAndSaysHowManyAreLeft(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectCreate::execute('FunctionalCI'));

		$aNamed = self::named($sRefusal);
		$this->assertNotSame([], $aNamed);
		$this->assertLessThanOrEqual(ClassCatalog::SUBCLASSES_LISTED, count($aNamed));
		$this->assertMatchesRegularExpression('/, and \d+ more \(core_class_list with may=create lists them\)\.$/', $sRefusal);
		$aSorted = $aNamed;
		sort($aSorted, SORT_STRING);
		$this->assertSame($aSorted, $aNamed, 'in the order of their names');
	}

	public function testAnExcludedSubclassIsNotNamed(): void
	{
		$this->exclude(['Team']);

		$sRefusal = $this->refusalOf(fn () => ObjectCreate::execute('Contact'));

		$this->assertContains('Person', self::named($sRefusal));
		$this->assertStringNotContainsString('Team', $sRefusal);
	}

	public function testWhenNothingUnderItMayBeCreatedThereIsNoListToName(): void
	{
		$this->exclude(['Person', 'Team']);

		$sRefusal = $this->refusalOf(fn () => ObjectCreate::execute('Contact'));

		$this->assertSame("Cannot create an instance of abstract class 'Contact'.", $sRefusal);
	}

	public function testOnlyWhatTheAccountMayCreateIsNamed(): void
	{
		$sLogin = 'abstract-'.$this->sSuffix;
		$oOrg = $this->CreateOrganization('Abstract '.$this->sSuffix);
		$iSelf = (int)$this->CreatePerson(5, (int)$oOrg->GetKey())->GetKey();
		$oSearch = \DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');
		$iProfile = (int)(new \DBObjectSet($oSearch, [], ['name' => 'Support Agent']))->Fetch()->GetKey();
		$this->CreateUser($sLogin, $iProfile, 'Abstract-'.$this->sSuffix.'-1!', $iSelf);
		UserRights::Login($sLogin);
		if (!UserRights::IsActionAllowed('Contact', UR_ACTION_READ)) {
			$this->markTestSkipped('This profile reads no Contact.');
		}
		$aMayCreate = array_values(array_filter(['Person', 'Team'], static fn (string $s): bool => (bool)UserRights::IsActionAllowed($s, UR_ACTION_CREATE)));
		if (count($aMayCreate) === 2) {
			$this->markTestSkipped('This profile may create both Person and Team: nothing to narrow.');
		}

		$aNamed = self::named($this->refusalOf(fn () => ObjectCreate::execute('Contact')));

		foreach ($aNamed as $sClass) {
			$this->assertTrue((bool)UserRights::IsActionAllowed($sClass, UR_ACTION_CREATE), "{$sClass} is named to an account that may not create it");
		}
		$this->assertEqualsCanonicalizing($aMayCreate, array_values(array_intersect($aNamed, ['Person', 'Team'])));
	}
}
