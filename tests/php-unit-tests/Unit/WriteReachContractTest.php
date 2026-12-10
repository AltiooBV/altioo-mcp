<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAttach;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Server\ServedElements;
use Altioo\iTop\Extension\MCP\Service\Server\WriteReach;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0028: `WriteReach` mirrors, by hand, the rights each writing tool asks of a class. A mirror that is not held
 * drifts: a tool that starts to ask another right is served to an account that cannot use it, and one that stops
 * asking is withheld from an account that could.
 *
 * What the unit suite can hold, with no iTop, is the source: the `UR_ACTION_*` rights each tool reads in code (a
 * comment or a string counts for nothing, ADR 0014) are exactly the ones listed here, and `WriteReach` reads all of
 * them. A failure here means the tool's checks changed: change `WriteReach::passes()` to match, say so in the ADR,
 * and update the list. `WriteToolsServedWhereUsableTest` (integration) holds the rule itself, on every profile the
 * running iTop ships.
 */
class WriteReachContractTest extends TestCase
{
	/**
	 * The rights each tool reads in its own source, as the tool asks them of a class (the host's modify right
	 * included, for the attachment removal of ADR 0026 and the bulk tool's own).
	 *
	 * @return array<string, array{0: class-string, 1: array<int, string>}>
	 */
	public static function tools(): array
	{
		return [
			'core_object_create'         => [ObjectCreate::class, ['UR_ACTION_CREATE', 'UR_ACTION_READ']],
			// No bulk create right exists: the bulk modify one stands in for it.
			'core_object_bulk_create'    => [ObjectBulkCreate::class, ['UR_ACTION_BULK_MODIFY', 'UR_ACTION_CREATE']],
			'core_object_update'         => [ObjectUpdate::class, ['UR_ACTION_MODIFY', 'UR_ACTION_READ']],
			'core_object_bulk_update'    => [ObjectBulkUpdate::class, ['UR_ACTION_BULK_MODIFY', 'UR_ACTION_MODIFY']],
			'core_object_delete'         => [ObjectDelete::class, ['UR_ACTION_DELETE', 'UR_ACTION_MODIFY', 'UR_ACTION_READ']],
			'core_object_bulk_delete'    => [ObjectBulkDelete::class, ['UR_ACTION_BULK_DELETE', 'UR_ACTION_DELETE', 'UR_ACTION_MODIFY', 'UR_ACTION_READ']],
			'core_object_apply_stimulus' => [ObjectApplyStimulus::class, ['UR_ACTION_MODIFY', 'UR_ACTION_READ']],
			'core_object_attach'         => [ObjectAttach::class, ['UR_ACTION_CREATE', 'UR_ACTION_MODIFY', 'UR_ACTION_READ']],
		];
	}

	public function testEveryWritingToolIsOnTheListAndTheListHoldsNothingElse(): void
	{
		$this->assertSame(array_keys(self::tools()), WriteReach::TOOLS);
		$this->assertFalse(WriteReach::Governs('core_set_obsolete_data'), 'the preference tool writes no object');
	}

	/**
	 * @dataProvider tools
	 *
	 * @param class-string $sTool
	 * @param array<int, string> $aRights
	 */
	public function testTheToolAsksTheRightsWriteReachMirrors(string $sTool, array $aRights): void
	{
		$aRead = array_values(array_unique(array_filter(
			SourceCalls::OfClass($sTool)->Constants(),
			static fn (string $sSpec): bool => str_starts_with($sSpec, 'UR_ACTION_')
		)));
		sort($aRead);

		$this->assertSame($aRights, $aRead, "{$sTool} asks other rights than the ones WriteReach mirrors: change WriteReach (and doc/adr/0028) with it");
	}

	public function testApplyStimulusAsksTheTransitionRightWriteReachMirrors(): void
	{
		$oTool = SourceCalls::OfClass(ObjectApplyStimulus::class);
		$oReach = SourceCalls::OfClass(WriteReach::class);

		$this->assertTrue($oTool->HasCall('UserRights::IsStimulusAllowed'));
		$this->assertTrue($oTool->HasCall('MetaModel::HasLifecycle'));
		$this->assertTrue($oReach->HasCall('UserRights::IsStimulusAllowed'));
		// ADR 0004, Amendment 6: a transition iTop applies by itself is applied by nobody, so it serves the tool to nobody.
		$this->assertStringContainsString('StimulusUserAction', $oTool->Code());
		$this->assertStringContainsString('StimulusUserAction', $oReach->Code());
		$this->assertTrue($oReach->HasCall('MetaModel::HasLifecycle'));
	}

	public function testAttachAsksTheTwoWaysToAttachWriteReachMirrors(): void
	{
		$oTool = SourceCalls::OfClass(ObjectAttach::class);
		$oReach = SourceCalls::OfClass(WriteReach::class);

		foreach (['UserRights::IsActionAllowedOnAttribute', 'AttachmentPlugIn::IsAttachmentAllowedForObject'] as $sCall) {
			$this->assertTrue($oReach->HasCall($sCall), "WriteReach does not ask {$sCall}");
		}
		$this->assertTrue($oTool->HasCall('UserRights::IsActionAllowedOnAttribute'));
		$this->assertTrue($oTool->HasCall('\AttachmentPlugIn::IsAttachmentAllowedForObject') || $oTool->HasCall('AttachmentPlugIn::IsAttachmentAllowedForObject'));
	}

	public function testWriteReachReadsEveryRightTheToolsAsk(): void
	{
		$aReach = array_values(array_unique(array_filter(
			SourceCalls::OfClass(WriteReach::class)->Constants(),
			static fn (string $sSpec): bool => str_starts_with($sSpec, 'UR_ACTION_')
		)));
		$aTools = array_values(array_unique(array_merge(...array_column(self::tools(), 1))));
		sort($aReach);
		sort($aTools);

		$this->assertSame($aTools, $aReach);
	}

	/** The rule is decided where the served set is, and nowhere a pack could change it. */
	public function testTheRuleIsAskedWhereTheServedSetIsDecided(): void
	{
		$oServed = SourceCalls::OfClass(ServedElements::class);

		$this->assertTrue($oServed->HasCall('Altioo\iTop\Extension\MCP\Service\Server\WriteReach::SomeClassPasses', 'cannotSucceedForThisCaller'));
		$this->assertTrue($oServed->HasCall('Altioo\iTop\Extension\MCP\Helper\CoreElement::IsOwn', 'cannotSucceedForThisCaller'), 'a pack\'s tool that took the name is not asked');
		$this->assertTrue($oServed->HasCall('Altioo\iTop\Extension\MCP\Service\Server\ServedElements::cannotSucceedForThisCaller', 'isHidden'));
	}
}
