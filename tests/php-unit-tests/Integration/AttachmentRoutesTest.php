<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Controller\CallLog;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassList;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassSchema;
use Altioo\iTop\Extension\MCP\Core\Tools\MyActivity;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAttach;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use AltiooEventMCPService;
use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * Review of 2026-11-27, against a database: the tools that write objects refuse an attachment (R27-RT-2, ADR 0026,
 * Amendment 1), and a write of what iTop keeps no history of is counted, listed and held to the write cap (R27-HA-2,
 * ADR 0019, Amendment 1). The unit suite holds the list of routes (WriteRoutesContractTest).
 *
 * @group integration
 */
class AttachmentRoutesTest extends ItopDataTestCaseAlias
{
	protected function setUp(): void
	{
		parent::setUp();
		$iOrg = (int)$this->CreateOrganization('Routes '.bin2hex(random_bytes(4)))->GetKey();
		$iProfile = (int)(new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = "Administrator"')))->Fetch()->GetKey();
		$sLogin = 'routes-'.bin2hex(random_bytes(3));
		$this->CreateUser($sLogin, $iProfile, 'Routes-'.bin2hex(random_bytes(3)).'-1!', (int)$this->CreatePerson(1, $iOrg)->GetKey());
		UserRights::Login($sLogin);
	}

	protected function tearDown(): void
	{
		$this->cap(0);
		RequestScope::Close();
		parent::tearDown();
	}

	private function cap(int $iCap): void
	{
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_MAX_WRITES_PER_HOUR, $iCap);
	}

	private function aTicket(): int
	{
		if (!MetaModel::IsValidClass('UserRequest') || !MetaModel::IsValidClass('Attachment')) {
			$this->markTestSkipped('Needs the ITIL request management and attachments modules.');
		}
		$iOrg = (int)$this->CreateOrganization('RoutesTicket '.bin2hex(random_bytes(4)))->GetKey();

		return (int)$this->CreateUserRequest(1, ['org_id' => $iOrg, 'caller_id' => $this->CreatePerson(2, $iOrg)->GetKey()])->GetKey();
	}

	/**
	 * One MCP call, answered, then audited as the controller does; each call is its own request.
	 *
	 * @return array{0: mixed, 1: AltiooEventMCPService} The answer, and the audit row the call left.
	 */
	private function call(string $sTool, callable $fn): array
	{
		RequestScope::Close();
		CMDBObject::SetCurrentChange(null);
		ChangeTracking::ForRequest(null);
		$mAnswer = null;
		try {
			$mAnswer = $fn();
		} finally {
			$oResult = new MCPResult(MCPResult::OK, 'tools/call answered');
			$oResult->mcpMethod = 'tools/call';
			$oResult->mcpName = $sTool;
			$oResult->requestParams = '{}';
			CallLog::LogIfConfigured($oResult);
			CMDBObject::SetCurrentChange(null);
			RequestScope::Close();
		}
		$oRows = new DBObjectSet(
			DBObjectSearch::FromOQL_AllData('SELECT AltiooEventMCPService WHERE user_id = :user'),
			['id' => false],
			['user' => (int)\CMDBChange::GetCurrentUserId()],
			null,
			1
		);
		$oRow = $oRows->Fetch();
		$this->assertNotNull($oRow, 'the call left no audit row');

		return [$mAnswer, $oRow];
	}

