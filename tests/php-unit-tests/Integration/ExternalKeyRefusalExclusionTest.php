<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, found while fixing R27-HA-1 (doc/adr/0012): a value an external key does not accept was refused
 * with the datamodel's query, so that with `Team` excluded a wrong `agent_id` on a work order answered
 * "... SELECT Person AS p JOIN lnkPersonToTeam AS l ... JOIN Team AS t ... WHERE t.id = :this->team_id", naming the
 * excluded class and attribute. Such a query is no longer said; one that names nothing excluded still is. Since
 * ADR 0012, Amendment 6 a key whose query names something excluded is not set at all, so what these cases see is
 * that one sentence, and the cases that need a value judged keep to queries that name nothing excluded.
 *
 * @group integration
 */
class ExternalKeyRefusalExclusionTest extends ItopDataTestCaseAlias
{
	private int $iOrg;
	private int $iTeam;
	private int $iOutsider;
	private int $iTicket;
	private int $iWorkOrder;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['WorkOrder', 'UserRequest', 'Team', 'lnkPersonToTeam'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}
		foreach (['WorkOrder', 'UserRequest'] as $sClass) {
			$sFilter = (string)MetaModel::GetAttributeDef($sClass, 'agent_id')->GetValuesDef()->GetFilterExpression();
			if (!str_contains($sFilter, 'lnkPersonToTeam') || !str_contains($sFilter, ':this->team_id')) {
				$this->markTestSkipped("{$sClass}.agent_id is not limited to the members of the team on this datamodel.");
			}
		}
		$this->exclude([], []);

