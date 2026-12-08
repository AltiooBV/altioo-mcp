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
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use ReflectionProperty;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * What the console's stimulus form asks for is the flags of the target state and the flags the transition sets on itself,
 * merged (MetaModel::GetTransitionAttributes()). The tool read the first only (doc/adr/0004, Amendment 2, "Not covered");
 * it reads both, and what the exclusions refuse is read from both, so that a transition's own mandatory flag on an
 * excluded attribute is refused as a state's is and names nothing.
 *
 * No stock transition flags an attribute mandatory (they flag must-change and must-prompt), so the test gives the stock
 * reassignment of an assigned request, which leads to the state it is in, one such flag on an attribute of the request,
 * in the lifecycle iTop keeps in memory, and takes it away afterwards.
 *
 * @group integration
 */
class TransitionOwnFlagsTest extends ItopDataTestCaseAlias
{
	private const STIMULUS = 'ev_reassign';
	private const FROM = 'assigned';

	/** The attribute the transition is made to require: one this request can hold and the form leaves editable. */
	private string $sAttCode = '';

	/** @var array<string, array<string, mixed>> MetaModel's transitions as they were. */
	private array $aTransitionsBefore = [];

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
		if (!isset(MetaModel::EnumTransitions('UserRequest', self::FROM)[self::STIMULUS])) {
			$this->markTestSkipped('This UserRequest lifecycle has no '.self::STIMULUS.' from '.self::FROM.'.');
		}
		$this->exclude([], []);

		$sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('OwnFlags '.$sSuffix)->GetKey();
		$this->iCaller = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->iAgent = (int)$this->CreatePerson(2, $this->iOrg)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$sSuffix, 'org_id' => $this->iOrg])->GetKey();
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $this->iAgent]);

		$oProbe = $this->assigned('');
		foreach (['escalation_reason', 'private_log', 'pending_reason'] as $sCode) {
			if (MetaModel::IsValidAttCode('UserRequest', $sCode) && MetaModel::GetAttributeDef('UserRequest', $sCode)->IsWritable()
				&& !$oProbe->HasAValue($sCode) && ((int)$oProbe->GetAttributeFlags($sCode) & (OPT_ATT_READONLY | OPT_ATT_HIDDEN | OPT_ATT_SLAVE)) === 0
				&& (MetaModel::GetTransitionAttributes('UserRequest', self::STIMULUS, self::FROM)[$sCode] ?? 0) === 0) {
				$this->sAttCode = $sCode;
				break;
			}
		}
		$this->assertNotSame('', $this->sAttCode, 'the premise: an attribute the request leaves empty and editable, and no flag of the lifecycle names');

		$oProperty = new ReflectionProperty(MetaModel::class, 'm_aTransitions');
		$this->aTransitionsBefore = $oProperty->getValue();
		$aTransitions = $this->aTransitionsBefore;
		$aTransitions['UserRequest'][self::FROM][self::STIMULUS]['attribute_list'][$this->sAttCode] = OPT_ATT_MANDATORY;
		$oProperty->setValue(null, $aTransitions);
	}

	protected function tearDown(): void
	{
		if ($this->aTransitionsBefore !== []) {
			(new ReflectionProperty(MetaModel::class, 'm_aTransitions'))->setValue(null, $this->aTransitionsBefore);
		}
		$this->exclude([], []);
		parent::tearDown();
	}

	/** The control for what follows: the stock lifecycle asks for nothing here, so the one sent request is accepted. */
	public function testWithoutTheFlagTheTransitionAsksForNothingMore(): void
	{
		(new ReflectionProperty(MetaModel::class, 'm_aTransitions'))->setValue(null, $this->aTransitionsBefore);
		$this->aTransitionsBefore = [];

		$this->assertSame('accepted', $this->answer((int)$this->assigned('')->GetKey(), []));
	}

	public function testATransitionsOwnMandatoryFlagIsAskedForWhileTheFieldIsEmpty(): void
	{
		$iEmpty = (int)$this->assigned('')->GetKey();
		$iFilled = (int)$this->assigned('Already there.')->GetKey();

		$this->assertSame(
			"Missing mandatory attribute(s) for applying stimulus '".self::STIMULUS."': {$this->sAttCode}.",
			$this->answer($iEmpty, [])
		);
		$this->assertSame('accepted', $this->answer($iEmpty, [$this->sAttCode => 'Now it is.']), 'what the form asks is accepted');
		$this->assertSame('accepted', $this->answer($iFilled, []), 'a field that holds a value is not asked for again, as the form does not');
	}

	/**
	 * The exclusions read the transition's own flags as the state's: a field it makes mandatory, excluded, refuses the
	 * transition for every object, naming nothing (doc/adr/0004, Amendment 2).
	 */
	public function testAnExcludedFieldTheTransitionMakesMandatoryRefusesItWhateverTheObjectHolds(): void
	{
		$aIds = [(int)$this->assigned('')->GetKey(), (int)$this->assigned('Already there.')->GetKey()];
		$this->exclude([], ['UserRequest' => [$this->sAttCode]]);

		$aAnswers = [];
		foreach ($aIds as $iId) {
			foreach ([[], [$this->sAttCode => 'x'], ['agent_id' => $this->iAgent]] as $aFields) {
				$aAnswers[] = $this->answer($iId, $aFields);
			}
		}

		$this->assertCount(1, array_unique($aAnswers), json_encode(array_values(array_unique($aAnswers))));
		$this->assertStringContainsString("Stimulus '".self::STIMULUS."' cannot be applied through this channel", $aAnswers[0]);
		$this->assertStringContainsString(ExclusionSettings::SETTING_ATTRIBUTES, $aAnswers[0]);
		$this->assertStringNotContainsString($this->sAttCode, $aAnswers[0]);
		$this->assertNotNull(ExclusionPolicy::RefusalToTransition('UserRequest', self::STIMULUS, self::FROM, self::FROM));
		$this->assertNull(ExclusionPolicy::RefusalToTransition('UserRequest', self::STIMULUS, self::FROM), 'without the origin only the state is read: the caller that knows it says it');
	}

	private function assigned(string $sValue): \DBObject
	{
		$iId = (int)$this->CreateUserRequest(random_int(100, 99999), ['org_id' => $this->iOrg, 'caller_id' => $this->iCaller])->GetKey();
		$oRequest = MetaModel::GetObject('UserRequest', $iId, true, true);
		$oRequest->Set('status', self::FROM);
		$oRequest->Set('agent_id', $this->iAgent);
		$oRequest->Set('team_id', $this->iTeam);
		$oRequest->Set('request_type', 'incident');
		if ($this->sAttCode !== '') {
			$oRequest->Set($this->sAttCode, $sValue);
		}
		$oRequest->DBUpdate();

		return MetaModel::GetObject('UserRequest', $iId, true, true);
	}

	/** @param array<string, mixed> $aFields */
	private function answer(int $iId, array $aFields): string
	{
		try {
			$aAnswer = ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $iId, self::STIMULUS, $aFields, true));
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}

		return ($aAnswer['valid'] ?? false) ? 'accepted' : 'not valid: '.json_encode($aAnswer);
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
