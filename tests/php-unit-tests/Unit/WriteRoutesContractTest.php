<?php
/**
 * @copyright Copyright (C) 2026 Altioo
 * @license   https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Core\CoreExtensions;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAttach;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * The routes that write, listed, and what each of them must do (review 2026-11-27, R27-AR-1).
 *
 * Two rules were held route by route with nothing listing the routes, and the routes nobody listed broke them: an
 * attachment is added and removed under the object it belongs to (ADR 0026, and 0011 for the portal), which the
 * generic write tools never asked (R27-RT-2); and what a call wrote is counted by the write cap and listed to its
 * user (ADR 0019), which was nothing for a class iTop keeps no history of (R27-HA-2). The tools are found through
 * the registry, so a write tool added later fails here until it is put on a list.
 */
class WriteRoutesContractTest extends TestCase
{
	/** Tools whose caller names the class they write: each refuses an attachment, in this method, before it goes on. */
	private const REFUSE_AN_ATTACHMENT = [
		// tool                     method,    the first thing it must refuse before
		'core_object_create'      => ['execute', 'MetaModel::NewObject'],
		'core_object_update'      => ['execute', ObjectQuery::class.'::ById'],
		'core_object_bulk_create' => ['execute', WriteCap::class.'::RefusalFor'],
		'core_object_bulk_update' => ['execute', WriteCap::class.'::RefusalFor'],
		// Adds an attachment to an object it has asked about, and refuses an attachment as that object.
		'core_object_attach'      => ['target', ObjectQuery::class.'::ById'],
	];

	/** Tools that remove an attachment, and ask the object it belongs to whether this account may (ADR 0026). */
	private const ASK_THE_HOST = ['core_object_delete', 'core_object_bulk_delete'];

	/** Tools that can write no attachment, with the reason. */
	private const WRITE_NO_ATTACHMENT = [
		'core_object_apply_stimulus' => 'moves an object through its lifecycle, and an Attachment has none (AttachmentRoutesTest)',
		'core_set_obsolete_data'     => 'writes the caller\'s own display preference',
	];

	/** Writing tools that say nothing of their own to the audit row, with the reason. */
	private const SAY_NOTHING = [
		'core_object_apply_stimulus' => 'moves an object through its lifecycle, which iTop records for every class that has one (AttachmentRoutesTest)',
		'core_set_obsolete_data'     => 'writes the caller\'s own display preference, exempt from the cap as well (ADR 0019)',
	];

	protected function setUp(): void
	{
		parent::setUp();
		MCPRegistry::Clear();
		CoreExtensions::RegisterServiceProvider();
	}

	protected function tearDown(): void
	{
		MCPRegistry::Clear();
		parent::tearDown();
	}

	/** @return array<string, object> Every registered tool graded write or delete, by name. */
	private static function writingTools(): array
	{
		$aTools = [];
		foreach (MCPRegistry::GetTools() as $sName => $oTool) {
			$aHints = $oTool->getAnnotations()->jsonSerialize();
			$sCapability = AccessPolicy::CapabilityOf(
				array_key_exists('readOnlyHint', $aHints) ? (bool)$aHints['readOnlyHint'] : null,
				array_key_exists('destructiveHint', $aHints) ? (bool)$aHints['destructiveHint'] : null
			);
			if ($sCapability !== AccessPolicy::CAPABILITY_READ) {
				$aTools[$sName] = $oTool;
			}
		}

		return $aTools;
	}

	public function testEveryWritingToolIsOnAListForAttachments(): void
	{
		$aListed = array_merge(array_keys(self::REFUSE_AN_ATTACHMENT), self::ASK_THE_HOST, array_keys(self::WRITE_NO_ATTACHMENT));

		$this->assertEqualsCanonicalizing(
			$aListed,
			array_keys(self::writingTools()),
			'a tool that writes is on none of the lists, or a listed one is gone: decide whether it refuses an attachment,'
			.' asks the object it belongs to, or can write none (ADR 0026, Amendment 1)'
		);
	}

	public function testTheToolsThatTakeAClassRefuseAnAttachmentBeforeTheyWrite(): void
	{
		$aTools = self::writingTools();
		foreach (self::REFUSE_AN_ATTACHMENT as $sName => [$sMethod, $sBefore]) {
			$oSource = SourceCalls::OfClass($aTools[$sName]);

			$this->assertTrue(
				$oSource->CallsInOrder([AttachmentReservation::class.'::IsReserved', AttachmentReservation::class.'::Refusal'], $sMethod),
				"{$sName} does not refuse an attachment in {$sMethod}()"
			);
			$this->assertTrue(
				$oSource->CallsInOrder([AttachmentReservation::class.'::IsReserved', $sBefore], $sMethod),
				"{$sName} reaches {$sBefore} before it has refused an attachment"
			);
		}
	}

