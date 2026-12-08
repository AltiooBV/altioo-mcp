<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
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
 * Review 2026-11-27, R27-FB-1b (doc/adr/0012, Amendment 6): with `Team` excluded, `agent_id` accepted only the hidden
 * team's members, and a dry run told which: a member was accepted, a stranger refused, an id nobody holds refused in other
 * words. A key whose allowed values follow excluded data is refused for every value, in the same words.
 *
 * @group integration
 */
class ExcludedKeyValuesTest extends ItopDataTestCaseAlias
{
	private const UNKNOWN = 999999999;

	private int $iOrg;
	private int $iMember;
	private int $iStranger;
	private int $iTicket = 0;
	private int $iWorkOrder = 0;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['UserRequest', 'WorkOrder', 'Team', 'lnkPersonToTeam'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}

		$sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('ExcludedKeys '.$sSuffix)->GetKey();
		$this->iMember = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->iStranger = (int)$this->CreatePerson(2, $this->iOrg)->GetKey();
		$iTeam = (int)$this->createObject('Team', ['name' => 'Hidden team '.$sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->createObject('lnkPersonToTeam', ['team_id' => $iTeam, 'person_id' => $this->iMember]);

		$this->iTicket = (int)$this->CreateUserRequest(3, ['org_id' => $this->iOrg, 'caller_id' => $this->iStranger, 'team_id' => $iTeam])->GetKey();
		$this->iWorkOrder = (int)$this->createObject('WorkOrder', [
			'name' => 'Work '.$sSuffix, 'description' => 'x', 'ticket_id' => $this->iTicket, 'team_id' => $iTeam, 'start_date' => '2026-12-02 10:00:00',
		])->GetKey();
		$this->exclude([], []);
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		parent::tearDown();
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

	/** The words of a refusal, or "accepted". */
	private function answer(callable $fCall): string
	{
		try {
			$fCall();
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}

		return 'accepted';
	}

	/** @return array<string, int> */
	private function values(): array
	{
		return ['a member' => $this->iMember, 'a stranger' => $this->iStranger, 'an id nobody holds' => self::UNKNOWN];
	}

	/** The control: without the exclusion the key behaves as it always did, and the three values are told apart. */
	public function testWithNothingExcludedTheKeyAcceptsAMemberAndRefusesTheOthers(): void
	{
		$aAnswers = [];
		foreach ($this->values() as $sWho => $iValue) {
			$aAnswers[$sWho] = $this->answer(fn () => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, ['agent_id' => $iValue], true));
		}

		$this->assertSame('accepted', $aAnswers['a member']);
		$this->assertStringContainsString("not a value 'agent_id' accepts", $aAnswers['a stranger']);
		$this->assertNotSame($aAnswers['a stranger'], $aAnswers['an id nobody holds']);
	}

	public function testAWorkOrdersAgentIsRefusedInTheSameWordsForEveryValue(): void
	{
		$this->exclude(['Team'], []);

		$aAnswers = [];
		foreach ($this->values() as $sWho => $iValue) {
			foreach ([true, false] as $bSimulate) {
				$aAnswers["{$sWho}, ".($bSimulate ? 'dry run' : 'real')] = $this->answer(fn () => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, ['agent_id' => $iValue], $bSimulate));
				$aAnswers["{$sWho}, bulk, ".($bSimulate ? 'dry run' : 'real')] = $this->answer(fn () => ObjectBulkUpdate::execute('WorkOrder', [$this->iWorkOrder], ['agent_id' => $iValue], $bSimulate));
			}
		}

		$this->assertSameWords($aAnswers);
		$this->assertSame(0, (int)MetaModel::GetObject('WorkOrder', $this->iWorkOrder, true, true)->Get('agent_id'), 'a refused call set the agent');
	}

	/** A ticket's agent follows the team too: the update, and the create, which asks before it looks at any value. */
	public function testATicketsAgentIsRefusedInTheSameWordsForEveryValue(): void
	{
		$this->exclude(['Team'], []);

		$aAnswers = [];
		foreach ($this->values() as $sWho => $iValue) {
			foreach ([true, false] as $bSimulate) {
				$aAnswers["{$sWho}, update, ".($bSimulate ? 'dry run' : 'real')] = $this->answer(fn () => ObjectUpdate::execute('UserRequest', $this->iTicket, ['agent_id' => $iValue], $bSimulate));
				$aAnswers["{$sWho}, create, ".($bSimulate ? 'dry run' : 'real')] = $this->answer(
					fn () => ObjectCreate::execute('UserRequest', ['org_id' => $this->iOrg, 'caller_id' => $this->iStranger, 'title' => 'x', 'description' => 'x', 'agent_id' => $iValue], $bSimulate)
				);
			}
		}

		$this->assertSameWords($aAnswers);
	}

	/** One sentence naming the key and the settings, and neither the excluded class nor the excluded attribute. */
	public function testTheRefusalNamesTheKeyAndTheSettingsAndNothingExcluded(): void
	{
		$this->exclude(['Team'], []);
		$sWords = $this->answer(fn () => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, ['agent_id' => $this->iMember], true));