	/** @return array<string, array{0: callable(int, int): mixed}> Each route that writes an attachment as an object, given the attachment and its ticket. */
	public static function refusedRouteProvider(): array
	{
		$aPlant = static fn (int $iTicket): array => [
			'item_class' => 'UserRequest', 'item_id' => $iTicket, 'item_org_id' => 1,
			'contents'   => ['data' => base64_encode('planted'), 'filename' => 'planted.txt', 'mimetype' => 'text/plain'],
		];
		$aRoutes = [];
		foreach (['dry run' => true, 'real' => false] as $sWhen => $bSimulate) {
			$aRoutes["create, $sWhen"] = [static fn (int $iAttachment, int $iTicket) => ObjectCreate::execute('Attachment', $aPlant($iTicket), $bSimulate)];
			$aRoutes["bulk create, $sWhen"] = [static fn (int $iAttachment, int $iTicket) => ObjectBulkCreate::execute('Attachment', [$aPlant($iTicket)], $bSimulate)];
			$aRoutes["update of its object, $sWhen"] = [static fn (int $iAttachment, int $iTicket) => ObjectUpdate::execute('Attachment', $iAttachment, ['item_id' => $iTicket + 1], $bSimulate)];
			$aRoutes["update of its file, $sWhen"] = [static fn (int $iAttachment) => ObjectUpdate::execute('Attachment', $iAttachment, ['contents' => ['data' => base64_encode('OVERWRITTEN'), 'filename' => 'o.txt', 'mimetype' => 'text/plain']], $bSimulate)];
			$aRoutes["bulk update, $sWhen"] = [static fn (int $iAttachment, int $iTicket) => ObjectBulkUpdate::execute('Attachment', [$iAttachment], ['item_id' => $iTicket + 1], $bSimulate)];
			$aRoutes["attach with att_code, $sWhen"] = [static fn (int $iAttachment) => ObjectAttach::execute('Attachment', $iAttachment, 'o.txt', base64_encode('OVERWRITTEN'), 'text/plain', 'contents', $bSimulate)];
			$aRoutes["attach to an attachment, $sWhen"] = [static fn (int $iAttachment) => ObjectAttach::execute('Attachment', $iAttachment, 'o.txt', base64_encode('OVERWRITTEN'), 'text/plain', null, $bSimulate)];
		}

		return $aRoutes;
	}

