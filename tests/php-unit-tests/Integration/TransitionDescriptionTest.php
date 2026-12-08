<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPExtensionCollector;
use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Service\Server\ServedElements;
use Altioo\iTop\Extension\MCP\Test\Support\CallsToolsOnTheWire;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;
use StimulusInternal;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0028, Amendment 1: `core_object_apply_stimulus` names, by this instance's own labels, the transitions the
 * account may apply. No label is written here: each expectation is read from UserRights and the datamodel of the
 * running iTop.
 */
class TransitionDescriptionTest extends ItopDataTestCaseAlias
{
	use CallsToolsOnTheWire;

	private const TOOL = 'core_object_apply_stimulus';
	private const CLAUSE = 'Transitions this account may apply: ';

	protected function setUp(): void
	{
		parent::setUp();
		MCPExtensionCollector::CollectAll();
		$this->exclude([], []);
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		RequestScope::Close();
		AccessPolicy::Forget();
		ServedAccess::Forget();
		parent::tearDown();
	}

	private function exclude(array $aClasses, array $aAttributes): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		ExclusionPolicy::Forget();
	}

	private function loginAs(string $sProfile): void
	{
		$oProfile = (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name'), [], ['name' => $sProfile]))->Fetch();
		if ($oProfile === null) {
			$this->markTestSkipped("This iTop has no profile {$sProfile}.");
		}
		$sSuffix = bin2hex(random_bytes(4));
		$iOrg = (int)$this->CreateOrganization('Transitions '.$sSuffix)->GetKey();
		$iPerson = (int)$this->CreatePerson(1, $iOrg)->GetKey();
		$this->CreateUser('transitions-'.$sSuffix, (int)$oProfile->GetKey(), 'Transitions-'.$sSuffix.'-1!', $iPerson);
		UserRights::Login('transitions-'.$sSuffix);
		ServedAccess::Forget();
	}

	/**
	 * What iTop lets the logged-in account apply, label => the classes that give it.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function labels(): array
	{
		$aLabels = [];
		foreach (MetaModel::GetClasses() as $sClass) {
			if (MetaModel::IsAbstract($sClass) || !ExclusionPolicy::Serves($sClass) || !MetaModel::HasLifecycle($sClass)
				|| ExclusionPolicy::ExcludesAttribute($sClass, MetaModel::GetStateAttributeCode($sClass))
				|| !UserRights::IsActionAllowed($sClass, UR_ACTION_READ) || !UserRights::IsActionAllowed($sClass, UR_ACTION_MODIFY)) {
				continue;
			}
			foreach (array_keys(MetaModel::EnumStates($sClass)) as $sState) {
				foreach (array_keys(MetaModel::EnumTransitions($sClass, $sState)) as $sStimulus) {
					$oStimulus = MetaModel::EnumStimuli($sClass)[$sStimulus];
					if (!$oStimulus instanceof StimulusInternal && UserRights::IsStimulusAllowed($sClass, $sStimulus)) {
						$aLabels[$oStimulus->GetLabel()][$sClass] = $sClass;
					}
				}
			}
		}

		return array_map('array_values', $aLabels);
	}

	/** @param array<string, mixed> $aLabels */
	private static function clause(array $aLabels): string
	{
		$aSorted = array_map('strval', array_keys($aLabels));
		sort($aSorted, SORT_STRING | SORT_FLAG_CASE);

		return self::CLAUSE.implode(', ', array_slice($aSorted, 0, 15)).(count($aSorted) > 15 ? ', …' : '.');
	}

	/** The tool's description as `tools/list` gives it, or null where the account is not served the tool. */
	private function description(): ?string
	{
		ServedAccess::Forget();
		AccessPolicy::Remember(AccessPolicy::Unrestricted());
		ServedElements::RememberServed();

		$aInit = $this->ask([
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'altioo-mcp-tests', 'version' => '1.0.0']],
		]);
		$aList = $this->ask(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()], $aInit['session']);
		foreach ($aList['body']->result->tools as $oTool) {
			if ($oTool->name === self::TOOL) {
				return (string)$oTool->description;
			}
		}

		return null;
	}

	/** @return array<string, array{0: string}> */
	public static function profiles(): array
	{
		return [
			'Administrator'         => ['Administrator'],
			'Support Agent'         => ['Support Agent'],
			'Change Approver'       => ['Change Approver'],
			'Configuration Manager' => ['Configuration Manager'],
		];
	}

	/** @dataProvider profiles */
	public function testTheDescriptionNamesWhatTheAccountMayApply(string $sProfile): void
	{
		$this->loginAs($sProfile);
		$aLabels = $this->labels();
		$sDescription = $this->description();

		if ($aLabels === []) {
			$this->assertStringNotContainsString(self::CLAUSE, (string)$sDescription);

			return;
		}
		$this->assertNotNull($sDescription, "{$sProfile} may apply a transition and is not served the tool");
		$this->assertStringContainsString(self::clause($aLabels), $sDescription);
	}

	/** ADR 0012: a transition of an excluded class, or of an excluded state attribute, is not named. */
	public function testATransitionTheChannelExcludesIsNotNamed(): void
	{
		$this->loginAs('Administrator');
		$aLabels = $this->labels();
		// The label the fewest classes give, so that the exclusion leaves others to be named.
		uasort($aLabels, static fn (array $a, array $b): int => count($a) <=> count($b));
		$sLabel = (string)array_key_first($aLabels);
		$aClasses = $aLabels[$sLabel];

		$aStates = [];
		foreach ($aClasses as $sClass) {
			$aStates[$sClass] = [MetaModel::GetStateAttributeCode($sClass)];
		}

		foreach ([[$aClasses, []], [[], $aStates]] as [$aExcludedClasses, $aExcludedAttributes]) {
			$this->exclude($aExcludedClasses, $aExcludedAttributes);
			$aLeft = $this->labels();
			$this->assertArrayNotHasKey($sLabel, $aLeft, 'the exclusion did not take, so this proves nothing');
			$this->assertNotSame([], $aLeft);
			$this->assertStringContainsString(self::clause($aLeft), (string)$this->description());
		}
	}

	/** The portal's description is as it was: its class list already gives the labels. */
	public function testThePortalDescriptionNamesNone(): void
	{
		$this->loginAs('Administrator');
		ServedElements::RememberServed();
		RequestScope::EnterPortal('itop-portal');

		$this->assertStringNotContainsString(self::CLAUSE, (string)(new \Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus())->getDescription());
	}
}
