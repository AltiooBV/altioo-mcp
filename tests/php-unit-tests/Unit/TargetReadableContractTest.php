<?php
/**
 * @copyright Copyright (C) 2026 Altioo
 * @license   https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalDescription;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\TargetReadable;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Service\Server\ServedElements;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0030 (a key's label is served only where its target is readable) and ADR 0028 Amendment 2
 * (`core_object_allowed_values` in portal mode): the checks live in shared code, so the contract tests are
 * taught where, and the portal's fail-closed answer is held here without an iTop.
 */
class TargetReadableContractTest extends TestCase
{
	protected function tearDown(): void
	{
		TargetReadable::Forget();
		PortalMode::Forget();
	}

	public function testEveryRouteThatServesAFieldAsksTheOnePlaceThatDecidesIt(): void
	{
		$oSerializer = SourceCalls::OfClass(ObjectSerializer::class);

		$this->assertTrue($oSerializer->HasCallTo('NamesUnreadableTarget', 'MayReadAttribute'), 'every attribute of every route is asked here');
		$this->assertLessThan(strpos($oSerializer->Code('MayReadAttribute'), 'IsActionAllowedOnAttribute'), strpos($oSerializer->Code('MayReadAttribute'), 'NamesUnreadableTarget'), 'asked before the rights on the attribute');
		$this->assertTrue($oSerializer->HasCall(TargetReadable::class.'::InPortal', 'NamesUnreadableTarget'));
		$this->assertTrue($oSerializer->HasCall('UserRights::IsActionAllowed', 'NamesUnreadableTarget'));
		$this->assertTrue($oSerializer->HasCall(ExclusionPolicy::class.'::Serves', 'NamesUnreadableTarget'));
		$this->assertTrue($oSerializer->HasCall(ChangeLogReservation::class.'::IsReserved', 'NamesUnreadableTarget'));
		$this->assertStringContainsString('catch(Throwable$e){', str_replace(' ', '', $oSerializer->Code('NamesUnreadableTarget')));
		$this->assertStringContainsString('returntrue;', str_replace([' ', "\n", "\t"], '', $oSerializer->Code('NamesUnreadableTarget')), 'a name that cannot be shown to be readable is not shown');
	}

	public function testThePortalIsAskedOfTheAccessOfTheRequestAndLosesItWhenClosed(): void
	{
		$this->assertTrue(SourceCalls::OfClass(RequestScope::class)->HasCall(TargetReadable::class.'::Remember', 'EnterPortal'));
		$this->assertTrue(SourceCalls::OfClass(RequestScope::class)->HasCall(TargetReadable::class.'::Forget', 'Close'));
		$this->assertTrue(SourceCalls::OfClass(RequestScope::class)->HasCall(ObjectAccess::class.'::Current', 'EnterPortal'));
	}

	public function testPortalModeWithNobodyToAskServesNoName(): void
	{
		$this->assertNull(TargetReadable::InPortal('Person', 1), 'the console asks the class right instead');

		PortalMode::Remember('itop-portal');
		$this->assertFalse(TargetReadable::InPortal('Person', 1), 'portal mode with nothing remembered serves no name, never every name');

		TargetReadable::Remember(static fn (string $sClass, int $iId): bool => $sClass === 'Person' && $iId === 1);
		$this->assertTrue(TargetReadable::InPortal('Person', 1));
		$this->assertFalse(TargetReadable::InPortal('Person', 2));
		$this->assertFalse(TargetReadable::InPortal('User', 1));
	}

	/**
	 * `OffersAKeyToFill()` skips a class on cheap answers before building its write set. That serves the tool to the same
	 * callers only while `WriteSet()` is null in the cases skipped, and `Stimuli()` is empty whenever it is: held here.
	 */
	public function testTheCheapPortalGateSkipsOnlyWhatTheWriteSetAlreadyRefuses(): void
	{
		$oPolicy = SourceCalls::OfClass(\Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy::class);
		$sWriteSet = str_replace([' ', "\n", "\t"], '', $oPolicy->Code('WriteSet'));
		$this->assertStringContainsString('UserRights::IsActionAllowed($sClass,UR_ACTION_MODIFY)===UR_ALLOWED_NO', $sWriteSet, 'the class-level modify skip is the one WriteSet() makes first');
		$this->assertStringContainsString('returnnull', $sWriteSet);

		$sStimuli = str_replace([' ', "\n", "\t"], '', $oPolicy->Code('Stimuli'));
		$this->assertStringStartsWith('if($this->WriteSet($sClass)===null){return[];}', substr($sStimuli, strpos($sStimuli, '{') + 1), 'a class with no write set has no stimuli, so asking Stimuli() first cannot serve it');

		$sGate = str_replace([' ', "\n", "\t"], '', SourceCalls::OfClass(PortalDescription::class)->Code('OffersAKeyToFill'));
		$this->assertStringContainsString('UserRights::IsActionAllowed($sClass,UR_ACTION_MODIFY)===UR_ALLOWED_NO', $sGate);
		$this->assertStringContainsString('$oPolicy->WriteSet($sClass)===null', $sGate, 'the key path still needs the write set');
		$this->assertStringNotContainsString('ServesWrites', $sGate, 'the answer to whether a write tool is served is built from the served tools, this one included: asking it here never ends');
	}

	public function testAllowedValuesInPortalModeIsDecidedWhereTheOtherWithheldToolsAre(): void
	{
		$oServed = SourceCalls::OfClass(ServedElements::class);

		$this->assertTrue($oServed->HasCall(PortalDescription::class.'::OffersAKeyToFill', 'cannotSucceedForThisCaller'));
		$this->assertTrue($oServed->HasCallTo('cannotSucceedForThisCaller', 'isHidden'));
		$this->assertStringContainsString('core_object_allowed_values', $oServed->Code('cannotSucceedForThisCaller'));
		$this->assertTrue($oServed->HasCall(PortalMode::class.'::Current', 'cannotSucceedForThisCaller'), 'the console is never asked: it asks a read right only');

		$oDescription = SourceCalls::OfClass(PortalDescription::class);
		$this->assertTrue($oDescription->HasCallTo('servedCreateActions', 'OffersAKeyToFill'), 'a create action listed is a way to ask about a new object');
		$this->assertTrue($oDescription->HasCall(\Altioo\iTop\Extension\MCP\Service\Portal\PortalAccess::class.'::Settable', 'OffersAKeyToFill'), 'an edit form that lets the user set a key');
	}
}
