<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAllowedValues;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * `core_object_allowed_values` and the lists a refusal carries (ADR 0027), on the stock `UserRequest.agent_id`, which
 * the datamodel narrows to the members of the ticket's team.
 */
class ObjectAllowedValuesTest extends ItopDataTestCaseAlias
{
	private string $sSuffix;
	private int $iOrg;
	private int $iTeam;
	private int $iEmptyTeam;
	private int $iAlder;
	private int $iOutsider;
	private int $iTicket;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['Person', 'Team', 'lnkPersonToTeam', 'UserRequest', 'CustomerContract', 'Service'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}

		AllowedValues::Forget();
		$this->sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('Tool '.$this->sSuffix)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->iEmptyTeam = (int)$this->createObject('Team', ['name' => 'Empty '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		foreach (['Alder', 'Birch'] as $sName) {
			$iPerson = (int)$this->createObject('Person', ['first_name' => $sName, 'name' => 'Member'.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
			$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $iPerson]);
			if ($sName === 'Alder') {
				$this->iAlder = $iPerson;
			}
		}
		$this->iOutsider = (int)$this->createObject('Person', ['first_name' => 'Elm', 'name' => 'Outsider'.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
		// The organisation's delivery model is what the datamodel filters teams by (team_id's own filter).
		if (MetaModel::IsValidClass('DeliveryModel') && MetaModel::IsValidClass('lnkDeliveryModelToContact')) {
			$iModel = (int)$this->createObject('DeliveryModel', ['name' => 'Model '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
			foreach ([$this->iTeam, $this->iEmptyTeam] as $iAnyTeam) {
				$this->createObject('lnkDeliveryModelToContact', ['deliverymodel_id' => $iModel, 'contact_id' => $iAnyTeam]);
			}
			$oOrg = MetaModel::GetObject('Organization', $this->iOrg);
			$oOrg->Set('deliverymodel_id', $iModel);
			$oOrg->DBUpdate();
		}
		$this->iTicket = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrg, 'team_id' => $this->iTeam])->GetKey();
		$this->exclude([]);
	}

	protected function tearDown(): void
	{
		$this->exclude([]);
		AllowedValues::Forget();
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

	/** @return array<string, mixed> */
	private function ask(array $aArgs): array
	{
		return ToolOutput::Decode(ObjectAllowedValues::execute(...$aArgs));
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

	public function testAnExistingTicketOffersItsTeamsMembersAndNamesTheirClass(): void
	{
		$aAnswer = $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket, 'stimulus' => 'ev_assign']);

		$this->assertSame('Person', $aAnswer['targetClass']);
		$this->assertSame(2, $aAnswer['total']);
		$this->assertFalse($aAnswer['more']);
		$this->assertContains($this->iAlder, array_column($aAnswer['values'], 'id'));
		$this->assertNotContains($this->iOutsider, array_column($aAnswer['values'], 'id'));
		$this->assertSame('Alder Member'.$this->sSuffix, $aAnswer['values'][0]['friendlyname']);
	}

	/**
	 * A new request hides its team and its agent, and the agents are the team's: the list told which team it holds, also
	 * to an account that may not assign it (doc/adr/0004, Amendment 5; R37-1).
	 */
	public function testAKeyTheFormHidesIsNotListedWhateverTheHiddenTeam(): void
	{
		$iOther = (int)$this->CreateUserRequest(2, ['org_id' => $this->iOrg, 'team_id' => $this->iEmptyTeam])->GetKey();
		$iNone = (int)$this->CreateUserRequest(3, ['org_id' => $this->iOrg])->GetKey();
		$aRefusals = [];
		foreach ([$this->iTicket, $iOther, $iNone] as $iTicket) {
			$aRefusals[] = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_id', $iTicket));
		}
		$this->assertCount(1, array_unique($aRefusals), 'the same words whatever the request holds');
		$this->assertStringContainsString('stimulus', $aRefusals[0], 'it says how to ask');
		$this->assertStringNotContainsString('Alder', $aRefusals[0]);

		$oTicket = MetaModel::GetObject('UserRequest', $this->iTicket);
		$oTicket->Set('agent_id', $this->iOutsider);
		$this->assertSame('', AllowedValues::ChoicesFor(ObjectAccess::Current(), $oTicket, ['agent_id']), 'nor does a refusal list them');
	}

	public function testAnAssignedTicketStillListsItsTeamsMembers(): void
	{
		\CMDBSource::Query('UPDATE '.MetaModel::DBGetTable('UserRequest')." SET status = 'assigned' WHERE id = {$this->iTicket}");

		$this->assertSame(2, $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket])['total'], 'its form shows both fields');
	}

	/** The filter of a parent leaves out the object itself by its `id`, which is no attribute and was answered as unknown (R37-3). */
	public function testAKeyWhoseFilterReadsTheObjectsOwnIdIsListed(): void
	{
		$sFilter = (string)MetaModel::GetAttributeDef('UserRequest', 'parent_request_id')->GetValuesDef()->GetFilterExpression();
		$this->assertStringContainsString(':this->id', $sFilter, 'the stock filter');
		$oOther = $this->CreateUserRequest(4, ['org_id' => $this->iOrg]);
		$iOther = (int)$oOther->GetKey();
		$sRef = (string)$oOther->GetRawName();
		$sOwnRef = (string)MetaModel::GetObject('UserRequest', $this->iTicket)->GetRawName();

		$fIds = fn (array $aArgs): array => array_column($this->ask(['class' => 'UserRequest', 'attribute' => 'parent_request_id'] + $aArgs)['values'], 'id');
		$this->assertSame([$iOther], $fIds(['id' => $this->iTicket, 'contains' => $sRef]), 'another request');
		$this->assertSame([], $fIds(['id' => $this->iTicket, 'contains' => $sOwnRef]), 'not the request itself');
		$this->assertSame([$iOther], $fIds(['values' => ['org_id' => $this->iOrg], 'contains' => $sRef]), 'for a request being created too');
	}

	public function testANewTicketIsAskedByTheFieldsGiven(): void
	{
		$iForeign = (int)$this->CreateOrganization('Elsewhere '.$this->sSuffix)->GetKey();
		$iMine = $this->catalogue('Mine '.$this->sSuffix, $this->iOrg);
		$iTheirs = $this->catalogue('Theirs '.$this->sSuffix, $iForeign);

		$aMine = array_column($this->ask(['class' => 'UserRequest', 'attribute' => 'service_id', 'values' => ['org_id' => $this->iOrg]])['values'], 'id');

		$this->assertContains($iMine, $aMine);
		$this->assertNotContains($iTheirs, $aMine, 'a service offered to another organisation');
	}

	public function testAStimulusFormOffersTheFieldsItPromptsFor(): void
	{
		$aAnswer = $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket, 'stimulus' => 'ev_assign', 'values' => ['team_id' => $this->iTeam]]);
		$this->assertSame(2, $aAnswer['total']);

