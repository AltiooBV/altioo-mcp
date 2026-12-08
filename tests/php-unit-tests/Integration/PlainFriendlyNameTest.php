<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Test\Support\CallsToolsOnTheWire;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;

require_once __DIR__.'/../bootstrap.php';

/** A name with `&` comes back as it is stored, not as iTop writes it into a page (`&amp;`), on every route. */
class PlainFriendlyNameTest extends ItopDataTestCaseAlias
{
	use CallsToolsOnTheWire;

	private function name(string $sWhat): string
	{
		return "{$sWhat} R&D ".bin2hex(random_bytes(3));
	}

	/** @param array<string, mixed> $aArguments */
	private function answer(string $sTool, array $aArguments): string
	{
		$oResult = $this->call($sTool, $aArguments);
		$sText = (string)($oResult->content[0]->text ?? '');
		$this->assertFalse($oResult->isError ?? false, "{$sTool}: {$sText}");

		return (string)json_encode(json_decode($sText), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	private function assertPlain(string $sName, string $sAnswer, string $sRoute): void
	{
		$this->assertStringContainsString($sName, $sAnswer, "{$sRoute} does not give the name as stored");
		$this->assertStringNotContainsString('&amp;', $sAnswer, "{$sRoute} gives an HTML-escaped name");
	}

	public function testACountGroupedByAKeyNamesItsTargetPlainly(): void
	{
		$sOrg = $this->name('Org');
		$iOrg = (int)$this->CreateOrganization($sOrg)->GetKey();
		$this->createObject('Location', ['name' => $this->name('Site'), 'org_id' => $iOrg]);

		$this->assertPlain($sOrg, $this->answer('core_object_count', ['class' => 'Location', 'filters' => ['org_id' => $iOrg], 'group_by' => ['org_id']]), 'core_object_count');
	}

	public function testARelationGraphNamesItsObjectsPlainly(): void
	{
		$iOrg = (int)$this->CreateOrganization('Plain '.bin2hex(random_bytes(4)))->GetKey();
		$sSolution = $this->name('Solution');
		$oServer = $this->createObject('Server', ['name' => 'Plain-'.bin2hex(random_bytes(3)), 'org_id' => $iOrg]);
		$oSolution = $this->createObject('ApplicationSolution', ['name' => $sSolution, 'org_id' => $iOrg]);
		$this->createObject('lnkApplicationSolutionToFunctionalCI', ['applicationsolution_id' => $oSolution->GetKey(), 'functionalci_id' => $oServer->GetKey()]);

		$this->assertPlain($sSolution, $this->answer('core_object_get_related', ['class' => 'Server', 'id' => (int)$oServer->GetKey(), 'relation' => 'impacts', 'direction' => 'down']), 'core_object_get_related');
	}

	public function testAWriteAndADeletionPlanNameObjectsPlainly(): void
	{
		$iOrg = (int)$this->CreateOrganization('Plain '.bin2hex(random_bytes(4)))->GetKey();
		$oSite = $this->createObject('Location', ['name' => 'Plain-'.bin2hex(random_bytes(3)), 'org_id' => $iOrg]);
		$sServer = $this->name('Server');
		$oServer = $this->createObject('Server', ['name' => $sServer, 'org_id' => $iOrg, 'location_id' => (int)$oSite->GetKey()]);

		$this->assertPlain($sServer, $this->answer('core_object_update', ['class' => 'Server', 'id' => (int)$oServer->GetKey(), 'fields' => ['description' => 'x']]), 'core_object_update');
		// Deleting the site would empty the server's key, so the plan names the server.
		$this->assertPlain($sServer, $this->answer('core_object_delete', ['class' => 'Location', 'id' => (int)$oSite->GetKey()]), 'core_object_delete');
	}
}
