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
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectFindByName;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Core\Tools\PortalList;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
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

	public function testAFilterMatchesOnlyWhereTheFieldIsShown(): void
	{
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['agent_id' => $this->iAgent, 'title' => 'Hidden '.$this->sSuffix], 10));
		$this->assertSame([$this->iAssigned], self::ids($aOut));
		$this->assertSame(1, $aOut['total']);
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
		$this->assertSame([(string)$this->iAgent => 1, 'null' => 1], $aByAgent, 'the new request is grouped as having no agent');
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
			$this->assertSame([null], array_map(static fn (array $aGroup): mixed => $aGroup['value']['authorization_state'], $aGroups['groups']), "{$sClass}: a group reads it as empty");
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

		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, 2);
		$aOut = ToolOutput::Decode(ObjectSearchByClass::execute('Person', ['org_id' => $iOrg], 10));
		$this->assertSame(2, $aOut['total'], 'raised, the same search is answered');

		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_OBJECTS_CHECKED, 'many');
		$this->assertSame(Settings::DEFAULT_MAX_OBJECTS_CHECKED, FormHiding::MostChecked(), 'a malformed value reads as the default');
	}
}