		$aPending = $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket, 'stimulus' => 'ev_assign', 'values' => ['team_id' => $this->iEmptyTeam]]);
		$this->assertSame([], $aPending['values'], 'a team with no members');
		$this->assertSame($this->iTeam, (int)MetaModel::GetObject('UserRequest', $this->iTicket)->Get('team_id'), 'nothing was saved');
	}

	public function testAFieldTheStateLocksIsRefusedWithoutItsTransition(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_id', $this->iTicket, ['team_id' => $this->iEmptyTeam]));

		$this->assertStringContainsString('cannot be set', $sRefusal);
		$this->assertStringContainsString('team_id', $sRefusal);
	}

	public function testContainsAndLimit(): void
	{
		$this->assertSame(1, $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket, 'stimulus' => 'ev_assign', 'contains' => 'birch'])['total']);

		$aAnswer = $this->ask(['class' => 'UserRequest', 'attribute' => 'agent_id', 'id' => $this->iTicket, 'stimulus' => 'ev_assign', 'limit' => 1]);
		$this->assertSame(1, $aAnswer['total']);
		$this->assertTrue($aAnswer['more']);
	}

	public function testANonKeyAttributeIsRefusedInPlainWords(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'title'));
		$this->assertStringContainsString('not an external key', $sRefusal);
		$this->assertStringContainsString('core_class_schema', $sRefusal);
	}

	public function testAnExcludedTargetClassAnswersAsAnUnknownAttribute(): void
	{
		$sUnknown = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_idx'));
		$this->exclude(['Person']);

		$sExcluded = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_id', $this->iTicket));

		$this->assertSame(str_replace('agent_idx', 'agent_id', preg_replace('/ Did you mean.*$/', '', $sUnknown)), preg_replace('/ Did you mean.*$/', '', $sExcluded));
	}

	public function testAnAccountThatCannotReadTheTargetClassIsRefusedLikeADirectRead(): void
	{
		$sLogin = 'allowed-limited-'.$this->sSuffix;
		$iSelf = (int)$this->CreatePerson(8, $this->iOrg)->GetKey();
		// A portal user reads no Person in the console's sense of a bulk read: stock "Portal user" has no bulk read on Person.
		$iUser = (int)$this->CreateUser($sLogin, self::profileId('Portal user'), 'Allowed-Limited-'.$this->sSuffix.'-1!', $iSelf)->GetKey();
		$this->assertGreaterThan(0, $iUser);
		UserRights::Login($sLogin);
		if (UserRights::IsActionAllowed('Person', UR_ACTION_BULK_READ)) {
			$this->markTestSkipped('This iTop grants a portal user the bulk read of Person.');
		}

		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_id', $this->iTicket));

		$this->assertStringContainsString('Person', $sRefusal);
		$this->assertStringContainsString('may not read', $sRefusal);
	}

	public function testAFilterOverAnExcludedClassGivesNoListAnywhere(): void
	{
		$this->exclude(['lnkPersonToTeam']);

		$sUnknown = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'agent_id', $this->iTicket));
		$this->assertStringStartsWith("Unknown attribute 'agent_id' on class 'UserRequest'.", $sUnknown);

		$sRefusal = $this->refusalOf(fn () => ObjectApplyStimulus::execute('UserRequest', $this->iTicket, 'ev_assign', ['team_id' => $this->iTeam, 'agent_id' => $this->iOutsider]));
		$this->assertStringNotContainsString('core_object_allowed_values', $sRefusal);
		$this->assertStringNotContainsString('Alder', $sRefusal);
	}

	public function testAValueThatBindsTheFilterIsCheckedLikeAWriteBeforeItIsUsed(): void
	{
		$sLogin = 'allowed-org-'.$this->sSuffix;
		$iOtherOrg = (int)$this->CreateOrganization('Foreign '.$this->sSuffix)->GetKey();
		$iSelf = (int)$this->CreatePerson(9, $this->iOrg)->GetKey();
		$iUser = (int)$this->CreateUser($sLogin, self::profileId('Support Agent'), 'Allowed-Org-'.$this->sSuffix.'-1!', $iSelf)->GetKey();
		$oLink = MetaModel::NewObject('URP_UserOrg');
		$oLink->Set('userid', $iUser);
		$oLink->Set('allowed_org_id', $this->iOrg);
		$oLink->DBInsert();
		UserRights::Login($sLogin);

		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'service_id', 0, ['org_id' => $iOtherOrg]));

		$this->assertStringContainsString('cannot be set', $sRefusal);
		$this->assertStringContainsString('org_id', $sRefusal);
	}

	public function testAWrongAgentIsRefusedWithTheTeamsMembers(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectApplyStimulus::execute('UserRequest', $this->iTicket, 'ev_assign', ['team_id' => $this->iTeam, 'agent_id' => $this->iOutsider]));

		$this->assertStringContainsString("'agent_id' accepts", $sRefusal);
		$this->assertStringContainsString((string)$this->iAlder.' (Alder Member'.$this->sSuffix.')', $sRefusal);
		$this->assertStringNotContainsString('Outsider'.$this->sSuffix, $sRefusal);
		$this->assertStringContainsString('core_object_allowed_values', $sRefusal);
	}

	public function testAStimulusMissingItsAgentSaysWhoMayBeChosen(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectApplyStimulus::execute('UserRequest', $this->iTicket, 'ev_assign', ['team_id' => $this->iTeam], true));

		$this->assertStringContainsString("'agent_id' accepts", $sRefusal);
		$this->assertStringContainsString((string)$this->iAlder, $sRefusal);
	}

	public function testNoListAppearsWhenTheKeyIsExcluded(): void
	{
		$this->exclude(['Person']);

		$sRefusal = $this->refusalOf(fn () => ObjectApplyStimulus::execute('UserRequest', $this->iTicket, 'ev_assign', ['team_id' => $this->iTeam, 'agent_id' => $this->iOutsider]));

		$this->assertStringNotContainsString('core_object_allowed_values', $sRefusal);
		$this->assertStringNotContainsString('Alder', $sRefusal);
	}

	private function catalogue(string $sName, int $iCustomer): int
	{
		$iProvider = (int)$this->CreateOrganization('Provider '.$sName)->GetKey();
		$iFamily = (int)$this->createObject('ServiceFamily', ['name' => 'Family '.$sName])->GetKey();
		$iService = (int)$this->createObject('Service', ['name' => 'Service '.$sName, 'org_id' => $iProvider, 'servicefamily_id' => $iFamily, 'status' => 'production'])->GetKey();
		$iContract = (int)$this->createObject('CustomerContract', ['name' => 'Contract '.$sName, 'org_id' => $iCustomer, 'provider_id' => $iProvider])->GetKey();
		$this->createObject('lnkCustomerContractToService', ['customercontract_id' => $iContract, 'service_id' => $iService]);

		return $iService;
	}

	private static function profileId(string $sName): int
	{
		$oSearch = \DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');

		return (int)(new \DBObjectSet($oSearch, [], ['name' => $sName]))->Fetch()->GetKey();
	}
}