	/**
	 * R27-RT-2: as an administrator, who holds every right, so that nothing but the rule can be what refuses.
	 *
	 * @dataProvider refusedRouteProvider
	 */
	public function testAnAttachmentIsNotWrittenAsAnObject(callable $fRoute): void
	{
		$iTicket = $this->aTicket();
		$iAttachment = (int)ToolOutput::Decode(ObjectAttach::execute('UserRequest', $iTicket, 'kept.txt', base64_encode('kept'), 'text/plain', null, false))['id'];
		$iBefore = (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT Attachment')))->Count();

		try {
			$fRoute($iAttachment, $iTicket);
			$this->fail('the route must be refused');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('core_object_attach', $e->getMessage());
			$this->assertStringContainsString('core_object_delete', $e->getMessage());
		}

		$this->assertSame($iBefore, (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT Attachment')))->Count(), 'an attachment was created');
		$oAttachment = MetaModel::GetObject('Attachment', $iAttachment, true, true);
		$this->assertSame($iTicket, (int)$oAttachment->Get('item_id'), 'the attachment moved');
		$this->assertSame('kept', $oAttachment->Get('contents')->GetData(), 'the file was replaced');
	}

	/**
	 * The two ways in and out still work, and each counts as the one object the file is on (ADR 0019), with no second
	 * count for the attachment itself, which iTop keeps no history of.
	 */
	/**
	 * A-left-1: the class list and the schema graded create and modify on `Attachment` by the account's rights, "yes" for an
	 * administrator, so an agent learned of the refusal above by calling. They say what the tools do: not offered, and by
	 * which tools a file is added and removed. A class the rule does not concern is graded as before.
	 */
	public function testTheClassListAndTheSchemaDoNotOfferWhatTheGenericToolsRefuse(): void
	{
		if (!MetaModel::IsValidClass('Attachment') || !MetaModel::IsValidClass('Organization')) {
			$this->markTestSkipped('Needs the attachments module.');
		}

		$aSchema = ToolOutput::Decode(ClassSchema::execute('Attachment'));
		foreach (['create', 'bulkCreate', 'modify', 'bulkModify'] as $sGate) {
			$this->assertSame('no', $aSchema['rights'][$sGate], $sGate);
		}
		$this->assertSame('yes', $aSchema['rights']['read'], 'reading is unaffected');
		$this->assertStringContainsString('core_object_attach', $aSchema['rights']['restricted']);
		$this->assertStringContainsString('core_object_delete', $aSchema['rights']['restricted']);
		foreach ($aSchema['attributes'] as $sAttCode => $aAttribute) {
			$this->assertSame('no', $aAttribute['modify'], "Attachment.{$sAttCode}");
		}

		$aListed = array_column(ToolOutput::Decode(ClassList::execute('', 'attachment', '*'))['classes'], null, 'class');
		$this->assertSame('no', $aListed['Attachment']['rights']['create']);
		$this->assertSame('no', $aListed['Attachment']['rights']['modify']);
		$aMayCreate = array_column(ToolOutput::Decode(ClassList::execute('', 'attachment', 'create'))['classes'], 'class');
		$this->assertNotContains('Attachment', $aMayCreate, '"what can I create" does not offer it');

		$aOrganization = ToolOutput::Decode(ClassSchema::execute('Organization'));
		$this->assertSame('yes', $aOrganization['rights']['create'], 'a class the rule does not concern');
		$this->assertNull($aOrganization['rights']['restricted']);
	}

	public function testAddingAndRemovingAFileCountsTheObjectItIsOnOnce(): void
	{
		$iTicket = $this->aTicket();

		[$mDone, $oAttached] = $this->call('core_object_attach', static fn () => ObjectAttach::execute('UserRequest', $iTicket, 'in.txt', base64_encode('in'), 'text/plain', null, false));
		$this->assertSame(1, (int)$oAttached->Get('written_objects'));
		$this->assertSame("UserRequest::$iTicket attached", $oAttached->Get('changed_objects'));

		[, $oRemoved] = $this->call('core_object_delete', static fn () => ObjectDelete::execute('Attachment', (int)ToolOutput::Decode($mDone)['id'], false));
		$this->assertSame(1, (int)$oRemoved->Get('written_objects'));
		$this->assertSame("UserRequest::$iTicket detached", $oRemoved->Get('changed_objects'));

		[$mSecond] = $this->call('core_object_attach', static fn () => ObjectAttach::execute('UserRequest', $iTicket, 'two.txt', base64_encode('two'), 'text/plain', null, false));
		[, $oBulk] = $this->call('core_object_bulk_delete', static fn () => ObjectBulkDelete::execute('Attachment', [(int)ToolOutput::Decode($mSecond)['id']], false));
		$this->assertSame(1, (int)$oBulk->Get('written_objects'));
		$this->assertSame("UserRequest::$iTicket detached", $oBulk->Get('changed_objects'));
	}

	/**
	 * `core_object_apply_stimulus` asks nothing about attachments and says nothing of its own to the audit row: an
	 * attachment has no lifecycle to move through, and every class that has one keeps a history.
	 */
	public function testNoAttachmentAndNoClassWithoutHistoryHasALifecycle(): void
	{
		if (MetaModel::IsValidClass('Attachment')) {
			foreach (MetaModel::EnumChildClasses('Attachment', ENUM_CHILD_CLASSES_ALL) as $sClass) {
				$this->assertSame('', (string)MetaModel::GetStateAttributeCode($sClass), "$sClass has a lifecycle");
			}
		}
		foreach (MetaModel::GetClasses() as $sClass) {
			if (!is_a($sClass, 'CMDBObject', true)) {
				$this->assertSame('', (string)MetaModel::GetStateAttributeCode($sClass), "$sClass has a lifecycle and iTop keeps no history of it");
			}
		}
	}

	private function aStore(string $sKey): array
	{
		return ['namespace' => 'altioo-mcp-test', 'key_name' => $sKey.'-'.bin2hex(random_bytes(3)), 'value' => 'v'];
	}

	/** R27-HA-2: every route that writes, on a class iTop keeps no history of. */
	public function testAWriteITopKeepsNoHistoryOfIsCountedAndListed(): void
	{
		if (!MetaModel::IsValidClass('KeyValueStore') || is_a('KeyValueStore', 'CMDBObject', true)) {
			$this->markTestSkipped('Needs a class without history; KeyValueStore is iTop\'s.');
		}

		[$mCreated, $oRow] = $this->call('core_object_create', fn () => ObjectCreate::execute('KeyValueStore', $this->aStore('one'), false));
		$iOne = (int)ToolOutput::Decode($mCreated)['id'];
		$this->assertSame(1, (int)$oRow->Get('written_objects'));
		$this->assertSame("KeyValueStore::$iOne created", $oRow->Get('changed_objects'));

		[, $oRow] = $this->call('core_object_update', static fn () => ObjectUpdate::execute('KeyValueStore', $iOne, ['value' => 'w'], false));
		$this->assertSame(1, (int)$oRow->Get('written_objects'));
		$this->assertSame("KeyValueStore::$iOne updated (value)", $oRow->Get('changed_objects'));

		[, $oRow] = $this->call('core_object_update', static fn () => ObjectUpdate::execute('KeyValueStore', $iOne, ['value' => 'w'], false));
		$this->assertSame(0, (int)$oRow->Get('written_objects'), 'an update that changes nothing writes nothing');

		[, $oRow] = $this->call('core_object_update', static fn () => ObjectUpdate::execute('KeyValueStore', $iOne, ['value' => 'x'], true));
		$this->assertSame(0, (int)$oRow->Get('written_objects'), 'a dry run writes nothing');

		[$mBulk, $oRow] = $this->call('core_object_bulk_create', fn () => ObjectBulkCreate::execute('KeyValueStore', [$this->aStore('two'), $this->aStore('three')], false));
		$aIds = array_map('intval', array_column(json_decode((string)json_encode(ToolOutput::Decode($mBulk)), true)['objects'], 'id'));
		$this->assertSame(2, (int)$oRow->Get('written_objects'));

		[, $oRow] = $this->call('core_object_bulk_update', static fn () => ObjectBulkUpdate::execute('KeyValueStore', $aIds, ['value' => 'z'], false));
		$this->assertSame(2, (int)$oRow->Get('written_objects'));

		[, $oRow] = $this->call('core_object_delete', static fn () => ObjectDelete::execute('KeyValueStore', $iOne, false));
		$this->assertSame(1, (int)$oRow->Get('written_objects'));
		$this->assertSame("KeyValueStore::$iOne deleted", $oRow->Get('changed_objects'));

		[, $oRow] = $this->call('core_object_bulk_delete', static fn () => ObjectBulkDelete::execute('KeyValueStore', $aIds, false));
		$this->assertSame(2, (int)$oRow->Get('written_objects'));

		$aActivity = json_decode((string)json_encode(ToolOutput::Decode(MyActivity::execute(limit: 50))), true);
		$aListed = [];
		foreach ($aActivity['activity'] as $aEntry) {
			foreach ($aEntry['changed'] as $aObject) {
				$aListed[] = $aEntry['name'].' '.$aObject['class'].' '.$aObject['verb'];
			}
		}
		$this->assertContains('core_object_delete KeyValueStore deleted', $aListed, 'core_my_activity says the call changed nothing');
		$this->assertContains('core_object_bulk_delete KeyValueStore deleted', $aListed);
	}

	/** A blob attribute of a class without history, written through the attach tool. */
	public function testAFileSetOnAnAttributeOfAClassWithoutHistoryIsCounted(): void
	{
		if (!MetaModel::IsValidClass('InlineImage') || is_a('InlineImage', 'CMDBObject', true)) {
			$this->markTestSkipped('Needs InlineImage.');
		}
		$iTicket = $this->aTicket();
		$oImage = MetaModel::NewObject('InlineImage');
		$oImage->Set('item_class', 'UserRequest');
		$oImage->Set('item_id', $iTicket);
		$oImage->Set('item_org_id', (int)MetaModel::GetObject('UserRequest', $iTicket)->Get('org_id'));
		$oImage->Set('contents', new \ormDocument('GIF89a', 'image/gif', 'a.gif'));
		$oImage->Set('secret', bin2hex(random_bytes(8)));
		$iImage = (int)$oImage->DBInsert();

		[, $oRow] = $this->call('core_object_attach', static fn () => ObjectAttach::execute('InlineImage', $iImage, 'b.gif', base64_encode('GIF89a;'), 'image/gif', 'contents', false));
		$this->assertSame(1, (int)$oRow->Get('written_objects'));
		$this->assertSame("InlineImage::$iImage updated (contents)", $oRow->Get('changed_objects'));
	}

	/** With a cap of 2 the third write of a history-less class in the hour is refused, as any other write is. */
	public function testTheCapHoldsAWriteITopKeepsNoHistoryOf(): void
	{
		if (!MetaModel::IsValidClass('KeyValueStore')) {
			$this->markTestSkipped('Needs KeyValueStore.');
		}
		$this->cap(2);
		foreach (['one', 'two'] as $sKey) {
			$this->call('core_object_create', fn () => ObjectCreate::execute('KeyValueStore', $this->aStore($sKey), false));
		}

		try {
			$this->call('core_object_create', fn () => ObjectCreate::execute('KeyValueStore', $this->aStore('three'), false));
			$this->fail('the third write in the hour must be refused');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('write cap of 2', $e->getMessage());
		}
	}
}
