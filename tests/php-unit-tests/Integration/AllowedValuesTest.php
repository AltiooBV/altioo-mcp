<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * The computation behind the list of objects a key may point at: iTop's own value set for `UserRequest.agent_id`
 * (the members of the ticket's team), bound to an object in memory, and cut to what the access reads.
 */
class AllowedValuesTest extends ItopDataTestCaseAlias
{
	private string $sSuffix;
	private int $iOrg;
	private int $iTeam;
	private int $iEmptyTeam;
	/** @var array<string, int> Person name => id, the team's members. */
	private array $aMembers = [];
	private int $iOutsider;
	private int $iTicket;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['Person', 'Team', 'lnkPersonToTeam', 'UserRequest'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}

		$this->sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('Allowed '.$this->sSuffix)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->iEmptyTeam = (int)$this->createObject('Team', ['name' => 'Empty '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		foreach (['Alder', 'Birch', 'Cedar'] as $sName) {
			$iPerson = (int)$this->createObject('Person', ['first_name' => $sName, 'name' => 'Member'.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
			$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $iPerson]);
			$this->aMembers[$sName] = $iPerson;
		}
		$this->iOutsider = (int)$this->createObject('Person', ['first_name' => 'Elm', 'name' => 'Outsider'.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->iTicket = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrg, 'team_id' => $this->iTeam])->GetKey();
	}

	/** @return array{0: array<int, array<string, mixed>>, 1: bool} */
	private function agentsOf(\DBObject $oObject, string $sContains = '', int $iLimit = 50): array
	{
		return AllowedValues::Choices(ObjectAccess::Current(), $oObject, 'agent_id', $sContains, $iLimit, true);
	}

	/** @param array<int, array<string, mixed>> $aRows @return array<int, int> */
	private static function idsOf(array $aRows): array
	{
		return array_map(static fn (array $aRow): int => $aRow['id'], $aRows);
	}

	public function testAnExistingTicketsAgentsAreItsTeamsMembers(): void
	{
		[$aRows, $bMore] = $this->agentsOf(MetaModel::GetObject('UserRequest', $this->iTicket));

		$this->assertEqualsCanonicalizing(array_values($this->aMembers), self::idsOf($aRows));
		$this->assertNotContains($this->iOutsider, self::idsOf($aRows));
		$this->assertFalse($bMore);
		$this->assertSame('Alder Member'.$this->sSuffix, $aRows[0]['friendlyname'], 'in the order of their names');
	}

	public function testANewTicketIsAskedByTheTeamGiven(): void
	{
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('team_id', $this->iTeam);

		[$aRows] = $this->agentsOf($oNew);

		$this->assertEqualsCanonicalizing(array_values($this->aMembers), self::idsOf($aRows));
	}

	public function testAPendingTeamChangesTheListWithoutSavingIt(): void
	{
		$oTicket = (new \DBObjectSet(\DBObjectSearch::FromOQL('SELECT UserRequest WHERE id = '.$this->iTicket)))->Fetch();
		$oTicket->Set('team_id', $this->iEmptyTeam);

		[$aRows, $bMore] = $this->agentsOf($oTicket);

		$this->assertSame([], $aRows, 'a team with no members offers nobody');
		$this->assertFalse($bMore);
		$this->assertSame($this->iTeam, (int)MetaModel::GetObject('UserRequest', $this->iTicket)->Get('team_id'), 'nothing was written');
	}

	public function testATicketWithNoTeamYetOffersNobody(): void
	{
		[$aRows] = $this->agentsOf(MetaModel::NewObject('UserRequest'));

		$this->assertSame([], $aRows);
	}

	public function testContainsNarrowsByNameAndTheLimitSaysThereIsMore(): void
	{
		$oTicket = MetaModel::GetObject('UserRequest', $this->iTicket);

		[$aRows] = $this->agentsOf($oTicket, 'birch');
		$this->assertSame([$this->aMembers['Birch']], self::idsOf($aRows));

		[$aRows, $bMore] = $this->agentsOf($oTicket, '', 2);
		$this->assertCount(2, $aRows);
		$this->assertTrue($bMore);
	}

	public function testAnAccountOnlyGetsWhatItMayRead(): void
	{
		$sLogin = 'allowed-agent-'.$this->sSuffix;
		$iOtherOrg = (int)$this->CreateOrganization('Other '.$this->sSuffix)->GetKey();
		$iHidden = (int)$this->createObject('Person', ['first_name' => 'Fir', 'name' => 'Hidden'.$this->sSuffix, 'org_id' => $iOtherOrg])->GetKey();
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $iHidden]);

		$iSelf = (int)$this->CreatePerson(7, $this->iOrg)->GetKey();
		$iUser = (int)$this->CreateUser($sLogin, self::profileId('Support Agent'), 'Allowed-Agent-'.$this->sSuffix.'-1!', $iSelf)->GetKey();
		$oLink = MetaModel::NewObject('URP_UserOrg');
		$oLink->Set('userid', $iUser);
		$oLink->Set('allowed_org_id', $this->iOrg);
		$oLink->DBInsert();

		UserRights::Login($sLogin);
		[$aRows] = $this->agentsOf(MetaModel::GetObject('UserRequest', $this->iTicket));

		$this->assertContains($this->aMembers['Alder'], self::idsOf($aRows));
		$this->assertNotContains($iHidden, self::idsOf($aRows), 'a person of an organisation the account is not allowed is not offered');
	}

	private static function profileId(string $sName): int
	{
		$oSearch = \DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');

		return (int)(new \DBObjectSet($oSearch, [], ['name' => $sName]))->Fetch()->GetKey();
	}
}
