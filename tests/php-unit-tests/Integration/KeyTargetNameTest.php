<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * R28-4 (live review 2026-12-08): the name of an external key's target is served only where the account may read
 * the target, on a search and on a read by id as it already was on a count and a history. Before, a search of
 * `Attachment` gave `user_id_friendlyname`, an iTop login, to an account that is refused `User` everywhere else.
 */
class KeyTargetNameTest extends ItopDataTestCaseAlias
{
	private int $iOrgA;
	private int $iOrgB;
	private int $iPersonB;
	private int $iRequest;
	private string $sSuffix;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest')) {
			$this->markTestSkipped('Needs request management.');
		}
		$this->sSuffix = bin2hex(random_bytes(4));
		$this->iOrgA = (int)$this->CreateOrganization('KeyA '.$this->sSuffix)->GetKey();
		$this->iOrgB = (int)$this->CreateOrganization('KeyB '.$this->sSuffix)->GetKey();
		$iPersonA = (int)$this->CreatePerson(1, $this->iOrgA)->GetKey();
		$this->iPersonB = (int)$this->CreatePerson(2, $this->iOrgB)->GetKey();
		$this->iRequest = (int)$this->CreateUserRequest(30, ['org_id' => $this->iOrgA, 'caller_id' => $iPersonA, 'title' => 'Key name '.$this->sSuffix])->GetKey();
		$oRequest = MetaModel::GetObject('UserRequest', $this->iRequest);
		$oRequest->Set('agent_id', $this->iPersonB);
		try {
			$oRequest->DBUpdate();
		} catch (\Throwable $e) {
			$this->markTestSkipped('This datamodel does not let a request in A have an agent from B: '.$e->getMessage());
		}
	}

	protected function tearDown(): void
	{
		RequestScope::Close();
		parent::tearDown();
	}

	private function limitedUser(): void
	{
		$sLogin = 'key-limited-'.$this->sSuffix;
		$oSearch = DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');
		$iProfile = (int)(new DBObjectSet($oSearch, [], ['name' => 'Support Agent']))->Fetch()->GetKey();
		$iUser = (int)$this->CreateUser($sLogin, $iProfile, 'Key-Limited-'.$this->sSuffix.'-1!', (int)MetaModel::GetObject('UserRequest', $this->iRequest)->Get('caller_id'))->GetKey();
		$oLink = MetaModel::NewObject('URP_UserOrg');
		$oLink->Set('userid', $iUser);
		$oLink->Set('allowed_org_id', $this->iOrgA);
		$oLink->DBInsert();
		UserRights::Login($sLogin);
	}

	/** @return array<string, mixed> */
	private function searched(): array
	{
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['title' => 'Key name '.$this->sSuffix], 10, 0, '', 'asc', 'id, agent_id, agent_id_friendlyname'));

		return $aOut['objects'][0] ?? [];
	}

	public function testASearchNamesTheAgentToAnAccountThatMayReadThem(): void
	{
		$aRow = $this->searched();
		$this->assertArrayHasKey('agent_id_friendlyname', $aRow, 'an administrator reads the agent');
		$this->assertNotSame('', (string)$aRow['agent_id_friendlyname']);
	}

	public function testASearchDoesNotNameATargetTheAccountCannotRead(): void
	{
		$this->limitedUser();
		$aRow = $this->searched();
		$this->assertEquals($this->iPersonB, $aRow['agent_id'] ?? null, 'the id is what the request holds');
		$this->assertArrayNotHasKey('agent_id_friendlyname', $aRow, 'the name of someone in an organisation this account cannot see is not given');
	}

	public function testAReadByIdDoesNotNameItEither(): void
	{
		$this->limitedUser();
		$aObject = ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iRequest));
		$this->assertArrayNotHasKey('agent_id_friendlyname', $aObject['object'] ?? $aObject);
		$this->assertArrayNotHasKey('agent_id_name', $aObject['object'] ?? $aObject, 'nor any other field of the target');
	}
}
