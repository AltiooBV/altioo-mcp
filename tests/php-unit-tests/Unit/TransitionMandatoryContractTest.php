<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAccess;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, R27-HA-1 (doc/adr/0004, Amendment 2): what a transition says it is missing named attributes the
 * operator excluded, and fields the portal's transition form hides, and whether each held a value. The tool asks both
 * questions in its own source (doc/adr/0014). What they answer needs a datamodel: TransitionExclusionTest and
 * PortalWriteTest.
 */
class TransitionMandatoryContractTest extends TestCase
{
	public function testAnExcludedFieldRefusesTheTransitionBeforeAnythingAboutTheObjectIsAsked(): void
	{
		$oSource = SourceCalls::OfClass(ObjectApplyStimulus::class);

		// After the stimulus is known and allowed; before the values, the missing ones and the dry run.
		$this->assertTrue(
			$oSource->CallsInOrder([
				UserRights::class.'::IsStimulusAllowed',
				ExclusionPolicy::class.'::RefusalToTransition',
				WriteValues::class.'::Validated',
				'->HasAValue',
				'->ApplyStimulus',
			], 'execute'),
			'core_object_apply_stimulus asks about the object before it has asked what the operator excluded'
		);
	}

	/** Decided by the datamodel and the setting alone: it is given no object to look at. */
	public function testTheExclusionRefusalIsGivenNoObject(): void
	{
		$aTypes = array_map(
			static fn (\ReflectionParameter $oParameter): string => (string)$oParameter->getType(),
			(new ReflectionMethod(ExclusionPolicy::class, 'RefusalToTransition'))->getParameters()
		);

		$this->assertSame(['string', 'string', 'string', 'string'], $aTypes, 'the origin state is a name: the exclusion rule is given no object');
		$this->assertFalse(SourceCalls::OfClass(ExclusionPolicy::class)->HasCallTo('HasAValue', 'RefusalToTransition'));
		$this->assertFalse(SourceCalls::OfClass(ExclusionPolicy::class)->HasCallTo('Get', 'RefusalToTransition'));
	}

	/** Only what the mode asks for is looked at, and it is asked before any value is set, as the portal builds its form. */
	public function testOnlyWhatTheModeAsksForIsLookedAt(): void
	{
		$oSource = SourceCalls::OfClass(ObjectApplyStimulus::class);

		$this->assertTrue($oSource->CallsInOrder(['->MandatoryForStimulus', WriteValues::class.'::Validated', '->HasAValue'], 'execute'));
		$this->assertStringContainsString('foreach(array_merge($aAsked,array_diff($aMustChange,$aAsked))as$sAttCode)', $oSource->Code('execute'), 'the missing attributes are not taken from what the mode asks for');
		$this->assertTrue($oSource->CallsInOrder(['->MandatoryForStimulus', '->MustChangeForStimulus', WriteValues::class.'::Validated'], 'execute'), 'what the mode asks a new entry for is asked before any value is set');
		$this->assertSame(['execute'], $oSource->MethodsCalling('->HasAValue'), 'a second place decides what is missing');
	}

	public function testAPortalAsksForWhatItsTransitionFormLetsTheUserSet(): void
	{
		$oSource = SourceCalls::OfClass(PortalAccess::class);

		$this->assertTrue($oSource->HasCallTo('TransitionFields', 'MandatoryForStimulus'));
		$this->assertTrue($oSource->HasCall(PortalAccess::class.'::Settable', 'MandatoryForStimulus'));
	}

	/**
	 * What the console's stimulus form asks for is the target state's flags and the transition's own, merged by iTop; and
	 * what the exclusions refuse is read from the same two, so that a transition's own mandatory flag on an excluded
	 * attribute is refused like a state's, and never named (doc/adr/0004, Amendment 2).
	 */
	public function testTheTransitionsOwnFlagsAreAskedAndExcludedLikeTheStatesOwn(): void
	{
		$oSource = SourceCalls::OfClass(ObjectApplyStimulus::class);
		$this->assertTrue($oSource->HasCall('MetaModel::GetTransitionAttributes', 'execute'), 'only the target state\'s flags are asked for');

		$this->assertTrue(SourceCalls::OfClass(ExclusionPolicy::class)->HasCallTo('EnumTransitions', 'RefusalToTransition'), 'only the target state\'s flags are checked for what is excluded');
		foreach (['StimuliOn', 'StatesOf'] as $sMethod) {
			$this->assertStringContainsString('RefusalToTransition', SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy::class)->Code($sMethod));
		}
	}

	/**
	 * A case log the operator excluded that the portal's form makes the user write cannot be asked for or named: the change is
	 * not offered on the object, nor from a state in the class listing, and the refusal is the one of a change not offered.
	 */
	public function testAChangeNeedingAnExcludedCommentIsNotOffered(): void
	{
		$this->assertTrue(SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy::class)->HasCallTo('NeedsExcludedComment', 'StimuliOn'));
		$this->assertTrue(SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalDescription::class)->HasCallTo('NeedsExcludedComment'));
		$this->assertTrue(SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalAccess::class)->HasCallTo('StimuliOn', 'RefusalToApply'), 'the refusal is the one of a change not offered');
		$oForms = SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalForms::class);
		$this->assertFalse($oForms->HasCallTo('HasAValue', 'NeedsExcludedComment'), 'decided by the form and the setting, never by a value');
		$this->assertFalse($oForms->HasCallTo('Get', 'NeedsExcludedComment'));
	}

	/** An attribute the account may not read is counted and never named in what a transition is missing. */
	public function testAnAttributeTheAccountMayNotReadIsNeverNamedAsMissing(): void
	{
		$oSource = SourceCalls::OfClass(ObjectApplyStimulus::class);

		$this->assertTrue($oSource->CallsInOrder([UserRights::class.'::IsActionAllowedOnAttribute', ObjectApplyStimulus::class.'::whyItCannotBeSet'], 'execute'), 'the reason, which names the attribute, is given before readability is asked');
		$this->assertStringContainsString('UR_ACTION_READ', $oSource->Code('execute'));
		$this->assertStringContainsString('++$iMissingUnnamed', $oSource->Code('execute'));
	}
}
