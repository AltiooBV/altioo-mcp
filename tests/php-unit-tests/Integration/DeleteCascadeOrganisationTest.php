<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * A deletion whose cascade reaches an object of another organisation (the reviewer's finding of 2026-11-28).
 *
 * iTop builds the plan with the rights off and the stock rights add-on ignores a set it is given, so a person of
 * organisation A who is the caller of a ticket of B dragged that ticket into the plan of their own deletion: a dry
 * run listed it and a real run would have reset its caller. A read of that ticket answers "not found".
 *
 * @group integration
 */
class DeleteCascadeOrganisationTest extends ItopDataTestCaseAlias
{
	private const WORDS = 'related objects this user may not read';

	private int $iOrgA;
	private int $iOrgB;
	private int $iVictim;
	private int $iTicketB;
	private string $sLogin;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest')) {
			$this->markTestSkipped('Needs request management.');
		}
		$sSuffix = bin2hex(random_bytes(3));
		$this->iOrgA = (int)$this->CreateOrganization('CascadeA '.$sSuffix)->GetKey();
		$this->iOrgB = (int)$this->CreateOrganization('CascadeB '.$sSuffix)->GetKey();
		$iUserPerson = (int)$this->CreatePerson(1, $this->iOrgA)->GetKey();
		$this->iVictim = (int)$this->CreatePerson(2, $this->iOrgA)->GetKey();
		$this->iTicketB = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrgB, 'caller_id' => $this->iVictim])->GetKey();

		$fProfile = static fn (string $s): int => (int)(new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :n'), [], ['n' => $s]))->Fetch()->GetKey();
		$this->sLogin = 'cascade-silo-'.$sSuffix;
		$oUser = $this->CreateUser($this->sLogin, $fProfile('Configuration Manager'), 'Cascade-Silo-'.$sSuffix.'-1!', $iUserPerson);
		$oProfiles = $oUser->Get('profile_list');
		$oLink = MetaModel::NewObject('URP_UserProfile');
		$oLink->Set('profileid', $fProfile('Support Agent'));
		$oProfiles->AddItem($oLink);
		$oUser->Set('profile_list', $oProfiles);
		$oUser->DBUpdate();
		$oAllowed = MetaModel::NewObject('URP_UserOrg');
		$oAllowed->Set('userid', $oUser->GetKey());
		$oAllowed->Set('allowed_org_id', $this->iOrgA);
		$oAllowed->DBInsert();
	}

	protected function tearDown(): void
	{
		UserRights::Deimpersonate();
		parent::tearDown();
	}

	/** As a real request is: this account logs in before any by-id query is built, which MetaModel caches rights included. */
	private function loginLimited(): void
	{
		UserRights::FlushPrivileges();
		$this->assertTrue(UserRights::Login($this->sLogin));
		$oCache = new \ReflectionProperty(MetaModel::class, 'aQueryCacheGetObject');
		$oCache->setAccessible(true);
		$oCache->setValue(null, []);
	}

	private function refusal(callable $fCall): string
	{
		try {
			$fCall();
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail('the deletion was not refused');
	}

	public function testADeletionWhoseCascadeReachesAnotherOrganisationIsRefusedOnADryRunAndForReal(): void
	{
		$this->loginLimited();

		foreach ([true, false] as $bSimulate) {
			$sRefusal = $this->refusal(fn () => ObjectDelete::execute('Person', $this->iVictim, $bSimulate));
			$this->assertStringContainsString(self::WORDS, $sRefusal, $bSimulate ? 'dry run' : 'real run');
			$this->assertStringNotContainsString('UserRequest', $sRefusal, 'no class of the other organisation is named');
		}

		UserRights::Login('admin');
		$this->assertNotNull(MetaModel::GetObject('Person', $this->iVictim, false), 'nothing was deleted');
		$this->assertSame($this->iVictim, (int)MetaModel::GetObject('UserRequest', $this->iTicketB)->Get('caller_id'), 'the caller of the other ticket was not reset');
	}

	public function testTheBulkToolRefusesItToo(): void
	{
		$this->loginLimited();

		$aReport = ToolOutput::Decode(ObjectBulkDelete::execute('Person', [$this->iVictim], true));

		$this->assertStringContainsString(self::WORDS, json_encode($aReport, JSON_THROW_ON_ERROR));
	}

	public function testAnObjectWithNothingOfAnotherOrganisationInItsCascadeStillGoes(): void
	{
		$iAlone = (int)$this->CreatePerson(3, $this->iOrgA)->GetKey();
		$this->loginLimited();

		$aDone = ToolOutput::Decode(ObjectDelete::execute('Person', $iAlone, true));

		$this->assertTrue($aDone['simulated']);
	}
}