		$this->assertSame(
			"'agent_id' cannot be set through this channel, because the values it accepts follow something excluded by '"
			.ExclusionSettings::SETTING_CLASSES."' or '".ExclusionSettings::SETTING_ATTRIBUTES."': set it in the iTop console.",
			$sWords
		);
		$this->assertStringNotContainsStringIgnoringCase('team', $sWords);
	}

	/** Excluding an attribute the filter reads, rather than a class, is the same answer, word for word. */
	public function testAnExcludedAttributeTheQueryReadsIsTheSameAnswerAsAnExcludedClass(): void
	{
		$this->exclude(['Team'], []);
		$sForAClass = $this->answer(fn () => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, ['agent_id' => $this->iMember], true));
		$this->exclude([], ['WorkOrder' => ['team_id']]);
		$sForAnAttribute = $this->answer(fn () => ObjectUpdate::execute('WorkOrder', $this->iWorkOrder, ['agent_id' => $this->iMember], true));

		$this->assertSame($sForAClass, $sForAnAttribute);
		$this->assertStringContainsString('cannot be set through this channel', $sForAnAttribute);
	}

	/** Only a key whose query reads something excluded: the others, on the same object, are as they were. */
	public function testAKeyWhoseQueryReadsNothingExcludedIsAsItWas(): void
	{
		$this->exclude(['Team'], []);

		// caller_id is limited to the organisation's people, and org_id is not excluded.
		$aAnswers = [];
		foreach ([$this->iMember, $this->iStranger] as $iCaller) {
			$aAnswers[] = $this->answer(fn () => ObjectUpdate::execute('UserRequest', $this->iTicket, ['caller_id' => $iCaller, 'title' => 'again'], true));
		}
		$this->assertSame(['accepted', 'accepted'], $aAnswers);
	}

	/** The query is read, not its words: a value that only spells a class name is not a read of it. */
	public function testAWordIsNotARead(): void
	{
		$this->exclude(['Team'], []);

		$this->assertFalse(ExclusionSearches::FilterReadsExcluded("SELECT Person WHERE name = 'Team' AND org_id = :this->org_id", 'UserRequest'));
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Person AS p JOIN lnkPersonToTeam AS l ON l.person_id=p.id WHERE l.team_id = :this->id', 'WorkOrder'), 'a join on a key to an excluded class');
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Contact', 'UserRequest'), 'a class with an excluded subclass');
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE id = :this->team_id', 'WorkOrder'), 'an excluded attribute of the object');
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE id IN (SELECT Person AS q JOIN Team AS t ON t.org_id = q.org_id)', 'WorkOrder'), 'a sub-query');
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE', 'WorkOrder'), 'a query that does not parse');
		$this->assertTrue(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE org_id = :current_contact->org_id', 'WorkOrder'), 'an argument whose class is not given');
		$this->assertFalse(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE org_id = :this->org_id', 'WorkOrder'));
		$this->assertFalse(ExclusionSearches::FilterReadsExcluded('SELECT Person WHERE id = :current_contact_id', 'WorkOrder'));
	}

	/** A change's supervisor and manager follow the team too, on the ITIL options. */
	public function testAChangesSupervisorAndManagerAreRefusedInTheSameWordsForEveryValue(): void
	{
		$sClass = '';
		foreach (['RoutineChange', 'Change'] as $sCandidate) {
			if (MetaModel::IsValidClass($sCandidate) && !MetaModel::IsAbstract($sCandidate) && MetaModel::IsValidAttCode($sCandidate, 'supervisor_id')) {
				$sClass = $sCandidate;
				break;
			}
		}
		if ($sClass === '') {
			$this->markTestSkipped('Needs a change class with a supervisor: the ITIL change management, which the CI installs on its ITIL leg.');
		}
		$iChange = (int)$this->createObject($sClass, ['ref' => 'ExcludedKeys_'.bin2hex(random_bytes(3)), 'title' => 'x', 'description' => 'x', 'org_id' => $this->iOrg])->GetKey();
		$this->exclude(['Team'], []);

		foreach (['supervisor_id', 'manager_id'] as $sKey) {
			if (!MetaModel::IsValidAttCode($sClass, $sKey)) {
				continue;
			}
			$aAnswers = [];
			foreach ($this->values() as $sWho => $iValue) {
				foreach ([true, false] as $bSimulate) {
					$aAnswers["{$sKey}, {$sWho}, ".($bSimulate ? 'dry run' : 'real')] = $this->answer(fn () => ObjectUpdate::execute($sClass, $iChange, [$sKey => $iValue], $bSimulate));
				}
			}
			$this->assertSameWords($aAnswers);
		}
	}

	/** @param array<string, string> $aAnswers */
	private function assertSameWords(array $aAnswers): void
	{
		$aDistinct = array_unique($aAnswers);
		$this->assertCount(1, $aDistinct, json_encode($aAnswers));
		$sWords = (string)reset($aDistinct);
		$this->assertStringContainsString('cannot be set through this channel', $sWords);
		$this->assertStringNotContainsStringIgnoringCase('team', $sWords, 'the refusal names what is excluded');
	}
}
