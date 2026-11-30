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

		$this->assertSame(['string', 'string', 'string'], $aTypes);
		$this->assertFalse(SourceCalls::OfClass(ExclusionPolicy::class)->HasCallTo('HasAValue', 'RefusalToTransition'));
		$this->assertFalse(SourceCalls::OfClass(ExclusionPolicy::class)->HasCallTo('Get', 'RefusalToTransition'));
	}

	/** Only what the mode asks for is looked at, and it is asked before any value is set, as the portal builds its form. */
	public function testOnlyWhatTheModeAsksForIsLookedAt(): void
	{
		$oSource = SourceCalls::OfClass(ObjectApplyStimulus::class);

		$this->assertTrue($oSource->CallsInOrder(['->MandatoryForStimulus', WriteValues::class.'::Validated', '->HasAValue'], 'execute'));
		$this->assertStringContainsString('foreach($aAskedas$sAttCode)', $oSource->Code('execute'), 'the missing attributes are not taken from what the mode asks for');
		$this->assertSame(['execute'], $oSource->MethodsCalling('->HasAValue'), 'a second place decides what is missing');
	}

	public function testAPortalAsksForWhatItsTransitionFormLetsTheUserSet(): void
	{
		$oSource = SourceCalls::OfClass(PortalAccess::class);

		$this->assertTrue($oSource->HasCallTo('TransitionFields', 'MandatoryForStimulus'));
		$this->assertTrue($oSource->HasCall(PortalAccess::class.'::Settable', 'MandatoryForStimulus'));
	}
}
