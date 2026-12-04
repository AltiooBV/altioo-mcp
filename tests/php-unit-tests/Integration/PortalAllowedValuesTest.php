<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAllowedValues;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * `core_object_allowed_values` in portal mode (ADR 0027): the portal's own list, never computed from a value the portal's
 * form would not take. A portal user sending another organisation's `org_id`, which the portal's form resets, is refused
 * before the filter that reads it is run.
 */
class PortalAllowedValuesTest extends ItopDataTestCaseAlias
{
	private const PORTAL = 'itop-portal';

	private int $iOrg;
	private int $iForeignOrg;
	private int $iNew;
	private int $iForeignService;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['UserRequest', 'ServiceSubcategory', 'CustomerContract'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}: request and service management.");
			}
		}
		if (!class_exists('Combodo\iTop\Portal\Brick\BrickCollection') || !method_exists('Combodo\iTop\Portal\Form\ObjectFormManager', 'PrepareFields')) {
			$this->markTestSkipped('Needs the stock portal on iTop 3.2.2 or later.');
		}

		$sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('PortalAllowed '.$sSuffix)->GetKey();
		$iProvider = (int)$this->CreateOrganization('PortalAllowed provider '.$sSuffix)->GetKey();
		$this->iForeignOrg = (int)$this->CreateOrganization('PortalAllowed foreign '.$sSuffix)->GetKey();
		$iContact = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();
		$this->catalogue('Mine '.$sSuffix, $iProvider, $this->iOrg);
		$this->iForeignService = $this->catalogue('Theirs '.$sSuffix, $iProvider, $this->iForeignOrg);
		$this->iNew = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrg, 'caller_id' => $iContact])->GetKey();

		$sLogin = 'portal-allowed-'.$sSuffix;
		$this->CreateUser($sLogin, self::profileId('Portal user'), 'Portal-Allowed-'.$sSuffix.'-1!', $iContact);
		UserRights::Login($sLogin);
		RequestScope::EnterPortal(self::PORTAL);
	}

	protected function tearDown(): void
	{
		RequestScope::Close();
		parent::tearDown();
	}

	private function refusalOf(callable $fCall): ?string
	{
		try {
			$fCall();
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}

		return null;
	}

	public function testANewObjectNeedsAnIdInThePortal(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'service_id', 0, ['org_id' => $this->iOrg]));

		$this->assertNotNull($sRefusal);
		$this->assertStringContainsString('existing object', $sRefusal);
	}

	public function testAForeignOrgIdIsRefusedBeforeAnyListIsComputedFromIt(): void
	{
		$sRefusal = $this->refusalOf(fn () => ObjectAllowedValues::execute('UserRequest', 'service_id', $this->iNew, ['org_id' => $this->iForeignOrg]));

		$this->assertNotNull($sRefusal, 'a list was computed from another organisation');
	}

	public function testTheServicesOfAnotherOrganisationAreNeverListed(): void
	{
		try {
			$aAnswer = ToolOutput::Decode(ObjectAllowedValues::execute('UserRequest', 'service_id', $this->iNew));
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('portal', $e->getMessage(), 'refused as a field the portal\'s form does not let the user set');

			return;
		}

		$this->assertNotContains($this->iForeignService, array_column($aAnswer['values'], 'id'));
	}

	/** @return int The service */
	private function catalogue(string $sName, int $iProvider, int $iCustomer): int
	{
		$iFamily = (int)$this->createObject('ServiceFamily', ['name' => 'Family '.$sName])->GetKey();
		$iService = (int)$this->createObject('Service', [
			'name' => 'Service '.$sName, 'org_id' => $iProvider, 'servicefamily_id' => $iFamily, 'status' => 'production',
		])->GetKey();
		$this->createObject('ServiceSubcategory', [
			'name' => 'Subcategory '.$sName, 'service_id' => $iService, 'request_type' => 'service_request', 'status' => 'production',
		]);
		$iContract = (int)$this->createObject('CustomerContract', [
			'name' => 'Contract '.$sName, 'org_id' => $iCustomer, 'provider_id' => $iProvider,
		])->GetKey();
		$this->createObject('lnkCustomerContractToService', ['customercontract_id' => $iContract, 'service_id' => $iService]);

		return $iService;
	}

	private static function profileId(string $sName): int
	{
		$oSearch = DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');

		return (int)(new DBObjectSet($oSearch, [], ['name' => $sName]))->Fetch()->GetKey();
	}
}
