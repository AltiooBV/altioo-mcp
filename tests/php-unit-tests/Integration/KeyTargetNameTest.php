<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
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

	/**
	 * R29-1 (live review 2026-12-09): a filter on a key's target field answered yes or no to a name the read withholds, one
	 * prefix at a time. `user_id_friendlyname LIKE 'cl%'` on `Attachment` found rows and `'zzz%'` none, through the OQL search,
	 * the search by class and the count. The field is unknown to every condition, sort and group, as a name the datamodel
	 * does not have (doc/adr/0030, Amendment 1).
	 */
	public function testAFieldOfAnUnreadableTargetIsUnknownToEveryFilterSortAndGroup(): void
	{
		if (!MetaModel::IsValidClass('Attachment')) {
			$this->markTestSkipped('Needs the attachments module.');
		}
		$oFile = MetaModel::NewObject('Attachment');
		$oFile->SetItem(MetaModel::GetObject('UserRequest', $this->iRequest));
		$oFile->Set('temp_id', '');
		$oFile->Set('contents', new \ormDocument('probe', 'text/plain', 'probe.txt'));
		$oFile->DBInsert();
		$this->limitedUser();
		if (UserRights::IsActionAllowed('User', UR_ACTION_READ) || !UserRights::IsActionAllowed('Attachment', UR_ACTION_READ)) {
			$this->markTestSkipped('Needs a profile that reads attachments and not users.');
		}

		$fRefused = static function (callable $fCall): string {
			try {
				$fCall();
			} catch (\Throwable $e) {
				return $e->getMessage();
			}

			return '';
		};
		// What a name the datamodel does not have is answered with, to compare the words with.
		$aProbes = [
			'search by class, a filter' => static fn (string $sAtt) => ObjectSearchByClass::execute('Attachment', [$sAtt => 'cl'], 10, 0, '', 'asc', 'id'),
			'OQL, a condition' => static fn (string $sAtt) => ObjectSearchByOQL::execute("SELECT Attachment WHERE {$sAtt} LIKE 'cl%'", 10, 0, '', 'asc', 'id'),
			'OQL, an order' => static fn (string $sAtt) => ObjectSearchByOQL::execute('SELECT Attachment ORDER BY '.$sAtt, 10, 0, '', 'asc', 'id'),
			'search by class, a sort' => static fn (string $sAtt) => ObjectSearchByClass::execute('Attachment', [], 10, 0, $sAtt, 'asc', 'id'),
			'count, a filter' => static fn (string $sAtt) => ObjectCount::execute('Attachment', [$sAtt => 'cl']),
			'count, a group' => static fn (string $sAtt) => ObjectCount::execute('Attachment', [], '', [$sAtt]),
			'count, OQL' => static fn (string $sAtt) => ObjectCount::execute('', [], "SELECT Attachment WHERE {$sAtt} LIKE 'cl%'"),
		];
		foreach ($aProbes as $sRoute => $fProbe) {
			$sHidden = $fRefused(static fn () => $fProbe('user_id_friendlyname'));
			$sAbsent = $fRefused(static fn () => $fProbe('user_id_nonesuch'));
			$this->assertNotSame('', $sHidden, "{$sRoute}: a filter on the login of the user was served");
			// Without iTop's "did you mean", which is a guess at the typo and not a reason.
			$fBare = static fn (string $s): string => (string)preg_replace('/ Did you mean .*$/', '', $s);
			$this->assertSame(
				$fBare(str_replace('user_id_nonesuch', 'user_id_friendlyname', $sAbsent)),
				$fBare($sHidden),
				"{$sRoute}: refused in other words than a name the datamodel does not have"
			);
		}
		// The key itself is served, and a field of a readable target stays searchable.
		ObjectSearchByClass::execute('Attachment', ['user_id' => '1'], 10, 0, '', 'asc', 'id');
		ObjectSearchByClass::execute('UserRequest', ['agent_id_friendlyname' => 'x'], 10, 0, '', 'asc', 'id');
	}
}
