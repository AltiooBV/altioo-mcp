<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassSchema;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAllowedValues;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Read\AttachOnlySet;
use Altioo\iTop\Extension\MCP\Service\Read\AttributeDescription;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use CMDBSource;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use ReflectionMethod;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * What a list's rows and a key's value may say, and what they may not tell (doc/adr/0004, Amendment 5; doc/adr/0023,
 * Amendment 2; review of 2026-12-10, R35-1 to R35-11).
 *
 * @group integration
 */
class LinkRowGuardTest extends ItopDataTestCaseAlias
{
	private string $sTag;
	private int $iOrg;
	private int $iMe;
	private int $iOther;
	private int $iAgent;
	private int $iRequest;

	/** A new request that holds an agent its form does not show. */
	private int $iHiding;

	/** @var array<string, array<int, string>> */
	private array $aExcludedBefore;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['UserRequest', 'Change', 'Problem', 'WorkOrder', 'NetworkDevice', 'lnkConnectableCIToNetworkDevice', 'UserLocal'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}
		$this->aExcludedBefore = MetaModel::GetConfig()->GetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, []);
		$this->sTag = 'r35'.bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization($this->sTag)->GetKey();
		$this->iMe = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->iOther = (int)$this->CreatePerson(2, $this->iOrg)->GetKey();
		$this->iAgent = (int)$this->CreatePerson(3, $this->iOrg)->GetKey();
		$aFields = ['org_id' => $this->iOrg, 'caller_id' => $this->iMe];
		$this->iRequest = (int)$this->CreateUserRequest(random_int(100, 99999), $aFields + ['title' => $this->sTag])->GetKey();
		$this->iHiding = (int)$this->CreateUserRequest(random_int(100, 99999), $aFields + ['title' => $this->sTag.' hiding'])->GetKey();
		$this->store('Ticket', $this->iHiding, 'agent_id', $this->iAgent);
	}

	protected function tearDown(): void
	{
		$this->exclude($this->aExcludedBefore);
		RequestScope::Close();
		parent::tearDown();
	}

	/** Stored as a transition would leave it: the form of a new ticket takes no agent. */
	private function store(string $sClass, int $iId, string $sColumn, int $iValue): void
	{
		CMDBSource::Query('UPDATE `'.MetaModel::DBGetTable($sClass)."` SET `{$sColumn}` = {$iValue} WHERE `".MetaModel::DBGetKey($sClass)."` = {$iId}");
	}

	/** @param array<string, array<int, string>> $aAttributes */
	private function exclude(array $aAttributes): void
	{
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		ExclusionPolicy::Forget();
	}

	private function loginAs(string $sProfile): void
	{
		$oSearch = DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');
		$iProfile = (int)(new DBObjectSet($oSearch, [], ['name' => $sProfile]))->Fetch()->GetKey();
		$this->CreateUser('login'.$this->sTag, $iProfile, 'Row-Guard-'.$this->sTag.'-1!', $this->iOther);
		UserRights::Login('login'.$this->sTag);
	}

	private function refusal(string $sClass, int $iId, array $aFields, bool $bSimulate = true): string
	{
		try {
			ObjectUpdate::execute($sClass, $iId, $aFields, $bSimulate);
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail('Accepted: '.json_encode($aFields));
	}

	/** @return array<int, array<string, mixed>> */
	private function served(string $sClass, int $iId, string $sAttCode): array
	{
		return ToolOutput::Decode(ObjectGet::execute($sClass, $iId, 'id, '.$sAttCode))['object'][$sAttCode];
	}

	/** R38-3: a contact sent as its id alone, the form the hint shows, lost its "do not notify" (doc/adr/0004, Amendment 6). */
	public function testAColumnLeftOutOfALinksRowKeepsItsValue(): void
	{
		$this->createObject('lnkContactToTicket', ['ticket_id' => $this->iRequest, 'contact_id' => $this->iOther, 'role_code' => 'do_not_notify']);
		$fRoles = fn (): array => array_column($this->served('UserRequest', $this->iRequest, 'contacts_list'), 'role_code', 'contact_id');

		ObjectUpdate::execute('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $this->iOther], ['contact_id' => $this->iAgent]]], false);
		$this->assertEquals([$this->iOther => 'do_not_notify', $this->iAgent => 'manual'], $fRoles(), 'a contact was added, and the other kept as it was');

		ObjectUpdate::execute('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $this->iOther, 'role_code' => 'manual'], ['contact_id' => $this->iAgent]]], false);
		$this->assertEquals([$this->iOther => 'manual', $this->iAgent => 'manual'], $fRoles(), 'a column that is sent is written');

		ObjectUpdate::execute('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $this->iAgent]]], false);
		$this->assertEquals([$this->iAgent => 'manual'], $fRoles(), 'a link left out is still removed');
		$this->assertStringContainsString('column left out', (string)json_encode(ToolOutput::Decode(ClassSchema::execute('UserRequest', 'attributes', 'contacts_list'))));
	}

	/** R35-11: a right guess and a wrong one are the same refusal, whatever the key in the row is given as. */
	public function testAKeyInARowTakesAnIdOnly(): void
	{
		$this->loginAs('Service Desk Agent');
		$this->assertFalse((bool)UserRights::IsActionAllowed('User', UR_ACTION_READ), 'the premise');

		$fLogin = fn (string $sStart): string => "SELECT Person AS p JOIN UserLocal AS u ON u.contactid = p.id WHERE p.id = {$this->iOther} AND u.login LIKE '{$sStart}%'";
		$fCriteria = fn (string $sName): array => ['org_id' => ['name' => $sName], 'id' => $this->iOther];
		$aGuesses = [
			'a query'               => [$fLogin('login'.$this->sTag), $fLogin('nobody')],
			'a criteria object'     => [$fCriteria($this->sTag), $fCriteria('nobody')],
			'a query in a criteria' => [['org_id' => "SELECT Organization WHERE name = '{$this->sTag}'"], ['org_id' => 'SELECT Organization WHERE id = 0']],
		];
		foreach ($aGuesses as $sWhat => [$mRight, $mWrong]) {
			$sRight = $this->refusal('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $mRight]]]);
			$this->assertStringContainsString("'contact_id' takes the id of a Contact", $sRight, $sWhat);
			$this->assertSame($sRight, $this->refusal('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $mWrong]]]), $sWhat);
		}

		$aDone = ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $this->iOther]]]));
		$this->assertTrue($aDone['valid'], 'an id is still taken');
	}

	/** The same through the tool that lists what a key accepts, whose `values` are checked like a write. */
	public function testTheAcceptedValuesToolTakesNoQueryInARowEither(): void
	{
		$this->loginAs('Service Desk Agent');
		$aMessages = [];
		foreach (['login'.$this->sTag, 'nobody'] as $sStart) {
			try {
				ObjectAllowedValues::execute(class: 'UserRequest', attribute: 'caller_id', values: [
					'org_id'        => $this->iOrg,
					'contacts_list' => [['contact_id' => "SELECT Person AS p JOIN UserLocal AS u ON u.contactid = p.id WHERE u.login LIKE '{$sStart}%'"]],
				]);
				$this->fail('served');
			} catch (ToolCallException $e) {
				$aMessages[] = $e->getMessage();
			}
		}
		$this->assertSame($aMessages[0], $aMessages[1]);
	}

	/** A criteria object is a search: what a search may not name, it may not either, also in a key inside it. */
	public function testACriteriaObjectIsHeldToWhatASearchIs(): void
	{
		$this->loginAs('Service Desk Agent');
		$sNested = "SELECT Organization AS o JOIN Person AS p ON p.org_id = o.id JOIN UserLocal AS u ON u.contactid = p.id WHERE u.login LIKE 'login{$this->sTag}%'";
		$this->assertStringContainsString("Unknown class 'UserLocal'", $this->refusal('UserRequest', $this->iRequest, ['caller_id' => ['org_id' => $sNested]]));

		$this->exclude(['Person' => ['phone']]);
		$this->assertStringContainsString("Unknown attribute 'phone'", $this->refusal('UserRequest', $this->iRequest, ['caller_id' => ['phone' => '555']]));
		$this->exclude([]);

		$oOther = MetaModel::GetObject('Person', $this->iOther);
		$aCriteria = ['name' => $oOther->Get('name'), 'first_name' => $oOther->Get('first_name'), 'org_id' => ['name' => $this->sTag]];
		ObjectUpdate::execute('UserRequest', $this->iRequest, ['caller_id' => $aCriteria], false);
		$this->assertEquals($this->iOther, MetaModel::GetObject('UserRequest', $this->iRequest)->Get('caller_id'), 'one that names what may be searched still finds its object');
	}

	/** R35-4: a key's query or criteria reads a hidden field as empty, and iTop does not search again with what is stored. */
	public function testAKeysSearchDoesNotMatchAHiddenField(): void
	{
		$fForms = fn (int $iAgent): array => [
			'a query'           => "SELECT UserRequest WHERE id = {$this->iHiding} AND agent_id = {$iAgent}",
			'a criteria object' => ['title' => $this->sTag.' hiding', 'agent_id' => $iAgent],
		];
		$aWrong = $fForms($this->iOther);
		foreach ($fForms($this->iAgent) as $sWhat => $mRight) {
			$sRight = $this->refusal('UserRequest', $this->iRequest, ['parent_request_id' => $mRight]);
			$this->assertStringContainsString('matches no UserRequest', $sRight, $sWhat);
			$this->assertSame($sRight, $this->refusal('UserRequest', $this->iRequest, ['parent_request_id' => $aWrong[$sWhat]]), $sWhat);
		}
		foreach ($fForms(0) as $sWhat => $mNone) {
			$aDry = ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iRequest, ['parent_request_id' => $mNone]));
			$this->assertEquals($this->iHiding, ((array)$aDry['changes'])['parent_request_id'], "{$sWhat}: the hidden agent reads as none");
		}
	}

	/** R35-2, also with the row sent twice, where the first one already stands for the stored problem. */
	public function testARowThatGuessesAHiddenColumnIsRefusedWhateverTheValue(): void
	{
		$iChange = (int)$this->createObject('Change', ['org_id' => $this->iOrg, 'caller_id' => $this->iMe, 'title' => $this->sTag, 'description' => 'd'])->GetKey();
		$iProblem = (int)$this->createObject('Problem', ['org_id' => $this->iOrg, 'caller_id' => $this->iMe, 'title' => $this->sTag, 'description' => 'd', 'related_change_id' => $iChange])->GetKey();
		$this->store('Ticket', $iProblem, 'agent_id', $this->iAgent);

		$aRow = [];
		foreach ($this->served('Change', $iChange, 'related_problems_list')[0] as $sCode => $mValue) {
			try {
				\RestUtils::MakeObjectFromFields('Problem', [$sCode => $mValue]);
				$aRow[$sCode] = $mValue;
			} catch (\Throwable) {
				// iTop takes this column from nobody.
			}
		}
		$this->assertArrayNotHasKey('agent_id', $aRow, 'the premise: hidden');
		$this->assertSame([], (array)ToolOutput::Decode(ObjectUpdate::execute('Change', $iChange, ['related_problems_list' => [$aRow]]))['changes'], 'the premise: the row stands for the problem');

		foreach (['once' => [], 'twice' => [$aRow]] as $sWhat => $aFirst) {
			$sRight = $this->refusal('Change', $iChange, ['related_problems_list' => [...$aFirst, ['agent_id' => $this->iAgent] + $aRow]]);
			$this->assertStringContainsString("sends 'agent_id'", $sRight, $sWhat);
			$this->assertSame($sRight, $this->refusal('Change', $iChange, ['related_problems_list' => [...$aFirst, ['agent_id' => $this->iOther] + $aRow]]), $sWhat);
		}
	}

	/** R35-5, and the whole-row match of a list that allows two links to one device. */
	public function testALinkWithAColumnNotServedIsNotRecreated(): void
	{
		$iPc = (int)$this->createObject('PC', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$iType = (int)$this->createObject('NetworkDeviceType', ['name' => $this->sTag])->GetKey();
		$iSwitch = (int)$this->createObject('NetworkDevice', ['name' => $this->sTag, 'org_id' => $this->iOrg, 'networkdevicetype_id' => $iType])->GetKey();
		$aLink = ['connectableci_id' => $iPc, 'networkdevice_id' => $iSwitch];
		$iFirst = (int)$this->createObject('lnkConnectableCIToNetworkDevice', $aLink + ['network_port' => '1', 'device_port' => 'kept 1'])->GetKey();
		$iSecond = (int)$this->createObject('lnkConnectableCIToNetworkDevice', $aLink + ['network_port' => '1', 'device_port' => 'kept 2'])->GetKey();
		$fPorts = static fn (): array => (new DBObjectSet(DBObjectSearch::FromOQL_AllData("SELECT lnkConnectableCIToNetworkDevice WHERE connectableci_id = {$iPc}"), ['id' => true]))->GetColumnAsArray('device_port');

		$this->exclude(['lnkConnectableCIToNetworkDevice' => ['device_port']]);
		$aRows = $this->served('PC', $iPc, 'networkdevice_list');
		$this->assertCount(2, $aRows);

		$sRefusal = $this->refusal('PC', $iPc, ['networkdevice_list' => [['network_port' => '2'] + $aRows[0], $aRows[1]]], false);
		$this->assertStringContainsString('core_object_update', $sRefusal);
		$this->assertStringNotContainsString('device_port', $sRefusal);

		ObjectUpdate::execute('PC', $iPc, ['networkdevice_list' => [...$aRows, ['networkdevice_id' => $iSwitch, 'network_port' => '9']]], false);
		$aPorts = $fPorts();
		$this->assertSame('kept 1', $aPorts[$iFirst] ?? null);
		$this->assertSame('kept 2', $aPorts[$iSecond] ?? null);
		$this->assertCount(3, $aPorts, 'one link was added');
	}

	/** R35-6: iTop takes the last of two rows for one contact, so that one keeps the column too, or the write is refused. */
	public function testAContactSentTwiceDoesNotLoseAColumn(): void
	{
		$iLink = (int)$this->createObject('lnkContactToTicket', ['ticket_id' => $this->iRequest, 'contact_id' => $this->iOther, 'role' => 'kept'])->GetKey();
		$this->exclude(['lnkContactToTicket' => ['role']]);
		try {
			ObjectUpdate::execute('UserRequest', $this->iRequest, ['contacts_list' => [['contact_id' => $this->iOther], ['contact_id' => $this->iOther]]], false);
		} catch (ToolCallException) {
			// iTop may refuse the duplicate itself.
		}
		$this->assertSame('kept', (string)MetaModel::GetObject('lnkContactToTicket', $iLink)->Get('role'));
	}

	/** R35-1: the dry run says what the write would fail on, with the list, the row and the column. */
	public function testARowWithoutAMandatoryColumnIsRefusedBeforeTheWrite(): void
	{
		$iTeam = (int)$this->createObject('Team', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$aBad = ['name' => $this->sTag, 'description' => 'd', 'start_date' => '2026-12-10 17:00:00'];
		foreach ([true, false] as $bSimulate) {
			$sRefusal = $this->refusal('UserRequest', $this->iRequest, ['workorders_list' => [$aBad + ['team_id' => $iTeam], $aBad]], $bSimulate);
			$this->assertStringContainsString("In 'workorders_list', new row 2 (WorkOrder)", $sRefusal);
			$this->assertStringContainsString('(team_id)', $sRefusal);
			$this->assertStringNotContainsString('new row 1', $sRefusal);
		}
		ObjectUpdate::execute('UserRequest', $this->iRequest, ['workorders_list' => [$aBad + ['team_id' => $iTeam]]], false);
		$this->assertSame(1, MetaModel::GetObject('UserRequest', $this->iRequest)->Get('workorders_list')->Count());

		// On a create the key to the object is not there yet, and that is no fault of the row.
		$aPc = ['name' => $this->sTag, 'org_id' => $this->iOrg];
		$this->assertTrue(ToolOutput::Decode(ObjectCreate::execute('PC', $aPc + ['physicalinterface_list' => [['name' => 'eth0']]], false))['valid']);
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage("In 'physicalinterface_list', new row 1");
		ObjectCreate::execute('PC', $aPc + ['physicalinterface_list' => [['comment' => 'no name']]]);
	}

	/** R35-8: a team's list is a condition on the team, which a new request does not show. */
	public function testATeamDoesNotListARequestThatHidesItsTeam(): void
	{
		$iTeam = (int)$this->createObject('Team', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$this->store('Ticket', $this->iHiding, 'team_id', $iTeam);
		$this->assertSame(1, MetaModel::GetObject('Team', $iTeam)->Get('tickets_list')->Count(), 'the premise: it is stored');

		$this->assertSame([], $this->served('Team', $iTeam, 'tickets_list'));
		$this->assertSame([], (array)ToolOutput::Decode(ObjectUpdate::execute('Team', $iTeam, ['tickets_list' => []], false))['changes'], 'the list as it was read changes nothing');
		$this->assertEquals($iTeam, MetaModel::GetObject('UserRequest', $this->iHiding)->Get('team_id'));
	}

	/** R35-7: the schema advises no write that would be refused. */
	public function testTheHintSaysWhatEachListTakes(): void
	{
		$fHint = static fn (string $sClass, string $sAttCode): string => (new ReflectionMethod(AttributeDescription::class, 'linkSetHint'))
			->invoke(null, MetaModel::GetAttributeDef($sClass, $sAttCode));

		$this->assertStringStartsWith('Not written from this object.', $fHint('Team', 'tickets_list'));
		$this->assertStringStartsWith('Only accepts additions', $fHint('Location', 'person_list'));
		$this->assertStringNotContainsString('complete list', $fHint('Person', 'tickets_list'));
		$this->assertStringContainsString('one left out is removed', $fHint('PC', 'physicalinterface_list'));
	}

	/** R35-9: the key's name is not given where the operator excluded it. */
	public function testHowToAttachDoesNotNameAnExcludedKey(): void
	{
		$oAttDef = MetaModel::GetAttributeDef('UserRequest', 'related_request_list');
		$this->assertStringContainsString('parent_request_id', AttachOnlySet::HowToAttach($oAttDef));
		$this->exclude(['UserRequest' => ['parent_request_id']]);
		$this->assertStringNotContainsString('parent_request_id', AttachOnlySet::HowToAttach($oAttDef));
	}
}