		$sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('KeyRefusal '.$sSuffix)->GetKey();
		$iCaller = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->iOutsider = (int)$this->CreatePerson(2, $this->iOrg)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->iTicket = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrg, 'caller_id' => $iCaller])->GetKey();
		// Set by the ORM, so that the transition finds a team and is judged on the agent alone.
		$oTicket = MetaModel::GetObject('UserRequest', $this->iTicket, true, true);
		$oTicket->Set('team_id', $this->iTeam);
		$oTicket->DBUpdate();
		$this->iWorkOrder = (int)$this->createObject('WorkOrder', $this->workOrderFields())->GetKey();
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		parent::tearDown();
	}

	/** @return array<string, array{0: string, 1: string}> Tool => the class it writes. */
	public static function writes(): array
	{
		return [
			'core_object_create'         => ['core_object_create', 'WorkOrder'],
			'core_object_update'         => ['core_object_update', 'WorkOrder'],
			'core_object_bulk_create'    => ['core_object_bulk_create', 'WorkOrder'],
			'core_object_bulk_update'    => ['core_object_bulk_update', 'WorkOrder'],
			'core_object_apply_stimulus' => ['core_object_apply_stimulus', 'UserRequest'],
		];
	}

	/**
	 * The control: without the setting each of the five reaches this refusal, and it says the query.
	 *
	 * @dataProvider writes
	 */
	public function testWithoutTheSettingTheQueryIsQuoted(string $sTool, string $sClass): void
	{
		$sAnswer = $this->answer($sTool, true);

		$this->assertStringContainsString($this->refusal($sClass).' The datamodel limits it to: SELECT Person', $sAnswer);
		$this->assertStringContainsString(':this->team_id', $sAnswer);
	}

	/**
	 * A class the query only joins: the key written and the team stay served, so all five tools reach the refusal of the key.
	 *
	 * @dataProvider writes
	 */
	public function testAQueryThatJoinsAnExcludedClassIsNotQuoted(string $sTool, string $sClass): void
	{
		$this->exclude(['lnkPersonToTeam'], []);

		foreach ([true, false] as $bSimulate) {
			$sAnswer = $this->answer($sTool, $bSimulate);
			if ($sTool === 'core_object_apply_stimulus') {
				// The state it leads to makes the agent mandatory, and a mandatory key of this kind is an excluded mandatory
				// field (ADR 0012, Amendment 6): the transition is refused, in the words of ADR 0004, Amendment 2.
				$this->assertSame(
					"Stimulus 'ev_assign' cannot be applied through this channel, because the state it leads to requires a field excluded, or following something excluded, by '"
					.ExclusionSettings::SETTING_CLASSES."' or '".ExclusionSettings::SETTING_ATTRIBUTES."': apply it in the iTop console.",
					$sAnswer
				);
				continue;
			}
			$this->assertNamesNothing($sClass, $sAnswer, ['SELECT', 'lnkPersonToTeam', 'team_id', 'datamodel']);
		}
		$this->assertSame(0, (int)MetaModel::GetObject('WorkOrder', $this->iWorkOrder, true, true)->Get('agent_id'), 'a refused value was written');
	}

	/** @return array<string, array{0: array<int, string>, 1: array<string, array<int, string>>}> */
	public static function whatTheReviewSaw(): array
	{
		return [
			'the class excluded'     => [['Team'], []],
			'the attribute excluded' => [[], ['WorkOrder' => ['team_id']]],
		];
	}

	/**
	 * The review's own case, and the same with the attribute alone. A work order cannot be created then (its team is
	 * mandatory), so the two updates are what reach the refusal.
	 *
	 * @dataProvider whatTheReviewSaw
	 *
	 * @param array<int, string>                $aClasses
	 * @param array<string, array<int, string>> $aAttributes
	 */
	public function testAWrongAgentNamesNeitherTheTeamNorTheQuery(array $aClasses, array $aAttributes): void
	{
		$this->exclude($aClasses, $aAttributes);

		foreach (['core_object_update', 'core_object_bulk_update'] as $sTool) {
			foreach ([true, false] as $bSimulate) {
				$this->assertNamesNothing('WorkOrder', $this->answer($sTool, $bSimulate), ['SELECT', 'Team', 'team_id', 'datamodel']);
			}
		}
	}

	/**
	 * Which values are accepted no longer follows the team: a member is refused like anybody (ADR 0012, Amendment 6). It was
	 * accepted when this test said "unchanged", and the dry run told a member from a stranger.
	 */
	public function testAMemberOfTheHiddenTeamIsRefusedLikeAStranger(): void
	{
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $this->iOutsider]);
		$this->exclude(['Team'], []);

		foreach ([true, false] as $bSimulate) {
			$this->assertSame($this->keyRefusal(), $this->answer('core_object_update', $bSimulate));
		}
		$this->assertSame(0, (int)MetaModel::GetObject('WorkOrder', $this->iWorkOrder, true, true)->Get('agent_id'), 'a member was set as the agent');
	}

	public function testAQueryThatNamesNothingExcludedIsStillQuoted(): void
	{
		$this->exclude([], ['Person' => ['phone']]);

		$this->assertStringContainsString(':this->team_id', $this->answer('core_object_update', true));
	}

	/** @return array<string, array{0: array<int, string>, 1: array<string, array<int, string>>, 2: string, 3: string, 4: bool}> */
	public static function questions(): array
	{
		$sMembers = 'SELECT Person AS p JOIN lnkPersonToTeam AS l ON l.person_id = p.id';

		return [
			'the selected class'                       => [['Team'], [], 'SELECT Team', 'WorkOrder', true],
			'nothing excluded is named'                => [['Team'], [], 'SELECT Person WHERE org_id = :this->org_id', 'WorkOrder', false],
			'a link class by a key that is served'     => [['Team'], [], $sMembers, 'WorkOrder', false],
			'a key to the excluded class'              => [['Team'], [], $sMembers.' WHERE l.team_id = 1', 'WorkOrder', true],
			'an attribute of this'                     => [['Team'], [], 'SELECT Person WHERE id = :this->team_id', 'WorkOrder', true],
			'the same code on a class where it is not' => [[], ['UserRequest' => ['solution']], 'SELECT Person WHERE name = :this->solution', 'WorkOrder', false],
			'an attribute of this, excluded there'     => [[], ['UserRequest' => ['solution']], 'SELECT Person WHERE name = :this->solution', 'UserRequest', true],
			'an attribute without an alias'            => [[], ['Person' => ['phone']], "SELECT Person WHERE phone != ''", 'WorkOrder', true],
			'an attribute a parent excludes'           => [[], ['Contact' => ['phone']], "SELECT Person WHERE phone != ''", 'WorkOrder', true],
			'in a sub-query'                           => [['Team'], [], 'SELECT Person WHERE id IN (SELECT Team AS t)', 'WorkOrder', true],
			'in a union'                               => [['Team'], [], 'SELECT Contact UNION SELECT Team', 'WorkOrder', true],
			'a class named in a value'                 => [['Server'], [], "SELECT FunctionalCI WHERE finalclass IN ('Server', 'PC')", 'WorkOrder', true],
			'a subclass of it named in a value'        => [['ConnectableCI'], [], "SELECT FunctionalCI WHERE finalclass = 'Server'", 'WorkOrder', true],
			'a parameter of an unsaid class'           => [['Team'], [], 'SELECT Person WHERE id = :current_contact_id', 'WorkOrder', true],
			'a text that does not parse'               => [['Team'], [], 'SELECT Person WHERE', 'WorkOrder', true],
			'nothing is excluded at all'               => [[], [], 'SELECT Person WHERE id = :current_contact_id', 'WorkOrder', false],
		];
	}

	/**
	 * What counts as naming it, asked of queries a datamodel could declare.
	 *
	 * @dataProvider questions
	 *
	 * @param array<int, string>                $aClasses
	 * @param array<string, array<int, string>> $aAttributes
	 */
	public function testWhatCountsAsNamingSomethingExcluded(array $aClasses, array $aAttributes, string $sOql, string $sThisClass, bool $bNames): void
	{
		foreach (array_merge($aClasses, array_keys($aAttributes), [$sThisClass]) as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}
		$this->exclude($aClasses, $aAttributes);
		$this->assertFalse(ExclusionPolicy::IsMalformed(), 'the premise: '.ExclusionPolicy::Problem());

		$this->assertSame($bNames, ExclusionSearches::QueryNamesExcluded($sOql, $sThisClass));
	}

	private function refusal(string $sClass): string
	{
		return "Person {$this->iOutsider} is not a value 'agent_id' accepts on this {$sClass}.";
	}

	/** What a key whose accepted values follow what is excluded gets, whatever the value (ADR 0012, Amendment 6). */
	private function keyRefusal(): string
	{
		return "'agent_id' cannot be set through this channel, because the values it accepts follow something excluded by '"
			.ExclusionSettings::SETTING_CLASSES."' or '".ExclusionSettings::SETTING_ATTRIBUTES."': set it in the iTop console.";
	}

	/**
	 * The answer is the one sentence of a key that may not be set, and none of $aNames is anywhere in it.
	 *
	 * @param array<int, string> $aNames
	 */
	private function assertNamesNothing(string $sClass, string $sAnswer, array $aNames): void
	{
		$this->assertSame($this->keyRefusal(), $sAnswer);
		foreach ($aNames as $sName) {
			$this->assertStringNotContainsString($sName, $sAnswer);
		}
	}

	/** @return array<string, mixed> */
	private function workOrderFields(): array
	{
		return [
			'name'        => 'KeyRefusal '.bin2hex(random_bytes(3)),
			'description' => 'ExternalKeyRefusalExclusionTest',
			'ticket_id'   => $this->iTicket,
			'team_id'     => $this->iTeam,
			'start_date'  => date('Y-m-d H:i:s'),
		];
	}

	/** What $sTool says when given a person who is not in the team as the agent. */
	private function answer(string $sTool, bool $bSimulate): string
	{
		$aAgent = ['agent_id' => $this->iOutsider];
		try {
			$mResult = match ($sTool) {
				'core_object_create'         => ObjectCreate::execute('WorkOrder', $this->workOrderFields() + $aAgent, $bSimulate),
				'core_object_update'         => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, $aAgent, $bSimulate),
				'core_object_bulk_create'    => ObjectBulkCreate::execute('WorkOrder', [$this->workOrderFields() + $aAgent], $bSimulate),
				'core_object_bulk_update'    => ObjectBulkUpdate::execute('WorkOrder', [$this->iWorkOrder], $aAgent, $bSimulate),
				'core_object_apply_stimulus' => ObjectApplyStimulus::execute('UserRequest', $this->iTicket, 'ev_assign', $aAgent, $bSimulate),
			};
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}

		$aRow = ToolOutput::Decode($mResult)['objects'][0] ?? [];
		$this->assertSame('error', $aRow['status'] ?? null, "{$sTool} accepted an agent who is not in the team");

		return (string)($aRow['message'] ?? '');
	}

	/**
	 * @param array<int, string>                $aClasses
	 * @param array<string, array<int, string>> $aAttributes
	 */
	private function exclude(array $aClasses, array $aAttributes): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_EXEMPT_PROFILES, []);
		ExclusionPolicy::Forget();
	}
}
