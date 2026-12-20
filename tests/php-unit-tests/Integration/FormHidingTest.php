<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectFindByName;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGetDocument;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectHistory;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\PortalList;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Combodo\iTop\Service\Events\EventService;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * A field the object's own form hides is absent from that object and never matches, sorts or groups there
 * (doc/adr/0004, Amendment 3). A stock request hides its agent while it is new: two requests share an agent, one
 * new and one assigned, and only the assigned one shows it.
 */
class FormHidingTest extends ItopDataTestCaseAlias
{
	private int $iNew;
	private int $iAssigned;
	private int $iAgent;
	private string $sAgentName;
	private string $sSuffix;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest') || !FormHiding::MayBeHiddenByState('UserRequest', 'agent_id')) {
			$this->markTestSkipped('Needs a request whose lifecycle hides its agent in some state, as the stock one does while new.');
		}
		$this->sSuffix = bin2hex(random_bytes(4));
		$iOrg = (int)$this->CreateOrganization('Hidden '.$this->sSuffix)->GetKey();
		$iCaller = (int)$this->CreatePerson(1, $iOrg)->GetKey();
		$oAgent = $this->CreatePerson(2, $iOrg);
		$this->iAgent = (int)$oAgent->GetKey();
		$this->sAgentName = (string)$oAgent->Get('name');
		$this->iNew = $this->request($iOrg, $iCaller, 'new');
		$this->iAssigned = $this->request($iOrg, $iCaller, 'assigned');
	}

	protected function tearDown(): void
	{
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, Settings::DEFAULT_MAX_OBJECTS_CHECKED);
		RequestScope::Close();
		parent::tearDown();
	}

	/** A request in the given state with the agent set, as data written outside this channel can hold. */
	private function request(int $iOrg, int $iCaller, string $sStatus): int
	{
		$iId = (int)$this->CreateUserRequest(random_int(100, 99999), ['org_id' => $iOrg, 'caller_id' => $iCaller, 'title' => 'Hidden '.$this->sSuffix])->GetKey();
		\CMDBSource::Query('UPDATE '.MetaModel::DBGetTable('Ticket')." SET agent_id = {$this->iAgent} WHERE id = {$iId}");
		\CMDBSource::Query('UPDATE '.MetaModel::DBGetTable('UserRequest')." SET status = '{$sStatus}' WHERE id = {$iId}");

		return $iId;
	}

	/** @return array<int, int> */
	private static function ids(array $aOut): array
	{
		$aIds = array_map(static fn (array $aRow): int => (int)$aRow['id'], $aOut['objects'] ?? []);
		sort($aIds);

		return $aIds;
	}

	public function testAReadLeavesOutTheFieldWhereTheFormHidesIt(): void
	{
		$aNew = ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iNew, 'id, status, agent_id, agent_id_friendlyname'));
		$aNew = $aNew['object'] ?? $aNew;
		$this->assertArrayNotHasKey('agent_id', $aNew, 'a new request does not show its agent');
		$this->assertArrayNotHasKey('agent_id_friendlyname', $aNew, 'nor its agent\'s name, a field of that key');

		$aAssigned = ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iAssigned, 'id, status, agent_id, agent_id_friendlyname'));
		$aAssigned = $aAssigned['object'] ?? $aAssigned;
		$this->assertEquals($this->iAgent, $aAssigned['agent_id'] ?? null, 'an assigned one does');
	}

	/**
	 * The history keeps the changes of a field the form hides now, as the details page's activity panel does: a new
	 * request does not show its solution, and its history still says what the solution was (Amendment 8).
	 */
	public function testTheHistoryKeepsTheChangesOfAHiddenField(): void
	{
		$oNew = MetaModel::GetObject('UserRequest', $this->iNew);
		foreach (['<p>First '.$this->sSuffix.'</p>', '<p>Second</p>'] as $sSolution) {
			$oNew->Set('solution', $sSolution);
			$oNew->DBUpdate();
		}
		$this->assertTrue(FormHiding::HiddenOn($oNew, 'solution'));

		$aOut = ToolOutput::Decode(ObjectHistory::execute('UserRequest', $this->iNew, 'solution'));

		$this->assertSame(2, $aOut['total']);
		$this->assertSame('<p>First '.$this->sSuffix.'</p>', $aOut['entries'][0]['from']);
	}

	/**
	 * A case log the form hides is not in the history: the activity panel leaves its entries out too, and their text is
	 * read from the object, where a read does not serve it (Amendment 8).
	 */
	public function testTheHistoryLeavesOutACaseLogTheFormHides(): void
	{
		$oRequest = MetaModel::GetObject('UserRequest', $this->iAssigned);
		$oRequest->Set('private_log', 'Secret '.$this->sSuffix);
		$oRequest->Set('public_log', 'Open '.$this->sSuffix);
		$oRequest->DBUpdate();
		$fHistory = fn (string $sAttCode = ''): array => ToolOutput::Decode(ObjectHistory::execute('UserRequest', $this->iAssigned, $sAttCode));

		$aShown = $fHistory();
		$this->assertStringContainsString('Secret '.$this->sSuffix, (string)json_encode($aShown), 'shown, the entry is in the history');

		$sListener = EventService::RegisterListener('EVENT_DB_SET_ATTRIBUTES_FLAGS', static function ($oEvent): void {
			$oEvent->Get('object')->AddAttributeFlags('private_log', OPT_ATT_HIDDEN);
		}, 'UserRequest');
		FormHiding::Forget();
		try {
			$aHidden = $fHistory();
			$this->assertNotContains('private_log', array_column($aHidden['entries'], 'attribute'));
			$this->assertStringNotContainsString('Secret '.$this->sSuffix, (string)json_encode($aHidden));
			$this->assertStringContainsString('Open '.$this->sSuffix, (string)json_encode($aHidden), 'the other log stays');
			$this->assertSame($aShown['total'] - 1, $aHidden['total'], 'the total does not tell of it');
			$this->assertCount($aHidden['total'], $aHidden['entries']);

			try {
				$fHistory('private_log');
				$this->fail('a hidden log asked for by name is answered');
			} catch (ToolCallException $e) {
				$this->assertStringStartsWith("Unknown attribute 'private_log' on class 'UserRequest'.", $e->getMessage());
				$this->assertStringNotContainsString("mean 'private_log'", $e->getMessage());
			}
		} finally {
			EventService::UnRegisterListener($sListener);
			FormHiding::Forget();
		}
	}

	/** A hidden field is absent from what a write reports, as from a read: a create named each one as masked (R37-2). */
	public function testTheChangesOfACreateLeaveOutWhatTheFormHides(): void
	{
		$oStored = MetaModel::GetObject('UserRequest', $this->iNew);
		$aFields = ['title' => 'Changes '.$this->sSuffix, 'description' => 'x', 'org_id' => (int)$oStored->Get('org_id'), 'caller_id' => (int)$oStored->Get('caller_id')];
		$aOut = ToolOutput::Decode(ObjectCreate::execute('UserRequest', $aFields, true));
		$aChanges = (array)$aOut['changes'];

		$this->assertSame('Changes '.$this->sSuffix, $aChanges['title'] ?? null);
		foreach (['agent_id', 'team_id', 'close_date'] as $sCode) {
			$this->assertArrayNotHasKey($sCode, $aChanges);
			$this->assertNotContains($sCode, $aOut['defaulted']);
		}
		$oNew = MetaModel::NewObject('UserRequest');
		$this->assertSame([], array_values(array_filter(array_keys($aChanges), static fn (string $sCode): bool => FormHiding::HiddenOn($oNew, $sCode))));
	}

	/** A transition's changes are those of the state it reaches: the agent it assigns is shown there. */
	public function testTheChangesOfATransitionShowWhatItsTargetStateShows(): void
	{
		$oNew = MetaModel::GetObject('UserRequest', $this->iNew);
		$oNew->Set('agent_id', (int)$oNew->Get('caller_id'));

		$this->assertArrayNotHasKey('agent_id', WriteOutcome::Changes($oNew, 'UserRequest'), 'while it stays new');
		$this->assertEquals($oNew->Get('caller_id'), WriteOutcome::Changes($oNew, 'UserRequest', 'ev_assign')['agent_id'] ?? null, 'once assigned');
	}

	/**
	 * A row of a link set is the linked object: it leaves out what a read of that object leaves out (live check of
	 * 2026-12-10, R33-1). The caller's `tickets_list` served a new request's agent.
	 */
	public function testARowOfALinkSetLeavesOutWhatTheLinkedObjectsFormHides(): void
	{
		$iCaller = (int)MetaModel::GetObject('UserRequest', $this->iNew)->Get('caller_id');
		$aAnswers = [
			'a read'   => ToolOutput::Decode(ObjectGet::execute('Person', $iCaller, 'id, tickets_list'))['object'],
			'a search' => ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT Person WHERE id = {$iCaller}", 5, 0, '', 'asc', 'id, tickets_list'))['objects'][0],
		];
		foreach ($aAnswers as $sRoute => $aPerson) {
			$aByStatus = array_column($aPerson['tickets_list'], null, 'status');
			$this->assertEqualsCanonicalizing(['new', 'assigned'], array_keys($aByStatus), "{$sRoute}: both requests are listed");
			$this->assertSame('UserRequest', $aByStatus['new']['finalclass'] ?? null, "{$sRoute}: a row says its class");
			$this->assertArrayNotHasKey('agent_id', $aByStatus['new'], "{$sRoute}: a new request does not show its agent");
			$this->assertEquals($this->iAgent, $aByStatus['assigned']['agent_id'] ?? null, "{$sRoute}: an assigned one does");

			$oNew = MetaModel::GetObject('UserRequest', $this->iNew);
			$aHidden = array_filter(array_keys($aByStatus['new']), static fn (string $sCode): bool => FormHiding::HiddenOn($oNew, $sCode));
			$this->assertSame([], array_values($aHidden), "{$sRoute}: no other hidden column either");
		}
	}

	/**
	 * A caller sends a set back as it was served, so a column the read left out is not one they emptied: iTop copies
	 * every column of the row it is sent onto the link it finds, and the stored value would go without a word.
	 */
	public function testASetWrittenBackKeepsTheColumnsTheReadLeftOut(): void
	{
		$oLink = $this->createObject('lnkContactToTicket', ['ticket_id' => $this->iAssigned, 'contact_id' => $this->iAgent, 'role' => 'Kept '.$this->sSuffix]);
		$iLink = (int)$oLink->GetKey();
		$fRole = static fn (): string => (string)MetaModel::GetObject('lnkContactToTicket', $iLink)->Get('role');

		$sListener = EventService::RegisterListener('EVENT_DB_SET_ATTRIBUTES_FLAGS', static function ($oEvent): void {
			$oEvent->Get('object')->AddAttributeFlags('role', OPT_ATT_HIDDEN);
		}, 'lnkContactToTicket');
		FormHiding::Forget();
		try {
			$aRows = ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iAssigned, 'id, contacts_list'))['object']['contacts_list'];
			$this->assertCount(1, $aRows);
			$this->assertArrayNotHasKey('role', $aRows[0], 'the link\'s form hides its role');

			// With one more contact, so that the set is written.
			$iOther = (int)MetaModel::GetObject('UserRequest', $this->iAssigned)->Get('caller_id');
			$aFields = ['contacts_list' => [...$aRows, ['contact_id' => $iOther]]];
			foreach ([true, false] as $bSimulate) {
				$sOut = (string)json_encode(ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iAssigned, $aFields, $bSimulate)));
				$this->assertStringNotContainsString('Kept '.$this->sSuffix, $sOut, 'what is kept is not reported');
				$this->assertSame('Kept '.$this->sSuffix, $fRole(), $bSimulate ? 'a rehearsal' : 'a write');
			}
			$this->assertSame(2, MetaModel::GetObject('UserRequest', $this->iAssigned)->Get('contacts_list')->Count(), 'the other contact was added');
		} finally {
			EventService::UnRegisterListener($sListener);
			FormHiding::Forget();
		}

		// Shown again, the column is the caller's to empty.
		ObjectUpdate::execute('UserRequest', $this->iAssigned, ['contacts_list' => [['contact_id' => $this->iAgent, 'role' => '']]], false);
		$this->assertSame('', $fRole());
	}

	/** The same for a column the operator excluded, which no read serves either. */
	public function testASetWrittenBackKeepsAnExcludedColumn(): void
	{
		$iLink = (int)$this->createObject('lnkContactToTicket', ['ticket_id' => $this->iAssigned, 'contact_id' => $this->iAgent, 'role' => 'Kept '.$this->sSuffix])->GetKey();
		$oConfig = MetaModel::GetConfig();
		$aBefore = $oConfig->GetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, []);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, ['lnkContactToTicket' => ['role']]);
		ExclusionPolicy::Forget();
		try {
			$aRows = ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iAssigned, 'id, contacts_list'))['object']['contacts_list'];
			$this->assertArrayNotHasKey('role', $aRows[0], 'the premise: excluded');
			$iOther = (int)MetaModel::GetObject('UserRequest', $this->iAssigned)->Get('caller_id');
			ObjectUpdate::execute('UserRequest', $this->iAssigned, ['contacts_list' => [['contact_id' => $iOther], ...$aRows]], false);
		} finally {
			$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aBefore);
			ExclusionPolicy::Forget();
		}
		$this->assertSame('Kept '.$this->sSuffix, (string)MetaModel::GetObject('lnkContactToTicket', $iLink)->Get('role'));
		$this->assertSame(2, MetaModel::GetObject('UserRequest', $this->iAssigned)->Get('contacts_list')->Count());
	}

	public function testAFilterMatchesOnlyWhereTheFieldIsShown(): void
	{
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['agent_id' => $this->iAgent, 'title' => 'Hidden '.$this->sSuffix], 10));
		$this->assertSame([$this->iAssigned], self::ids($aOut));
		$this->assertSame(1, $aOut['total']);
	}

	/**
	 * "Unassigned" is `agent_id = 0` in iTop, and a new request, which hides its agent, is what the question is about
	 * (review 2026-12-10, R32-3). Both requests hold an agent: the one that hides it reads as having none.
	 */
	public function testAHiddenKeyReadsAsNoneLikeAnEmptyOne(): void
	{
		$sMine = "title = 'Hidden {$this->sSuffix}'";
		$aFilter = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['agent_id' => 0, 'title' => 'Hidden '.$this->sSuffix], 10));
		$this->assertSame([$this->iNew], self::ids($aFilter), 'a filter on no agent');
		foreach (['UserRequest', 'Ticket'] as $sClass) {
			$this->assertSame([$this->iNew], self::ids(ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT {$sClass} WHERE {$sMine} AND agent_id = 0", 10))), "{$sClass}: OQL");
			$this->assertSame([$this->iNew], self::ids(ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT {$sClass} WHERE {$sMine} AND agent_id != {$this->iAgent}", 10))), "{$sClass}: not this agent");
			$this->assertSame(1, ToolOutput::Decode(ObjectCount::execute('', [], "SELECT {$sClass} WHERE {$sMine} AND agent_id = 0"))['total'], "{$sClass}: a count");
		}
	}

	/** A text the state hides reads as the empty text, whatever is stored. */
	public function testAHiddenTextReadsAsEmpty(): void
	{
		if (!FormHiding::MayBeHiddenByState('UserRequest', 'solution')) {
			$this->markTestSkipped('No state hides the solution on this datamodel.');
		}
		\CMDBSource::Query('UPDATE '.MetaModel::DBGetTable('UserRequest')." SET solution = 'Kept {$this->sSuffix}' WHERE id = {$this->iNew}");
		$this->assertSame(0, ToolOutput::Decode(ObjectCount::execute('', [], "SELECT UserRequest WHERE id = {$this->iNew} AND solution LIKE 'Kept%'"))['total']);
		$this->assertSame(1, ToolOutput::Decode(ObjectCount::execute('', [], "SELECT UserRequest WHERE id = {$this->iNew} AND solution = ''"))['total']);
	}

	public function testAnOqlConditionAndAJoinMatchOnlyWhereTheFieldIsShown(): void
	{
		$aWhere = ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT UserRequest WHERE agent_id = {$this->iAgent} AND title = 'Hidden {$this->sSuffix}'", 10));
		$this->assertSame([$this->iAssigned], self::ids($aWhere), 'a condition');

		$aOr = ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT UserRequest WHERE title = 'Hidden {$this->sSuffix}' AND (agent_id = {$this->iAgent} OR id = 0)", 10));
		$this->assertSame([$this->iAssigned], self::ids($aOr), 'inside an OR');

		$aJoin = ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT UserRequest AS t JOIN Person AS p ON t.agent_id = p.id WHERE p.id = {$this->iAgent} AND t.title = 'Hidden {$this->sSuffix}'", 10));
		$this->assertSame([$this->iAssigned], self::ids($aJoin), 'a join over the key');

		$aNested = ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT Person WHERE id = {$this->iAgent} AND id IN (SELECT UserRequest AS t JOIN Person AS p ON t.agent_id = p.id WHERE t.id = {$this->iNew})", 10));
		$this->assertSame([], self::ids($aNested), 'a sub-query does not read the agent of the new request');
	}

	public function testACountAndAGroupReadTheHiddenValueAsEmpty(): void
	{
		$aCount = ToolOutput::Decode(ObjectCount::execute('UserRequest', ['agent_id' => $this->iAgent, 'title' => 'Hidden '.$this->sSuffix]));
		$this->assertSame(1, $aCount['total']);

		$aGroups = ToolOutput::Decode(ObjectCount::execute('UserRequest', ['title' => 'Hidden '.$this->sSuffix], '', ['agent_id']));
		$aByAgent = [];
		foreach ($aGroups['groups'] as $aGroup) {
			$aByAgent[(string)json_encode($aGroup['value']['agent_id'])] = $aGroup['count'];
		}
		ksort($aByAgent);
		$this->assertEquals(['0' => 1, (string)$this->iAgent => 1], $aByAgent, 'the new request is grouped as having no agent');
	}

	/** @return array<string, int> The count of each group, by its values as JSON. */
	private static function groups(array $aOut): array
	{
		$aCounts = [];
		foreach ($aOut['groups'] as $aGroup) {
			$sKey = (string)json_encode(array_values($aGroup['value']));
			self::assertArrayNotHasKey($sKey, $aCounts, 'one group per value');
			$aCounts[$sKey] = $aGroup['count'];
		}
		ksort($aCounts);

		return $aCounts;
	}

	/**
	 * Live review 2026-12-10, R32-1: the state that hides a ticket's agent is declared below Ticket, and a count of Ticket
	 * by agent failed.
	 */
	public function testAParentClassIsGroupedByAFieldTheStatesOfItsChildrenHide(): void
	{
		$iOrg = (int)MetaModel::GetObject('UserRequest', $this->iNew)->Get('org_id');
		// Two more, which show their agent and have none stored, as 0 and as NULL: in the same group as the one that hides it.
		foreach (['0', 'NULL'] as $sNone) {
			\CMDBSource::Query('UPDATE '.MetaModel::DBGetTable('Ticket')." SET agent_id = {$sNone} WHERE id = ".$this->request($iOrg, (int)MetaModel::GetObject('UserRequest', $this->iNew)->Get('caller_id'), 'assigned'));
		}

		foreach (['Ticket', 'UserRequest'] as $sClass) {
			$aFilter = ['title' => 'Hidden '.$this->sSuffix];
			$aOut = ToolOutput::Decode(ObjectCount::execute($sClass, $aFilter, '', ['agent_id']));
			$this->assertSame(4, $aOut['total'], $sClass);
			$this->assertSame(['[0]' => 3, "[{$this->iAgent}]" => 1], self::groups($aOut), $sClass);
			$this->assertSame([3, 1], array_column($aOut['groups'], 'count'), "{$sClass}: largest first");

			$aOut = ToolOutput::Decode(ObjectCount::execute($sClass, $aFilter, '', ['org_id', 'agent_id']));
			$this->assertSame(["[{$iOrg},0]" => 3, "[{$iOrg},{$this->iAgent}]" => 1], self::groups($aOut), "{$sClass}: beside a field no state hides");

			$aOut = ToolOutput::Decode(ObjectCount::execute($sClass, $aFilter, '', ['agent_id', 'close_date']));
			$this->assertSame(['[0,null]' => 3, "[{$this->iAgent},null]" => 1], self::groups($aOut), "{$sClass}: two fields a state hides");
		}
	}

	/** Live review 2026-12-10, R32-2: no union was answered, so none had been held to the form through the tools. */
	public function testAUnionMatchesSortsAndGroupsOnlyWhereTheFieldIsShown(): void
	{
		$sTitle = "title = 'Hidden {$this->sSuffix}'";
		$aHeld = [
			'the same class'     => "SELECT UserRequest AS a WHERE a.{$sTitle} AND a.agent_id = {$this->iAgent} UNION SELECT UserRequest AS b WHERE b.{$sTitle} AND b.agent_id = {$this->iAgent}",
			'two kinds of ticket' => "SELECT Change AS a WHERE a.{$sTitle} UNION SELECT UserRequest AS b WHERE b.{$sTitle} AND b.agent_id = {$this->iAgent}",
			'a join in a branch' => "SELECT UserRequest AS a WHERE a.id = 0 UNION SELECT UserRequest AS b JOIN Person AS p ON b.agent_id = p.id WHERE b.{$sTitle} AND p.name = '{$this->sAgentName}'",
		];
		foreach ($aHeld as $sWhat => $sOql) {
			$aOut = ToolOutput::Decode(ObjectSearchByOQL::execute($sOql, 10));
			$this->assertSame([$this->iAssigned], self::ids($aOut), $sWhat);
			$this->assertSame(1, $aOut['total'], $sWhat);
			$this->assertSame(1, ToolOutput::Decode(ObjectCount::execute('', [], $sOql))['total'], $sWhat);
		}

		// Both requests, under another alias in the second branch, and one of them in both branches.
		$sBoth = "SELECT Change AS a WHERE a.{$sTitle} UNION SELECT UserRequest AS b WHERE b.{$sTitle} UNION SELECT UserRequest AS c WHERE c.id = {$this->iNew}";
		foreach (['asc', 'desc'] as $sDirection) {
			$aOut = ToolOutput::Decode(ObjectSearchByOQL::execute($sBoth, 10, 0, 'agent_id', $sDirection));
			$this->assertSame([$this->iAssigned, $this->iNew], array_map(static fn (array $aRow): int => (int)$aRow['id'], $aOut['objects']), $sDirection);
			$this->assertSame(2, $aOut['total']);
		}
		$this->assertSame(['[0]' => 1, "[{$this->iAgent}]" => 1], self::groups(ToolOutput::Decode(ObjectCount::execute('', [], $sBoth, ['agent_id']))));
	}

	public function testASortPutsWhereTheFieldIsHiddenLast(): void
	{
		foreach (['asc', 'desc'] as $sDirection) {
			$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['title' => 'Hidden '.$this->sSuffix], 10, 0, 'agent_id', $sDirection));
			$aOrder = array_map(static fn (array $aRow): int => (int)$aRow['id'], $aOut['objects']);
			$this->assertSame([$this->iAssigned, $this->iNew], $aOrder, $sDirection);
			$this->assertSame(2, $aOut['total']);

			$aSecond = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['title' => 'Hidden '.$this->sSuffix], 1, 1, 'agent_id', $sDirection));
			$this->assertSame([$this->iNew], self::ids($aSecond), 'paged: the hidden one is on the next page');
		}
	}

	public function testAFindByNameDoesNotMatchTheHiddenAgentsName(): void
	{
		$aOut = ToolOutput::Decode(ObjectFindByName::execute('"'.$this->sAgentName.'"', 'UserRequest', 50, 'id, title'));
		$aMine = array_values(array_intersect(self::ids($aOut), [$this->iNew, $this->iAssigned]));
		$this->assertSame([$this->iAssigned], $aMine);
	}

	/**
	 * The portal's search over a list that shows the agent. The stock lists show no column a state hides, so the search is
	 * put on a query of the test's own, whose own condition on the agent must stay as it was written.
	 */
	public function testThePortalsSearchDoesNotLookInAHiddenColumn(): void
	{
		$sOwn = "SELECT UserRequest AS r WHERE r.title = 'Hidden {$this->sSuffix}' AND r.agent_id = {$this->iAgent}";
		$oAddSearch = new \ReflectionMethod(PortalList::class, 'addSearch');
		foreach ([$sOwn, "{$sOwn} UNION ".str_replace(['AS r', 'r.'], ['AS q', 'q.'], $sOwn)] as $sOql) {
			$oQuery = \DBSearch::FromOQL($sOql);
			$oAddSearch->invoke(null, $oQuery, 'UserRequest', ['title', 'agent_id'], 'Hidden');
			$this->assertSame(2, (new \DBObjectSet($oQuery))->Count(), 'a word of a shown column finds both, and the list\'s own condition is not rewritten');

			$oQuery = \DBSearch::FromOQL($sOql);
			$oAddSearch->invoke(null, $oQuery, 'UserRequest', ['title', 'agent_id'], '"'.$this->sAgentName.'"');
			$oSet = new \DBObjectSet($oQuery);
			$this->assertSame(1, $oSet->Count(), 'the agent\'s name finds only the request that shows its agent');
			$this->assertSame($this->iAssigned, (int)$oSet->Fetch()->GetKey());
		}
	}

	public function testAClassWhosePhpDecidesItsFlagsIsStillSearched(): void
	{
		if (!FormHiding::DecidedInPhp('Person')) {
			$this->markTestSkipped('Person decides no flag in PHP on this iTop.');
		}
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('Person', ['name' => $this->sAgentName], 10, 0, 'name'));
		$this->assertContains($this->iAgent, self::ids($aOut), 'its objects are asked one by one, and this one hides nothing');
		$aGroups = ToolOutput::Decode(ObjectCount::execute('Person', ['name' => $this->sAgentName], '', ['org_id']));
		$this->assertSame(1, array_sum(array_column($aGroups['groups'], 'count')));
	}

	/** The database finds Hélène for "Helene", and the check of each person kept only what PHP compared (R32-4). */
	public function testAPersonIsFoundByNameWithoutTheAccents(): void
	{
		$iOrg = (int)MetaModel::GetObject('Person', $this->iAgent)->Get('org_id');
		$iPerson = (int)$this->createObject('Person', ['name' => 'Lefèvre'.$this->sSuffix, 'first_name' => 'Hélène', 'org_id' => $iOrg])->GetKey();
		foreach (['Lefèvre', 'Lefevre', 'lefevre'] as $sTyped) {
			$this->assertSame([$iPerson], self::ids(ToolOutput::Decode(ObjectFindByName::execute('helene '.$sTyped.$this->sSuffix, 'Person', 10))), $sTyped);
		}
	}

	/**
	 * A list of people is sorted even when no sort is asked, and Person decides its flags in PHP: the page was cut out of
	 * the whole table, photos included (R32-6).
	 */
	public function testAPageOfPeopleDoesNotLoadThemAllNorTheirPhotos(): void
	{
		if (!FormHiding::DecidedInPhp('Person')) {
			$this->markTestSkipped('Person decides no flag in PHP on this iTop.');
		}
		$iTop = 1 + (int)\CMDBSource::QueryToScalar('SELECT MAX(id) FROM `'.MetaModel::DBGetTable('Contact').'`');
		foreach (['Contact', 'Person'] as $sOrigin) {
			$sTable = MetaModel::DBGetTable($sOrigin);
			$aColumns = array_diff(array_column(\CMDBSource::QueryToArray("SHOW COLUMNS FROM `{$sTable}`"), 'Field'), ['id']);
			$sInto = '`'.implode('`, `', $aColumns).'`';
			$sFrom = str_replace('`picture_data`', "REPEAT('x', 100000)", $sInto);
			for ($i = 0; $i < 450; $i++) {
				\CMDBSource::Query("INSERT INTO `{$sTable}` (`id`, {$sInto}) SELECT ".($iTop + $i).", {$sFrom} FROM `{$sTable}` WHERE `id` = {$this->iAgent}");
			}
		}

		$oAll = new \DBObjectSet(\DBObjectSearch::FromOQL('SELECT Person'), ['name' => true, 'id' => true]);
		$aAll = [];
		while ($oPerson = $oAll->Fetch()) {
			$aAll[] = (int)$oPerson->GetKey();
		}
		unset($oAll, $oPerson);
		// The first page, one past the first chunk, and the last one.
		foreach ([0, 230, count($aAll) - 3] as $iOffset) {
			gc_collect_cycles();
			memory_reset_peak_usage();
			$iBefore = memory_get_usage();
			$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('Person', [], 5, $iOffset, 'name', 'asc', 'id, name'));
			$this->assertLessThan(20 * 1048576, memory_get_peak_usage() - $iBefore, "offset {$iOffset}: 450 photos of 100 kB are 43 MB");
			$this->assertSame(array_slice($aAll, $iOffset, 5), array_map(static fn (array $aRow): int => (int)$aRow['id'], $aOut['objects']), "offset {$iOffset}");
			$this->assertSame(count($aAll), $aOut['total']);
		}
	}

	/** A file is a field of its object: the document tool does not serve one the object's form hides (R32-5). */
	public function testAFileTheFormHidesIsNotServed(): void
	{
		if (!MetaModel::IsValidClass('DocumentFile')) {
			$this->markTestSkipped('Needs DocumentFile.');
		}
		$iOrg = (int)MetaModel::GetObject('Person', $this->iAgent)->Get('org_id');
		$iDocument = (int)$this->createObject('DocumentFile', [
			'name' => 'File '.$this->sSuffix, 'org_id' => $iOrg, 'file' => new \ormDocument('Kept '.$this->sSuffix, 'text/plain', 'kept.txt'),
		])->GetKey();
		$this->assertStringContainsString('Kept '.$this->sSuffix, (string)json_encode(ObjectGetDocument::execute('DocumentFile', $iDocument, 'file')), 'the premise: served where shown');

		// iTop's own way to add flags to a class: a listener on the event its GetAttributeFlags() fires.
		$sListener = EventService::RegisterListener('EVENT_DB_SET_ATTRIBUTES_FLAGS', static function ($oEvent): void {
			$oEvent->Get('object')->AddAttributeFlags('file', OPT_ATT_HIDDEN);
		}, 'DocumentFile');
		FormHiding::Forget();
		try {
			ObjectGetDocument::execute('DocumentFile', $iDocument, 'file');
			$this->fail('the form hides the file');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('carries no document', $e->getMessage(), 'answered as an empty one is');
		} finally {
			EventService::UnRegisterListener($sListener);
			FormHiding::Forget();
		}
	}

	/**
	 * Stock iTop's OAuth 2 clients: the parent class hides `authorization_state` through a listener that iTop's own
	 * GetAttributeFlags() asks, no class overrides that method, and every client below inherits it.
	 */
	public function testAFieldAParentClassHidesByAListenerIsNotMatchedOnAChild(): void
	{
		if (!MetaModel::IsValidClass('GitHubOauth2Client')) {
			$this->markTestSkipped('Needs combodo-oauth2-client.');
		}
		$sState = 'state-'.$this->sSuffix;
		$iClient = (int)$this->createObject('GitHubOauth2Client', [
			'name' => 'Client '.$this->sSuffix, 'provider' => 'GitHub', 'client_id' => 'id', 'client_secret' => 'not-a-secret', 'authorization_state' => $sState,
		])->GetKey();
		$this->assertSame($sState, (string)MetaModel::GetObject('GitHubOauth2Client', $iClient)->Get('authorization_state'), 'the premise: the client holds it');

		foreach (['GitHubOauth2Client', 'Oauth2Client'] as $sClass) {
			$this->assertTrue(FormHiding::DecidedInPhp($sClass), $sClass);

			$aByName = ToolOutput::Decode(ObjectSearchByClass::execute($sClass, ['name' => 'Client '.$this->sSuffix], 10, 0, '', 'asc', 'id, name, authorization_state'));
			$this->assertSame([$iClient], self::ids($aByName), "{$sClass}: found by a field it shows");
			$this->assertArrayNotHasKey('authorization_state', $aByName['objects'][0], "{$sClass}: the hidden field is not served");

			$this->assertSame([], self::ids(ToolOutput::Decode(ObjectSearchByClass::execute($sClass, ['authorization_state' => $sState], 10))), "{$sClass}: a filter");
			$this->assertSame([], self::ids(ToolOutput::Decode(ObjectSearchByOQL::execute("SELECT {$sClass} WHERE authorization_state LIKE 'state-%'", 10))), "{$sClass}: OQL, by its first letters");
			$this->assertSame(0, ToolOutput::Decode(ObjectCount::execute($sClass, ['authorization_state' => $sState]))['total'], "{$sClass}: a count");

			$aGroups = ToolOutput::Decode(ObjectCount::execute($sClass, ['name' => 'Client '.$this->sSuffix], '', ['authorization_state']));
			$this->assertSame([''], array_map(static fn (array $aGroup): mixed => $aGroup['value']['authorization_state'], $aGroups['groups']), "{$sClass}: a group reads it as empty");
		}

		// A union returns its rows under the first branch's alias: the second branch's condition is held all the same.
		$sUnion = "SELECT GitHubOauth2Client AS a WHERE a.id = 0 UNION SELECT GitHubOauth2Client AS b WHERE b.%s";
		foreach (["authorization_state LIKE 'state-%'" => [], "name = 'Client {$this->sSuffix}'" => [$iClient]] as $sCondition => $aFound) {
			$sOql = sprintf($sUnion, $sCondition);
			$this->assertSame($aFound, self::ids(ToolOutput::Decode(ObjectSearchByOQL::execute($sOql, 10))), $sOql);
			$this->assertSame(count($aFound), ToolOutput::Decode(ObjectCount::execute('', [], $sOql))['total'], $sOql);
		}
		$this->assertSame([], self::ids(ToolOutput::Decode(ObjectFindByName::execute($sState, 'GitHubOauth2Client', 10))), 'a find by name');
		$this->assertSame([$iClient], self::ids(ToolOutput::Decode(ObjectFindByName::execute('"Client '.$this->sSuffix.'"', 'GitHubOauth2Client', 10))), 'found by its name');
	}

	public function testTheOperatorSetsHowManyObjectsOneCallChecks(): void
	{
		if (!FormHiding::DecidedInPhp('Person')) {
			$this->markTestSkipped('Person decides no flag in PHP on this iTop.');
		}
		$iOrg = (int)MetaModel::GetObject('Person', $this->iAgent)->Get('org_id');
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, 1);
		try {
			ObjectSearchByClass::execute('Person', ['org_id' => $iOrg], 10);
			$this->fail('two people match, one may be checked');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('mcp_max_objects_checked', $e->getMessage());
		}

		$iOther = (int)$this->CreatePerson(3, $iOrg)->GetKey();
		$sUnion = "SELECT Person AS a WHERE a.name != '' AND a.id = {$this->iAgent} UNION SELECT Person AS b WHERE b.name != '' AND b.id = {$iOther}";
		try {
			ObjectSearchByOQL::execute($sUnion, 10);
			$this->fail('one person in each branch, one may be checked in the call');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('mcp_max_objects_checked', $e->getMessage());
		}
		MetaModel::GetObject('Person', $iOther)->DBDelete();

		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, 2);
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('Person', ['org_id' => $iOrg], 10));
		$this->assertSame(2, $aOut['total'], 'raised, the same search is answered');

		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, 'many');
		$this->assertSame(Settings::DEFAULT_MAX_OBJECTS_CHECKED, FormHiding::MostChecked(), 'a malformed value reads as the default');
	}
}
