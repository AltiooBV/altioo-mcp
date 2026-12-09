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
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use Altioo\iTop\Extension\MCP\Service\Audit\AttemptSummary;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use AltiooEventMCPService;
use CMDBObject;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-12-09, R31-1: a bulk write whose rows were refused is a served call, so its audit row said `success`,
 * `written 0` and named nothing (audit row 1941: `core_object_bulk_update` on a closed ticket and a missing id). The row now
 * lists each refused row's class and id; with every row refused it is an `error` row, and with some written it stays
 * `success` and still lists the refused ones (ADR 0012, Amendment 8).
 *
 * @group integration
 */
class BulkRefusedRowsAuditTest extends ItopDataTestCaseAlias
{
	private const MISSING = 4242424;
	private const ALSO_MISSING = 4242425;

	private string $sTag;
	private int $iPerson;

	protected function setUp(): void
	{
		parent::setUp();
		$this->sTag = 'r31-'.bin2hex(random_bytes(4));
		$iOrg = (int)$this->CreateOrganization('R31 '.$this->sTag)->GetKey();
		$this->iPerson = (int)$this->CreatePerson(1, $iOrg)->GetKey();
	}

	protected function tearDown(): void
	{
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_LOG_LEVEL, Settings::DEFAULT_LOG_LEVEL);
		AttemptSummary::Forget();
		ChangeTracking::Forget();
		parent::tearDown();
	}

	/** Runs the call as one request and audits it as the controller does: served, since a bulk call that refuses rows is not an error. */
	private function logged(string $sTool, array $aArguments, callable $fCall): ?AltiooEventMCPService
	{
		CMDBObject::SetCurrentChange(null);
		ChangeTracking::ForRequest(null);
		AttemptSummary::Forget();
		$fCall();
		$oResult = new MCPResult(MCPResult::OK, 'tools/call answered');
		$oResult->mcpMethod = 'tools/call';
		$oResult->mcpName = $sTool;
		$oResult->requestParams = json_encode(['name' => $sTool, 'arguments' => $aArguments], JSON_THROW_ON_ERROR);
		$oResult->client = $this->sTag.'-'.bin2hex(random_bytes(2));
		CallLog::LogIfConfigured($oResult);
		CMDBObject::SetCurrentChange(null);
		AttemptSummary::Forget();

		return (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT AltiooEventMCPService WHERE client = :c'), [], ['c' => $oResult->client]))->Fetch();
	}

	public function testABulkUpdateThatRefusedEveryRowIsAnErrorRowNamingThem(): void
	{
		$aArguments = ['class' => 'Person', 'ids' => [self::MISSING, self::ALSO_MISSING], 'fields' => ['phone' => 'secret-value'], 'simulate' => false, 'comment' => "tidy\n up"];

		$oRow = $this->logged('core_object_bulk_update', $aArguments, static fn () => ObjectBulkUpdate::execute('Person', [self::MISSING, self::ALSO_MISSING], ['phone' => 'secret-value'], false, 'tidy up'));

		$this->assertNotNull($oRow, 'the call was audited');
		$this->assertSame('error', $oRow->Get('status'));
		$this->assertSame('Person: '.self::MISSING.', '.self::ALSO_MISSING, $oRow->Get('attempted_objects'));
		$this->assertSame('tidy up', $oRow->Get('change_comment'));
		$this->assertSame(0, (int)$oRow->Get('written_objects'));
		$this->assertStringNotContainsString('secret-value', implode(' ', [(string)$oRow->Get('attempted_objects'), (string)$oRow->Get('change_comment'), (string)$oRow->Get('message')]));
	}

	public function testABulkUpdateThatWroteSomeRowsStaysASuccessAndStillNamesTheRefusedOnes(): void
	{
		$aArguments = ['class' => 'Person', 'ids' => [$this->iPerson, self::MISSING], 'fields' => ['phone' => '0102030405'], 'simulate' => false, 'comment' => 'partly'];

		$oRow = $this->logged('core_object_bulk_update', $aArguments, fn () => ObjectBulkUpdate::execute('Person', [$this->iPerson, self::MISSING], ['phone' => '0102030405'], false, 'partly'));

		$this->assertSame('success', $oRow->Get('status'));
		$this->assertSame('Person: '.self::MISSING, $oRow->Get('attempted_objects'), 'the refused row, and not the one that went through');
		$this->assertGreaterThanOrEqual(1, (int)$oRow->Get('written_objects'));
		$this->assertSame('partly', $oRow->Get('change_comment'));
	}

	public function testACallWhoseRowsAllWentThroughNamesNoAttempt(): void
	{
		$oRow = $this->logged('core_object_bulk_update', ['class' => 'Person', 'ids' => [$this->iPerson], 'fields' => ['phone' => '0102'], 'simulate' => false], fn () => ObjectBulkUpdate::execute('Person', [$this->iPerson], ['phone' => '0102'], false, 'all fine'));

		$this->assertSame('success', $oRow->Get('status'));
		$this->assertSame('', (string)$oRow->Get('attempted_objects'));
	}

	public function testABulkDeleteThatRefusedEveryRowIsAnErrorRowToo(): void
	{
		$oRow = $this->logged('core_object_bulk_delete', ['class' => 'Person', 'ids' => [self::MISSING]], static fn () => ObjectBulkDelete::execute('Person', [self::MISSING], false, 'gone'));

		$this->assertSame('error', $oRow->Get('status'));
		$this->assertSame('Person: '.self::MISSING, $oRow->Get('attempted_objects'));
	}

	public function testAnAllRefusedCallIsLoggedWhenOnlyErrorsAre(): void
	{
		MetaModel::GetConfig()->SetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_LOG_LEVEL, Settings::LOG_LEVEL_ERROR);

		$oRefused = $this->logged('core_object_bulk_update', ['class' => 'Person', 'ids' => [self::MISSING], 'fields' => ['phone' => '1']], static fn () => ObjectBulkUpdate::execute('Person', [self::MISSING], ['phone' => '1'], false, null));
		$oDone = $this->logged('core_object_bulk_update', ['class' => 'Person', 'ids' => [$this->iPerson], 'fields' => ['phone' => '1']], fn () => ObjectBulkUpdate::execute('Person', [$this->iPerson], ['phone' => '1'], false, null));

		$this->assertNotNull($oRefused, 'a call that did nothing is an error and is logged at the error level');
		$this->assertNull($oDone, 'a call that went through is not');
	}

	public function testADryRunsRefusedRowsAreNamedToo(): void
	{
		$oRow = $this->logged('core_object_bulk_update', ['class' => 'Person', 'ids' => [self::MISSING], 'fields' => ['phone' => '1'], 'simulate' => true], static fn () => ObjectBulkUpdate::execute('Person', [self::MISSING], ['phone' => '1'], true, null));

		$this->assertSame('Person: '.self::MISSING, $oRow->Get('attempted_objects'));
	}
}
