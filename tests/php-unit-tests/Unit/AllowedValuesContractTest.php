<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAllowedValues;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0027 and ADR 0014: the list of what a key accepts is held to the checks of a read, in the tool's own source, and
 * a refusal over a key says no more than the tool would.
 *
 * `AllowedValues::Refusal()` is the one shared helper that carries those checks, so it is named here and its body is
 * pinned, as ADR 0014 asks of a helper that carries a check.
 */
class AllowedValuesContractTest extends TestCase
{
	public function testTheToolAsksTheSharedRefusalAndTheAccessOfAGetInItsOwnSource(): void
	{
		$oSource = SourceCalls::OfClass(ObjectAllowedValues::class);

		$this->assertTrue($oSource->HasCall(AllowedValues::class.'::Refusal'), 'the class, the attribute, the filter classes and the exclusions');
		$this->assertTrue($oSource->HasCall(ObjectAccess::class.'::Current'), 'the access of the mode');
		$this->assertTrue($oSource->HasCallTo('Readable'), 'an existing object is read as core_object_get reads it');
		$this->assertTrue($oSource->CallsInOrder([AllowedValues::class.'::HiddenRefusal', AllowedValues::class.'::Choices']), 'what the object\'s form hides, before the list (doc/adr/0004, Amendment 5)');
		$this->assertTrue($oSource->HasCallTo('RefusalToSet'), 'the portal\'s form');
	}

	public function testTheSharedRefusalHoldsEveryCheckOfARead(): void
	{
		$oSource = SourceCalls::OfClass(AllowedValues::class);

		foreach ([
			ExclusionPolicy::class.'::Serves',
			ExclusionPolicy::class.'::ExcludesAttribute',
			ExclusionPolicy::class.'::ExcludesClass',
			ExclusionSearches::class.'::ClassesNamed',
			ExclusionSearches::class.'::OqlRefusal',
			'UserRights::IsActionAllowed',
			'UserRights::IsActionAllowedOnAttribute',
		] as $sCall) {
			$this->assertTrue($oSource->HasCall($sCall, 'Refusal'), $sCall.' is asked by AllowedValues::Refusal()');
		}
		$this->assertTrue($oSource->HasCall('ChangeLogReservation::IsReserved', 'Refusal') || $oSource->HasCallTo('IsReserved', 'Refusal'), 'the change log is reserved');
	}

	public function testEveryListInARefusalAsksTheSameRefusalFirst(): void
	{
		$oSource = SourceCalls::OfClass(AllowedValues::class);

		$this->assertTrue($oSource->HasCall(AllowedValues::class.'::Refusal', 'ChoicesFor') || $oSource->HasCallTo('Refusal', 'ChoicesFor'));
		$this->assertTrue($oSource->HasCallTo('RefusalToSet', 'ChoicesFor'), 'a field outside the portal\'s form gets no list');
		$this->assertTrue($oSource->HasCallTo('HiddenRefusal', 'ChoicesFor'), 'nor does one that follows what the object\'s form hides');
	}

	/** @return array<string, array{0: class-string}> */
	public static function writingToolsProvider(): array
	{
		return [
			'create'   => [ObjectCreate::class],
			'update'   => [ObjectUpdate::class],
			'stimulus' => [ObjectApplyStimulus::class],
			'bulk create' => [ObjectBulkCreate::class],
			'bulk update' => [ObjectBulkUpdate::class],
		];
	}

	/**
	 * @dataProvider writingToolsProvider
	 * @param class-string $sTool
	 */
	public function testEveryWritingToolListsWhatAKeyItRefusedAccepts(string $sTool): void
	{
		$this->assertTrue(
			SourceCalls::OfClass($sTool)->HasCall(AllowedValues::class.'::ChoicesFor'),
			$sTool.' refuses over a key without saying what the key accepts'
		);
	}
}
