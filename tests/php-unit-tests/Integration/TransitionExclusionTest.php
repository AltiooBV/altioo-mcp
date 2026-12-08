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
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, R27-HA-1 (doc/adr/0004, Amendment 2): the refusal of a transition named the mandatory attributes
 * an operator had excluded, and only on an object where they were empty, so that a dry run told that they exist and
 * whether this object holds a value in them.
 *
 * Team is excluded, and UserRequest.solution. In the stock lifecycle ev_assign and ev_pending lead to states that make
 * team_id mandatory, and ev_resolve to one that makes the solution mandatory. Each is asked about two requests that
 * differ only in whether that field holds a value.
 *
 * @group integration
 */
class TransitionExclusionTest extends ItopDataTestCaseAlias
{
	/** Stimulus => [state it starts from, attribute the excluded setting takes from the state it leads to]. */
	private const CASES = [
		'ev_assign'  => ['new', 'team_id'],
		'ev_pending' => ['assigned', 'team_id'],
		'ev_resolve' => ['assigned', 'solution'],
	];

	private int $iOrg;
	private int $iCaller;
	private int $iAgent;
	private int $iTeam;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest') || !MetaModel::IsValidClass('Team')) {
			$this->markTestSkipped('Needs request management and teams.');
		}
		foreach (self::CASES as $sStimulus => [$sFrom, $sCode]) {
			$sTo = MetaModel::EnumTransitions('UserRequest', $sFrom)[$sStimulus]['target_state'] ?? '';
			if ($sTo === '' || ((MetaModel::EnumStates('UserRequest')[$sTo]['attribute_list'][$sCode] ?? 0) & OPT_ATT_MANDATORY) === 0) {
				$this->markTestSkipped("This UserRequest lifecycle does not make {$sCode} mandatory after {$sStimulus} from {$sFrom}.");
			}
		}
		$this->exclude([], []);

		$sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('TransitionExclusion '.$sSuffix)->GetKey();
		$this->iCaller = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->iAgent = (int)$this->CreatePerson(2, $this->iOrg)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $this->iAgent]);
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		parent::tearDown();
	}

	/** @return array<string, array{0: string}> */
	public static function stimuli(): array
	{
		return ['ev_assign' => ['ev_assign'], 'ev_pending' => ['ev_pending'], 'ev_resolve' => ['ev_resolve']];
	}

	/**
	 * The control: without the setting, the answer does depend on the value, so the two requests tell them apart.
	 *
	 * @dataProvider stimuli
	 */
	public function testWithoutTheSettingTheEmptyFieldIsNamed(string $sStimulus): void
	{
		[$iEmpty, $iFilled] = $this->pair($sStimulus);
		$sCode = self::CASES[$sStimulus][1];

		$this->assertStringContainsString($sCode, $this->answer($iEmpty, $sStimulus, [], true));
		$this->assertStringNotContainsString($sCode, $this->answer($iFilled, $sStimulus, [], true));
	}

	/**
	 * @dataProvider stimuli
	 */
	public function testAnExcludedMandatoryFieldRefusesTheTransitionInTheSameWordsWhetherItIsEmptyOrFilled(string $sStimulus): void
	{
		[$iEmpty, $iFilled] = $this->pair($sStimulus);
		$sFrom = self::CASES[$sStimulus][0];
		$this->exclude(['Team'], ['UserRequest' => ['solution']]);

		$aAnswers = [];
		foreach ([$iEmpty, $iFilled] as $iId) {
			foreach ([true, false] as $bSimulate) {
				// With and without fields of the caller's own: what is excluded answers first.
				$aAnswers[] = $this->answer($iId, $sStimulus, [], $bSimulate);
				$aAnswers[] = $this->answer($iId, $sStimulus, ['agent_id' => $this->iAgent, 'request_type' => 'incident', 'pending_reason' => 'x'], $bSimulate);
			}
		}

		$this->assertCount(1, array_unique($aAnswers), json_encode(array_values(array_unique($aAnswers))));
		$this->assertSame(
			"Stimulus '{$sStimulus}' cannot be applied through this channel, because the state it leads to requires a field excluded, or following something excluded, by '"
			.ExclusionSettings::SETTING_CLASSES."' or '".ExclusionSettings::SETTING_ATTRIBUTES."': apply it in the iTop console.",
			$aAnswers[0]
		);
		foreach (['team', 'Team', 'solution'] as $sName) {
			$this->assertStringNotContainsString($sName, $aAnswers[0]);
		}
		foreach ([$iEmpty, $iFilled] as $iId) {
			$this->assertSame($sFrom, (string)MetaModel::GetObject('UserRequest', $iId, true, true)->Get('status'), 'a refused transition moved the request');
		}
	}

	/** The rule is the state's: a transition whose state asks for nothing excluded names what is missing, as before. */
	public function testATransitionThatNeedsNothingExcludedIsAnsweredAsBefore(): void
	{
		[$iEmpty] = $this->pair('ev_assign');
		$this->exclude([], ['UserRequest' => ['solution']]);

		$sAnswer = $this->answer($iEmpty, 'ev_assign', [], true);

		$this->assertStringContainsString('Missing mandatory attribute(s)', $sAnswer);
		$this->assertStringContainsString('team_id', $sAnswer);
		$this->assertStringNotContainsString('solution', $sAnswer);
	}

	/**
	 * Review 2026-12-03, R27-RR-1 (the console twin of V-B-1): with `Team` excluded, a new request listed `ev_assign` among the
	 * stimuli it may accept, and applying it was refused for every object. A change the exclusions always refuse is not offered:
	 * not by `core_object_get`, not in a search's rows. With nothing excluded it is (the control).
	 *
	 * @dataProvider stimuli
	 */
	public function testAChangeTheExclusionsAlwaysRefuseIsNotOffered(string $sStimulus): void
	{
		[$iEmpty, $iFilled] = $this->pair($sStimulus);
		$sClass = 'UserRequest';
		$fOffered = static fn (int $iId): array => array_column(ToolOutput::Decode(ObjectGet::execute($sClass, $iId))['object']['stimuli']['available'] ?? [], 'stimulus');
		$fInRows = function (int $iId): array {
			$aRows = ToolOutput::Decode(ObjectSearchByClass::execute('UserRequest', ['ref' => (string)MetaModel::GetObject('UserRequest', $iId, true, true)->Get('ref')], actions: true))['objects'] ?? [];

			return array_column($aRows[0]['stimuli']['available'] ?? [], 'stimulus');
		};

		foreach ([$iEmpty, $iFilled] as $iId) {
			$this->assertContains($sStimulus, $fOffered($iId), 'the control: without the setting it is offered');
		}

		$this->exclude(['Team'], ['UserRequest' => ['solution']]);
		foreach ([$iEmpty, $iFilled] as $iId) {
			$this->assertNotContains($sStimulus, $fOffered($iId), "{$sStimulus} is offered by core_object_get");
			$this->assertNotContains($sStimulus, $fInRows($iId), "{$sStimulus} is offered in a search's row");
		}
	}

	/**
	 * Two requests in the state the stimulus starts from, the same but for the field the case is about: empty on the
	 * first, filled on the second.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function pair(string $sStimulus): array
	{
		[$sFrom, $sCode] = self::CASES[$sStimulus];
		$aIds = [];
		foreach ([false, true] as $iNum => $bFilled) {
			$iId = (int)$this->CreateUserRequest(10 + $iNum, ['org_id' => $this->iOrg, 'caller_id' => $this->iCaller])->GetKey();
			$oRequest = MetaModel::GetObject('UserRequest', $iId, true, true);
			if ($sFrom !== 'new') {
				$oRequest->Set('status', $sFrom);
				$oRequest->Set('agent_id', $this->iAgent);
				$oRequest->Set('team_id', $this->iTeam);
			}
			if ($sCode === 'team_id') {
				$oRequest->Set('team_id', $bFilled ? $this->iTeam : 0);
			} else {
				$oRequest->Set($sCode, $bFilled ? 'Restarted the service.' : '');
			}
			$oRequest->DBUpdate();
			$oRead = MetaModel::GetObject('UserRequest', $iId, true, true);
			$this->assertSame($bFilled, $oRead->HasAValue($sCode), "the premise: {$sCode} is ".($bFilled ? 'filled' : 'empty'));
			$this->assertSame($sFrom, (string)$oRead->Get('status'), 'the premise: the state');
			$aIds[] = $iId;
		}

		return [$aIds[0], $aIds[1]];
	}

	/**
	 * What the call came to: the words of the refusal, or "accepted".
	 *
	 * @param array<string, mixed> $aFields
	 */
	private function answer(int $iId, string $sStimulus, array $aFields, bool $bSimulate): string
	{
		try {
			ObjectApplyStimulus::execute('UserRequest', $iId, $sStimulus, $aFields, $bSimulate);
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}

		return 'accepted';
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
