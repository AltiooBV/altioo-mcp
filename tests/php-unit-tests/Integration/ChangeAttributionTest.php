<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use CMDBChange;
use CMDBObject;
use MetaModel;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * The change this endpoint makes is written the way iTop writes anyone's.
 *
 * Combodo's personal data anonymizer selects the objects holding a person's
 * case-log entries by `CMDBChange.userinfo = <their name>`, exactly, so a line
 * with a "(MCP: tool)" suffix put an entry out of its reach (doc/adr/0009).
 * The line is iTop's default now; the origin is still the extension's; the
 * reason goes to the audit row's column and nowhere else.
 */
class ChangeAttributionTest extends ItopDataTestCaseAlias
{
	protected function tearDown(): void
	{
		RequestScope::Close();
		parent::tearDown();
	}

	public function testTheChangeCarriesTheUsersPlainNameAndTheExtensionOrigin(): void
	{
		ChangeTracking::ForRequest(null);
		ChangeTracking::Explain('A reason that must not reach the change');

		$oOrg = $this->CreateOrganization('ChangeAttribution '.bin2hex(random_bytes(4)));
		$oChange = CMDBObject::GetCurrentChange(false);
		$this->assertNotNull($oChange, 'the write made a change');

		$this->assertSame(CMDBChange::GetCurrentUserName(), $oChange->Get('userinfo'), 'exactly the name, as REST writes it');
		$this->assertStringNotContainsString('MCP', (string)$oChange->Get('userinfo'));
		$this->assertStringNotContainsString('reason', (string)$oChange->Get('userinfo'));
		$this->assertSame('custom-extension', $oChange->Get('origin'));
		$this->assertSame('A reason that must not reach the change', ChangeTracking::Comment());
		$this->assertNotNull(MetaModel::GetObject('Organization', (int)$oOrg->GetKey()));
	}

	public function testTheReasonHasAColumnOnTheAuditRow(): void
	{
		$this->assertTrue(MetaModel::IsValidAttCode('AltiooEventMCPService', 'change_comment'));
		$this->assertTrue(MetaModel::GetAttributeDef('AltiooEventMCPService', 'change_comment')->IsNullAllowed());
	}

	/**
	 * R29-5 (live review 2026-12-09): a dry run is listed in core_my_activity, and the reason given with it was kept only for real
	 * writes, so the row that listed the rehearsal had no reason. Every writing tool that rehearses says it before it answers.
	 */
	public function testARehearsalsReasonIsSaidToo(): void
	{
		$oOrg = $this->CreateOrganization('Rehearsal '.bin2hex(random_bytes(4)));
		$iId = (int)$oOrg->GetKey();
		$aCalls = [
			'update' => static fn (string $s) => \Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate::execute('Organization', $iId, ['code' => 'R29'], true, $s),
			'delete' => static fn (string $s) => \Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete::execute('Organization', $iId, true, false, $s),
		];
		foreach ($aCalls as $sTool => $fCall) {
			ChangeTracking::ForRequest(null);
			$fCall("Why the {$sTool} was rehearsed");
			$this->assertSame("Why the {$sTool} was rehearsed", ChangeTracking::Comment(), "{$sTool}: a dry run's reason is not on its audit row");
		}
	}
}
