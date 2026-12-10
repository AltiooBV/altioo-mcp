<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Write\DeletionCascade;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DeletionPlan;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-12-09, R30-1: iTop's attachments module removes the files of every object a deletion removes, outside the
 * deletion plan, so a ticket whose plan said `deleted: []` lost its files all the same. Both delete tools now list them
 * beside the plan, for a dry run and the real call, and the real call counts them on the audit row (ADR 0019,
 * Amendment 1).
 *
 * @group integration
 */
class DeletionAttachmentsTest extends ItopDataTestCaseAlias
{
	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest') || !MetaModel::IsValidClass('Attachment')) {
			$this->markTestSkipped('Needs the ITIL request management and attachments modules.');
		}
		WriteSummary::Forget();
		$this->exclude([], []);
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		WriteSummary::Forget();
		UserRights::Deimpersonate();
		parent::tearDown();
	}

	private function exclude(array $aClasses, array $aAttributes): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		ExclusionPolicy::Forget();
	}

	private function aTicket(int $iFiles, string $sPrefix = 'plan'): int
	{
		$iOrg = (int)$this->CreateOrganization('AttPlan '.bin2hex(random_bytes(4)))->GetKey();
		$iTicket = (int)$this->CreateUserRequest(1, ['org_id' => $iOrg, 'caller_id' => $this->CreatePerson(1, $iOrg)->GetKey()])->GetKey();
		for ($i = 1; $i <= $iFiles; $i++) {
			$oAttachment = MetaModel::NewObject('Attachment');
			$oAttachment->Set('item_class', 'UserRequest');
			$oAttachment->Set('item_id', $iTicket);
			$oAttachment->Set('contents', new \ormDocument("x\n", 'text/plain', "{$sPrefix}-{$i}.txt"));
			$oAttachment->DBInsert();
		}

		return $iTicket;
	}

	/** @return array<int, int> The attachment keys of a ticket. */
	private function filesOf(int $iTicket): array
	{
		$aKeys = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT Attachment WHERE item_class = "UserRequest" AND item_id = :id'), [], ['id' => $iTicket]);
		while ($oFile = $oSet->Fetch()) {
			$aKeys[] = (int)$oFile->GetKey();
		}
		sort($aKeys);

		return $aKeys;
	}

	/** @return array<int, string> What the audit row would say the call wrote: `Class::id verb`. */
	private function written(): array
	{
		return array_map(static fn (array $a): string => $a['class'].'::'.$a['key'].' '.$a['verb'], WriteSummary::Operations());
	}

	public function testADryRunListsTheFilesThatGoWithTheTicketAndDeletesNothing(): void
	{
		$iTicket = $this->aTicket(2);
		$aKeys = $this->filesOf($iTicket);
		$this->assertCount(2, $aKeys);

		$aPlan = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true))['deletionPlan'];

		// The state R30-1 found: nothing in `deleted`, and files that go all the same.
		$this->assertSame([], $aPlan['deleted']);
		$this->assertCount(1, $aPlan['attachments']);
		$aEntry = $aPlan['attachments'][0];
		$this->assertSame(['UserRequest', $iTicket, 2], [$aEntry['class'], $aEntry['id'], $aEntry['count']]);
		$this->assertSame($aKeys, array_column($aEntry['files'], 'id'));
		$this->assertSame(['plan-1.txt', 'plan-2.txt'], array_column($aEntry['files'], 'filename'));
		$this->assertArrayNotHasKey('not_listed', $aEntry);
		$this->assertArrayNotHasKey('ids', $aEntry, 'the keys behind an entry are for the audit row');
		$this->assertSame($aKeys, $this->filesOf($iTicket), 'a dry run removed a file');
		$this->assertSame([], $this->written());
	}

	public function testTheRealDeletionRemovesExactlyWhatTheDryRunSaidAndCountsIt(): void
	{
		$iTicket = $this->aTicket(2);
		$aKeys = $this->filesOf($iTicket);
		$aDry = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true))['deletionPlan'];

		$aDone = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, false, false, 'clean-up'));

		$this->assertFalse($aDone['simulated']);
		$this->assertSame($aDry['attachments'], $aDone['deletionPlan']['attachments'], 'the real call said something else than the rehearsal');
		$this->assertSame([], $this->filesOf($iTicket), 'the files stayed');
		$aWritten = $this->written();
		$this->assertContains("UserRequest::{$iTicket} deleted", $aWritten);
		foreach ($aKeys as $iKey) {
			$this->assertContains("Attachment::{$iKey} deleted", $aWritten, 'a removed file is a written object: the cap and core_my_activity count it');
		}
	}

	public function testATicketWithNoFileHasNoEntry(): void
	{
		$iTicket = $this->aTicket(0);

		$aPlan = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true))['deletionPlan'];

		$this->assertSame([], $aPlan['attachments']);
		$this->assertArrayHasKey('attachments', $aPlan, 'the schema promises the list on every plan');
	}

	public function testFilesPastTheFirstTwentyAreCountedNotNamed(): void
	{
		$iTicket = $this->aTicket(22);

		$aEntry = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true))['deletionPlan']['attachments'][0];

		$this->assertSame(22, $aEntry['count']);
		$this->assertCount(20, $aEntry['files']);
		$this->assertSame(2, $aEntry['not_listed']);
	}

	public function testBulkSaysItPerObjectOnADryRunAndOnTheRealCall(): void
	{
		$iWith = $this->aTicket(2, 'bulk');
		$iWithout = $this->aTicket(0);
		$aKeys = $this->filesOf($iWith);

		$aDry = ToolOutput::Decode(ObjectBulkDelete::execute('UserRequest', [$iWith, $iWithout], true));
		$this->assertTrue($aDry['simulated']);
		$aPlans = [];
		foreach ($aDry['objects'] as $aRow) {
			$aPlans[$aRow['id']] = $aRow['deletionPlan']['attachments'];
		}
		$this->assertSame([], $aPlans[$iWithout]);
		$this->assertCount(1, $aPlans[$iWith]);
		$this->assertSame(['bulk-1.txt', 'bulk-2.txt'], array_column($aPlans[$iWith][0]['files'], 'filename'));
		$this->assertSame($aKeys, $this->filesOf($iWith), 'a dry run removed a file');
		$this->assertSame([], $this->written());

		$aDone = ToolOutput::Decode(ObjectBulkDelete::execute('UserRequest', [$iWith, $iWithout], false, 'bulk clean-up'));

		$this->assertTrue($aDone['all_succeeded'], json_encode($aDone));
		$this->assertSame([], $this->filesOf($iWith));
		$aRealPlans = [];
		foreach ($aDone['objects'] as $aRow) {
			$aRealPlans[$aRow['id']] = $aRow['deletionPlan']['attachments'];
		}
		$this->assertSame($aPlans, $aRealPlans);
		$aWritten = $this->written();
		foreach ($aKeys as $iKey) {
			$this->assertContains("Attachment::{$iKey} deleted", $aWritten);
		}
		$this->assertCount(2 + 2, array_filter($aWritten, static fn (string $s): bool => str_ends_with($s, ' deleted')), 'two tickets and two files');
	}

	public function testTheNamesOfTheFilesAreMarkedAsTextOthersWrote(): void
	{
		$iTicket = $this->aTicket(1);

		$aOut = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true));

		$this->assertContains('deletionPlan.attachments[].files[].filename', $aOut['untrusted_text']['fields']);
	}

	public function testAnExcludedContentsLeavesTheFilesCountedAndTheirNamesOut(): void
	{
		$iTicket = $this->aTicket(2);
		$this->exclude([], ['Attachment' => ['contents']]);

		$aEntry = ToolOutput::Decode(ObjectDelete::execute('UserRequest', $iTicket, true))['deletionPlan']['attachments'][0];

		$this->assertSame(2, $aEntry['count']);
		$this->assertSame([], array_filter(array_column($aEntry['files'], 'filename')), 'an excluded attribute was named');
		$this->assertStringNotContainsString('plan-1.txt', json_encode($aEntry));
	}

	/**
	 * R31-PA-1: a pack's delete tool serialises the plan with the method this module documents. Without the files it was told
	 * "none", though iTop removes them, and an excluded `Attachment` was never refused. Now the method asks for them itself, and
	 * remembers what `PlanAttachments()` answered for the plan once the files are gone.
	 */
	public function testAPlanSerialisedWithoutItsFilesAsksForThem(): void
	{
		$iTicket = $this->aTicket(2, 'pack');
		$oPlan = new DeletionPlan();
		$this->assertTrue(MetaModel::GetObject('UserRequest', $iTicket)->CheckToDelete($oPlan));

		$aPlan = DeletionCascade::SerializeDeletionPlan($oPlan, 'UserRequest', $iTicket);

		$this->assertCount(1, $aPlan['attachments'], 'the files that go with the ticket are said, not reported as none');
		$this->assertSame(2, $aPlan['attachments'][0]['count']);
		$this->assertArrayNotHasKey('ids', $aPlan['attachments'][0]);

		// Asked before the write, as a tool does, then serialised after the files are gone.
		$aAsked = DeletionCascade::PlanAttachments($oPlan, "UserRequest::{$iTicket}");
		MetaModel::GetObject('UserRequest', $iTicket)->DBDelete();
		$aAfter = DeletionCascade::SerializeDeletionPlan($oPlan, 'UserRequest', $iTicket);
		$this->assertSame(2, $aAfter['attachments'][0]['count'], 'what was asked before the write is said after it');
		$this->assertCount(1, $aAsked);
	}

	public function testAPlanSerialisedWithoutItsFilesRefusesWhenTheyAreExcluded(): void
	{
		$iTicket = $this->aTicket(1, 'pack-excluded');
		$oPlan = new DeletionPlan();
		MetaModel::GetObject('UserRequest', $iTicket)->CheckToDelete($oPlan);
		$this->exclude(['Attachment'], []);

		try {
			DeletionCascade::SerializeDeletionPlan($oPlan, 'UserRequest', $iTicket);
			$this->fail('the plan was described without the files it hides');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('related objects this channel does not serve', $e->getMessage());
			$this->assertStringNotContainsString('Attachment', $e->getMessage());
		}
	}

	/**
	 * ADR 0012: an excluded class is absent, and a plan that shows less than what happens is refused, as one that reaches
	 * another excluded class is, naming nothing. A ticket with no file is not affected.
	 */
	public function testADeletionThatWouldRemoveFilesTheChannelDoesNotServeIsRefusedWithoutNamingThem(): void
	{
		$iWith = $this->aTicket(2, 'excluded');
		$iWithout = $this->aTicket(0);
		$this->exclude(['Attachment'], []);

		foreach ([true, false] as $bSimulate) {
			try {
				ObjectDelete::execute('UserRequest', $iWith, $bSimulate);
				$this->fail('the deletion went ahead');
			} catch (ToolCallException $e) {
				$this->assertStringContainsString('related objects this channel does not serve', $e->getMessage());
				$this->assertStringNotContainsString('Attachment', $e->getMessage());
				$this->assertStringNotContainsString('excluded-', $e->getMessage());
			}
		}
		$this->assertCount(2, $this->filesOf($iWith), 'a refused deletion removed a file');
		$this->assertNotNull(MetaModel::GetObject('UserRequest', $iWith, false));

		$aBulk = ToolOutput::Decode(ObjectBulkDelete::execute('UserRequest', [$iWith, $iWithout], false));
		$aStatus = [];
		foreach ($aBulk['objects'] as $aRow) {
			$aStatus[$aRow['id']] = $aRow['status'];
		}
		$this->assertSame('error', $aStatus[$iWith]);
		$this->assertSame('ok', $aStatus[$iWithout], 'the row with no file is not held back by the other');
		$this->assertCount(2, $this->filesOf($iWith));
		$this->assertNull(MetaModel::GetObject('UserRequest', $iWithout, false));
		$this->assertNotNull(MetaModel::GetObject('UserRequest', $iWith, false));
		$this->assertStringNotContainsString('excluded-', json_encode($aBulk));
	}
}
