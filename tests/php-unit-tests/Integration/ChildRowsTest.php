<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Controller\CallLog;
use Altioo\iTop\Extension\MCP\Controller\MCPResponse;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use Altioo\iTop\Extension\MCP\Service\Read\AttributeDescription;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use ReflectionMethod;

require_once __DIR__.'/../bootstrap.php';

/**
 * A 1-n list sent back never replaces a stored object by a copy of it (doc/adr/0004, Amendment 4; live check of
 * 2026-12-10, R34-1 to R34-3).
 *
 * @group integration
 */
class ChildRowsTest extends ItopDataTestCaseAlias
{
	private string $sTag;
	private int $iOrg;
	private int $iParent;
	private int $iChild;

	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidClass('UserRequest') || !MetaModel::IsValidAttCode('UserRequest', 'related_request_list')) {
			$this->markTestSkipped('Needs a request that lists its child requests.');
		}
		$this->sTag = 'r34-'.bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization($this->sTag)->GetKey();
		$iCaller = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$aFields = ['org_id' => $this->iOrg, 'caller_id' => $iCaller, 'title' => $this->sTag];
		$this->iParent = (int)$this->CreateUserRequest(random_int(100, 99999), $aFields)->GetKey();
		$this->iChild = (int)$this->CreateUserRequest(random_int(100, 99999), $aFields + ['parent_request_id' => $this->iParent])->GetKey();
	}

	protected function tearDown(): void
	{
		RequestScope::Close();
		parent::tearDown();
	}

	/** @return array<int, array<string, mixed>> */
	private function served(string $sClass, int $iId, string $sAttCode): array
	{
		return ToolOutput::Decode(ObjectGet::execute($sClass, $iId, 'id, '.$sAttCode))['object'][$sAttCode];
	}

	private function refusal(string $sClass, int $iId, array $aFields, bool $bSimulate): string
	{
		try {
			ObjectUpdate::execute($sClass, $iId, $aFields, $bSimulate);
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail(($bSimulate ? 'The dry run' : 'The write').' was accepted.');
	}

	/** @return array<int, int> */
	private function ids(string $sOql): array
	{
		$aIds = array_map('intval', (new DBObjectSet(DBObjectSearch::FromOQL_AllData($sOql)))->GetColumnAsArray('id', false));
		sort($aIds);

		return $aIds;
	}

	/** The row, without the columns iTop takes from nobody. */
	private static function sendable(array $aRow): array
	{
		return array_diff_key($aRow, array_flip([
			'operational_status', 'private_log', 'public_log', 'log', 'tto_escalation_deadline', 'ttr_escalation_deadline',
			'tto_time_spent', 'ttr_time_spent', 'obsolescence_date', 'obsolescence_flag', 'finalclass',
		]));
	}

	public function testAChildRequestSentBackIsNotDetachedNorCopied(): void
	{
		$sAll = "SELECT UserRequest WHERE title = '{$this->sTag}'";
		$aBefore = $this->ids($sAll);
		$aRows = $this->served('UserRequest', $this->iParent, 'related_request_list');
		$this->assertCount(1, $aRows);

		foreach (['as served' => $aRows, 'without what iTop refuses' => [self::sendable($aRows[0])]] as $sWhat => $aSent) {
			foreach ([true, false] as $bSimulate) {
				$sRefusal = $this->refusal('UserRequest', $this->iParent, ['related_request_list' => $aSent], $bSimulate);
				$this->assertStringContainsString("set its 'parent_request_id' with core_object_update", $sRefusal, $sWhat);
				$this->assertSame($aBefore, $this->ids($sAll), "{$sWhat}: no copy");
				$this->assertEquals($this->iParent, MetaModel::GetObject('UserRequest', $this->iChild)->Get('parent_request_id'), "{$sWhat}: still attached");
			}
		}
	}

	/** What the refusal says to do is possible, and emptying the list stays a way to detach. */
	public function testAChildRequestIsAttachedAndDetachedByItsOwnKey(): void
	{
		$fParent = fn (): int => (int)MetaModel::GetObject('UserRequest', $this->iChild)->Get('parent_request_id');

		ObjectUpdate::execute('UserRequest', $this->iChild, ['parent_request_id' => 0], false);
		$this->assertSame(0, $fParent());
		ObjectUpdate::execute('UserRequest', $this->iChild, ['parent_request_id' => $this->iParent], false);
		$this->assertSame($this->iParent, $fParent());
		ObjectUpdate::execute('UserRequest', $this->iParent, ['related_request_list' => []], false);
		$this->assertSame(0, $fParent());
	}

	public function testAWorkOrderWithALogIsNotReplaced(): void
	{
		$iTeam = (int)$this->createObject('Team', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$aOrder = ['description' => 'd', 'start_date' => '2026-12-10 10:00:00', 'end_date' => '2026-12-10 11:00:00', 'team_id' => $iTeam];
		$iOrder = (int)$this->createObject('WorkOrder', $aOrder + ['name' => $this->sTag, 'ticket_id' => $this->iParent, 'log' => 'Half done'])->GetKey();
		$sAll = "SELECT WorkOrder WHERE name LIKE '{$this->sTag}%'";
		$aRow = self::sendable($this->served('UserRequest', $this->iParent, 'workorders_list')[0]);

		foreach ([true, false] as $bSimulate) {
			$sRefusal = $this->refusal('UserRequest', $this->iParent, ['workorders_list' => [$aRow, $aOrder + ['name' => $this->sTag.' 2']]], $bSimulate);
			$this->assertStringContainsString('core_object_update', $sRefusal);
			$this->assertSame([$iOrder], $this->ids($sAll));
			$this->assertEquals($this->iParent, MetaModel::GetObject('WorkOrder', $iOrder)->Get('ticket_id'));
		}
	}

	/** An interface has no column that cannot be sent: adding and removing by the list still work, editing a row does not. */
	public function testAListWhoseRowsMatchIsStillWritten(): void
	{
		$iPc = (int)$this->createObject('PC', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$iFirst = (int)$this->createObject('PhysicalInterface', ['name' => 'eth0', 'connectableci_id' => $iPc, 'comment' => 'kept'])->GetKey();
		$sAll = "SELECT PhysicalInterface WHERE connectableci_id = {$iPc}";
		$aRow = self::sendable($this->served('PC', $iPc, 'physicalinterface_list')[0]);

		foreach ([true, false] as $bSimulate) {
			$this->refusal('PC', $iPc, ['physicalinterface_list' => [['comment' => 'edited'] + $aRow]], $bSimulate);
			$this->assertSame([$iFirst], $this->ids($sAll), 'an edited row does not replace the interface');
		}

		ObjectUpdate::execute('PC', $iPc, ['physicalinterface_list' => [$aRow, ['name' => 'eth1']]], false);
		$aBoth = $this->ids($sAll);
		$this->assertCount(2, $aBoth);
		$this->assertContains($iFirst, $aBoth, 'the first one is the same object');

		ObjectUpdate::execute('PC', $iPc, ['physicalinterface_list' => [$aRow]], false);
		$this->assertSame([$iFirst], $this->ids($sAll), 'the one left out is removed');
	}

	public function testTheColumnsITopRefusesAreNamedTogether(): void
	{
		$iPc = (int)$this->createObject('PC', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$aRows = [['name' => 'eth0'], ['name' => 'eth1', 'obsolescence_date' => '2026-01-01', 'comment' => 'fine', 'nosuchcolumn' => 1]];
		$this->assertStringContainsString(
			"In row 2 of the list, iTop does not take 'obsolescence_date', 'nosuchcolumn':",
			$this->refusal('PC', $iPc, ['physicalinterface_list' => $aRows], true)
		);
	}

	/** The condition a refusal gives is run as it is given: the row can hold a second reference, the log line's own. */
	public function testTheConditionGivenWithAReferenceFindsTheAuditRow(): void
	{
		ErrorReport::ForgetReferences();
		$iPc = (int)$this->createObject('PC', ['name' => $this->sTag, 'org_id' => $this->iOrg])->GetKey();
		$sRefusal = $this->refusal('PC', $iPc, ['physicalinterface_list' => [['nosuchcolumn' => 1]]], true);
		ErrorReport::NewReference();

		$oResult = new MCPResult(MCPResult::TOOL_REFUSED, MCPResponse::TOOL_REFUSED_MESSAGE);
		$oResult->mcpMethod = 'tools/call';
		$oResult->mcpName = $this->sTag;
		$oResult->toolText = $sRefusal;
		$oResult->requestParams = '{"name":"'.$this->sTag.'"}';
		CallLog::LogIfConfigured($oResult);
		ErrorReport::ForgetReferences();

		$this->assertSame(1, preg_match("/error_ref LIKE '%[0-9a-f]{16}%'/", $sRefusal, $aMatch), $sRefusal);
		$aFound = ToolOutput::Decode(ObjectSearchByOQL::execute('SELECT AltiooEventMCPService WHERE '.$aMatch[0], 5, 0, '', 'asc', 'id, mcp_name'))['objects'];
		$this->assertSame([$this->sTag], array_column($aFound, 'mcp_name'));
	}

	public function testTheSchemaSaysHowEachListIsWritten(): void
	{
		$fHint = static fn (string $sClass, string $sAttCode): string => (new ReflectionMethod(AttributeDescription::class, 'linkSetHint'))
			->invoke(null, MetaModel::GetAttributeDef($sClass, $sAttCode));

		$this->assertStringContainsString("set its 'parent_request_id' with core_object_update", $fHint('UserRequest', 'related_request_list'));
		$this->assertStringNotContainsString('complete list', $fHint('UserRequest', 'related_request_list'));
		$this->assertStringContainsString('To change one, use core_object_update', $fHint('PC', 'physicalinterface_list'));
	}
}
