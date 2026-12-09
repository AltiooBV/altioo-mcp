<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Controller\CallLog;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use AltiooEventMCPService;
use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-12-09, R30-2: a refused write left a row saying only the tool and `error`, so an administrator could not
 * tell what was attempted. The row now carries the class and ids the call named and the comment it gave, cleaned to one
 * line as on a real write, for every tool graded as a write or delete; a read is unchanged, an excluded class is not
 * named (ADR 0012) and nothing reaches `CMDBChange.userinfo` (ADR 0009).
 *
 * @group integration
 */
class RefusedWriteAuditTest extends ItopDataTestCaseAlias
{
	private string $sTag;

	protected function setUp(): void
	{
		parent::setUp();
		$this->sTag = 'r30-'.bin2hex(random_bytes(4));
		$this->exclude([], []);
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		ChangeTracking::Forget();
		parent::tearDown();
	}

	private function exclude(array $aClasses, array $aAttributes): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		ExclusionPolicy::Forget();
	}

	/** Runs the call, as one request, and audits it as the controller does: refused when it throws. */
	private function logged(string $sTool, array $aArguments, ?callable $fCall = null): AltiooEventMCPService
	{
		CMDBObject::SetCurrentChange(null);
		ChangeTracking::ForRequest(null);
		$bRefused = false;
		if ($fCall !== null) {
			try {
				$fCall();
			} catch (ToolCallException $e) {
				$bRefused = true;
			}
		} else {
			$bRefused = true;
		}
		$oResult = new MCPResult($bRefused ? MCPResult::TOOL_REFUSED : MCPResult::OK, 'tools/call answered');
		$oResult->mcpMethod = 'tools/call';
		$oResult->mcpName = $sTool;
		$oResult->requestParams = json_encode(['name' => $sTool, 'arguments' => $aArguments], JSON_THROW_ON_ERROR);
		$sMarker = $this->sTag.'-'.bin2hex(random_bytes(2));
		$oResult->client = $sMarker;
		CallLog::LogIfConfigured($oResult);
		CMDBObject::SetCurrentChange(null);

		$oRow = (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT AltiooEventMCPService WHERE client = :c'), [], ['c' => $sMarker]))->Fetch();
		$this->assertNotNull($oRow, 'the call was audited');

		return $oRow;
	}

	public function testARefusedUpdateRecordsItsObjectAndOneLineOfItsComment(): void
	{
		$aArguments = ['class' => 'Person', 'id' => 4242424, 'attributes' => ['first_name' => 'secret-value'], 'simulate' => false, 'comment' => "because\n  I said so\u{2028}!"];

		$oRow = $this->logged('core_object_update', $aArguments, static fn () => ObjectUpdate::execute('Person', 4242424, ['first_name' => 'x'], false, 'because I said so'));

		$this->assertSame('error', $oRow->Get('status'));
		$this->assertSame('Person: 4242424', $oRow->Get('attempted_objects'));
		$this->assertSame('because I said so !', $oRow->Get('change_comment'));
		$this->assertSame('', (string)$oRow->Get('changed_objects'), 'nothing was changed, and the row does not say so');
		$this->assertSame(0, (int)$oRow->Get('written_objects'));
		$this->assertStringNotContainsString('secret-value', implode(' ', [(string)$oRow->Get('attempted_objects'), (string)$oRow->Get('change_comment'), (string)$oRow->Get('message')]));
	}

	public function testTheCommentIsCutToTheColumnAsOnARealWrite(): void
	{
		$oRow = $this->logged('core_object_update', ['class' => 'Person', 'id' => 1, 'comment' => str_repeat('é', 400)]);

		$this->assertSame(255, mb_strlen((string)$oRow->Get('change_comment')));
	}

	public function testABulkCallRecordsItsIdsAndACreateItsClass(): void
	{
		$oBulk = $this->logged('core_object_bulk_delete', ['class' => 'Person', 'ids' => [3, 5, 8], 'comment' => 'tidy']);
		$oCreate = $this->logged('core_object_create', ['class' => 'Person', 'attributes' => ['first_name' => 'x']]);

		$this->assertSame('Person: 3, 5, 8', $oBulk->Get('attempted_objects'));
		$this->assertSame('tidy', $oBulk->Get('change_comment'));
		$this->assertSame('Person', $oCreate->Get('attempted_objects'));
	}

	public function testAnExcludedClassIsNotNamedButTheReasonStillIs(): void
	{
		$this->exclude(['Person'], []);

		$oRow = $this->logged('core_object_update', ['class' => 'Person', 'id' => 7, 'comment' => 'why not']);

		$this->assertSame('', (string)$oRow->Get('attempted_objects'), 'an excluded class was written into the audit by name');
		$this->assertStringNotContainsString('Person', implode(' ', [(string)$oRow->Get('attempted_objects'), (string)$oRow->Get('message'), (string)$oRow->Get('mcp_name')]));
		$this->assertSame('why not', $oRow->Get('change_comment'));
	}

	public function testAWordThatIsNoClassIsNotRecorded(): void
	{
		$oRow = $this->logged('core_object_update', ['class' => "Person'; DROP", 'id' => 7]);
		$this->assertSame('', (string)$oRow->Get('attempted_objects'));

		$oRow = $this->logged('core_object_update', ['class' => 'NoSuchClass'.$this->sTag, 'id' => 7]);
		$this->assertSame('', (string)$oRow->Get('attempted_objects'));
	}

	public function testAReadOrASuccessIsNotGivenTheFields(): void
	{
		$oRead = $this->logged('core_object_get', ['class' => 'Person', 'id' => 1, 'comment' => 'looking']);
		$oDone = $this->logged('core_object_update', ['class' => 'Person', 'id' => 1, 'comment' => 'done'], static fn () => null);

		$this->assertSame('', (string)$oRead->Get('attempted_objects'));
		$this->assertSame('', (string)$oRead->Get('change_comment'));
		$this->assertSame('success', $oDone->Get('status'));
		$this->assertSame('', (string)$oDone->Get('attempted_objects'), 'only a refusal records what it was aimed at');
	}

	public function testACommentTheToolAlreadySaidIsNotReplaced(): void
	{
		CMDBObject::SetCurrentChange(null);
		ChangeTracking::ForRequest(null);
		ChangeTracking::Explain('said by the tool');
		$oResult = new MCPResult(MCPResult::TOOL_REFUSED, 'x');
		$oResult->mcpMethod = 'tools/call';
		$oResult->mcpName = 'core_object_update';
		$oResult->client = $this->sTag;
		$oResult->requestParams = json_encode(['arguments' => ['class' => 'Person', 'id' => 9, 'comment' => 'the argument']]);
		CallLog::LogIfConfigured($oResult);
		CMDBObject::SetCurrentChange(null);

		$oRow = (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT AltiooEventMCPService WHERE client = :c'), [], ['c' => $this->sTag]))->Fetch();

		$this->assertSame('said by the tool', $oRow->Get('change_comment'));
		$this->assertSame('Person: 9', $oRow->Get('attempted_objects'));
	}

	public function testNothingOfItReachesTheChangeLine(): void
	{
		$this->logged('core_object_update', ['class' => 'Person', 'id' => 4242424, 'comment' => 'USERINFO-SENTINEL']);

		$oChange = CMDBObject::GetCurrentChange(false);
		$this->assertNull($oChange, 'a refused call began no change, so the line has nothing to carry');
		$this->assertSame(0, (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT CMDBChange WHERE userinfo LIKE "%USERINFO-SENTINEL%"')))->Count());
	}
}
