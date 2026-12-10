<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Combodo\iTop\Service\Events\EventData;
use Combodo\iTop\Service\Events\EventService;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * A create iTop rolled back is a failure: the object keeps the key it was given, and that was answered as a success
 * with the id of nothing (live check of 2026-12-10, R35-1b).
 *
 * No surrounding transaction: iTop's rollback only undoes the row when it is the outermost one, as in a real call.
 *
 * @group integration
 */
class RolledBackCreateTest extends ItopDataTestCaseAlias
{
	public const USE_TRANSACTION = false;

	private string $sTag;
	private int $iOrg;
	private string $sListener;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('PC') || !MetaModel::IsValidClass('PhysicalInterface')) {
			$this->markTestSkipped('Needs PC and PhysicalInterface.');
		}
		$this->sTag = 'rolled-back-'.bin2hex(random_bytes(4));
		$oOrg = MetaModel::NewObject('Organization', ['name' => $this->sTag]);
		$this->iOrg = (int)$oOrg->DBInsert();
		// A rule of the row's class, which only the write asks.
		$this->sListener = EventService::RegisterListener(EVENT_DB_CHECK_TO_WRITE, static function (EventData $oData): void {
			$oData->Get('object')->AddCheckIssue('refused by a rule of its own');
		}, 'PhysicalInterface');
	}

	protected function tearDown(): void
	{
		if (isset($this->sListener)) {
			EventService::UnRegisterListener($this->sListener);
		}
		if (isset($this->iOrg)) {
			\CMDBObject::SetCurrentChange(null);
			foreach (["SELECT PC WHERE org_id = {$this->iOrg}", "SELECT Organization WHERE id = {$this->iOrg}"] as $sOql) {
				$oSet = new DBObjectSet(DBObjectSearch::FromOQL_AllData($sOql));
				while ($oObject = $oSet->Fetch()) {
					$oObject->DBDelete();
				}
			}
		}
		RequestScope::Close();
		parent::tearDown();
	}

	public function testACreateThatWasRolledBackIsNotAnsweredAsOne(): void
	{
		$aFields = ['name' => $this->sTag, 'org_id' => $this->iOrg, 'physicalinterface_list' => [['name' => 'eth0']]];
		try {
			$mAnswer = ObjectCreate::execute('PC', $aFields, false);
			$this->fail('Answered as created: '.json_encode(ToolOutput::Decode($mAnswer)));
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('Failed to create the object', $e->getMessage());
		}

		$aBulk = ToolOutput::Decode(ObjectBulkCreate::execute('PC', [$aFields], false));
		$this->assertSame(0, $aBulk['succeeded']);
		$this->assertSame(0, (new DBObjectSet(DBObjectSearch::FromOQL_AllData("SELECT PC WHERE org_id = {$this->iOrg}")))->Count());
	}
}