	public function testTheAttachToolRefusesBeforeEitherOfItsWrites(): void
	{
		$this->assertTrue(
			SourceCalls::OfClass(ObjectAttach::class)->CallsInOrder([ObjectAttach::class.'::target', ObjectAttach::class.'::asAttachment', ObjectAttach::class.'::asAttribute'], 'execute'),
			'both ways the attach tool writes go through target(), which is where an attachment is refused and the object asked'
		);
	}

	/** ADR 0026, Amendment 5: what may not be removed from a frozen object may not be added to it, and a missing question refuses. */
	public function testTheAttachToolAsksWhetherTheObjectIsFrozen(): void
	{
		$sCode = SourceCalls::OfClass(ObjectAttach::class)->Code();
		$iGuard = strpos($sCode, "!method_exists('AttachmentPlugIn','IsReadonlyState')");
		$iQuestion = strpos($sCode, 'AttachmentPlugIn::IsReadonlyState($oTarget');

		$this->assertNotFalse($iGuard, 'the freeze is skipped when the question is gone');
		$this->assertNotFalse($iQuestion, 'a file is added to a frozen object');
		$this->assertLessThan($iQuestion, $iGuard, 'the question is asked before it is known to exist');
	}

	public function testTheDeletingToolsAskTheObjectAnAttachmentBelongsTo(): void
	{
		$aTools = self::writingTools();
		foreach (self::ASK_THE_HOST as $sName) {
			$sCode = SourceCalls::OfClass($aTools[$sName])->Code();

			$this->assertStringContainsString("->Get('item_class')", $sCode, "{$sName} does not read the object an attachment belongs to");
			$this->assertStringContainsString(
				'UserRights::IsActionAllowed(get_class($oAttachmentHost),UR_ACTION_MODIFY,$oHostSet)!==UR_ALLOWED_YES',
				$sCode,
				"{$sName} removes an attachment without asking whether this account may change its object"
			);
			$this->assertStringContainsString('IsReadonlyState($oAttachmentHost', $sCode, "{$sName} removes an attachment of a frozen object");
			// ADR 0026, Amendment 2 (2026-12-03, "Yes, both"): where the attachments module exists and no longer has the question, the
			// removal is refused, not let through. The guard is ordered before the question, and refuses.
			$this->assertStringContainsString("class_exists('AttachmentPlugIn')&&!method_exists('AttachmentPlugIn','IsReadonlyState')", $sCode, "{$sName} skips the freeze when the question is gone");
			$this->assertLessThan(
				strpos($sCode, 'AttachmentPlugIn::IsReadonlyState($oAttachmentHost'),
				strpos($sCode, "!method_exists('AttachmentPlugIn','IsReadonlyState')"),
				"{$sName} asks the question before it checks that the question exists"
			);
			$this->assertStringNotContainsString("method_exists('AttachmentPlugIn','IsReadonlyState')&&", $sCode, "{$sName} lets the removal through when the question is gone");
		}
	}

	/**
	 * Each method that stores or removes an object says so for the audit row, so that a class iTop keeps no history of
	 * is counted by the write cap and listed to its user (ADR 0019, Amendment 1).
	 */
	public function testEveryMethodThatWritesAnObjectSaysSo(): void
	{
		$aTools = self::writingTools();
		$iChecked = 0;
		foreach ($aTools as $sName => $oTool) {
			if (isset(self::SAY_NOTHING[$sName])) {
				continue;
			}
			$oSource = SourceCalls::OfClass($oTool);
			$aWriting = array_unique(array_merge(
				$oSource->MethodsCalling('->DBInsert'),
				$oSource->MethodsCalling('->DBInsertNoReload'),
				$oSource->MethodsCalling('->DBUpdate'),
				$oSource->MethodsCalling('->DBDelete')
			));
			// The line the attach tool leaves in iTop's own history is not an object the caller wrote.
			$aWriting = array_diff($aWriting, ['leaveHistoryTrace']);
			$this->assertNotEmpty($aWriting, "{$sName} is graded as writing and stores nothing this test can see");

			foreach ($aWriting as $sMethod) {
				$iChecked++;
				$this->assertTrue(
					$oSource->HasCall(WriteSummary::class.'::Note', $sMethod)
					|| $oSource->HasCall(WriteSummary::class.'::NoteUpdate', $sMethod)
					|| $oSource->HasCall(WriteSummary::class.'::NoteDeletion', $sMethod),
					"{$sName}: {$sMethod}() writes and tells the audit row nothing, so a class iTop keeps no history of is counted as nothing written"
				);
			}
			$this->assertTrue($oSource->HasCall(ChangeTracking::class.'::Explain'), "{$sName} writes outside the change");
		}
		$this->assertGreaterThanOrEqual(7, $iChecked);
	}

	public function testTheReservationCoversTheAttachmentClassAndNothingElse(): void
	{
		$this->assertTrue(AttachmentReservation::IsReserved('Attachment'));
		$this->assertTrue(AttachmentReservation::IsReserved('attachment'), 'case is not what decides it');
		$this->assertFalse(AttachmentReservation::IsReserved('UserRequest'));
		$this->assertFalse(AttachmentReservation::IsReserved('InlineImage'));
	}
}
