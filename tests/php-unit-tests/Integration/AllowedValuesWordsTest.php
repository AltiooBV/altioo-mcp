<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * What a refusal over a key says when it lists nothing, or lists names (profile pass 2026-12-04, PF-4 and PF-6).
 */
class AllowedValuesWordsTest extends ItopDataTestCaseAlias
{
	private string $sSuffix;
	private int $iOrg;
	private int $iTeam;

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['Person', 'Team', 'lnkPersonToTeam', 'UserRequest', 'CustomerContract', 'Service'] as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				$this->markTestSkipped("Needs {$sClass}.");
			}
		}

		AllowedValues::Forget();
		$this->sSuffix = bin2hex(random_bytes(4));
		$this->iOrg = (int)$this->CreateOrganization('Words '.$this->sSuffix)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
	}

	protected function tearDown(): void
	{
		$this->exclude([], []);
		AllowedValues::Forget();
		parent::tearDown();
	}

	/** @param array<int, string> $aAttCodes */
	private function sayAbout(\DBObject $oObject, array $aAttCodes): string
	{
		AllowedValues::Forget();

		return AllowedValues::ChoicesFor(ObjectAccess::Current(), $oObject, $aAttCodes);
	}

	private function person(string $sFirstName): int
	{
		return (int)$this->createObject('Person', ['first_name' => $sFirstName, 'name' => 'Words'.$this->sSuffix, 'org_id' => $this->iOrg])->GetKey();
	}

	/** PF-4: "accepts no object for this one" did not say that the agents are those of a team nobody chose. */
	public function testAKeyThatDependsOnAnEmptyKeySaysSo(): void
	{
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('org_id', $this->iOrg);

		$sSaid = $this->sayAbout($oNew, ['agent_id']);

		$this->assertStringContainsString("'agent_id' accepts no object for this one: it depends on team_id, not set yet.", $sSaid);
		$this->assertStringContainsString('core_object_allowed_values', $sSaid);
	}

	public function testOnceTheKeyItDependsOnIsSetItIsNotNamedAsTheReason(): void
	{
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('org_id', $this->iOrg);
		$oNew->Set('team_id', $this->iTeam);

		$sSaid = $this->sayAbout($oNew, ['agent_id']);

		$this->assertStringContainsString("'agent_id' accepts no object for this one: none matches its filter.", $sSaid, 'the team has no member');
		$this->assertStringNotContainsString('not set yet', $sSaid);
	}

	/** PF-4, seen on iTop 3.3: an organisation whose contracts carry no service. */
	public function testAKeyWhoseFilterMatchesNothingSaysThat(): void
	{
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('org_id', $this->iOrg);

		$sSaid = $this->sayAbout($oNew, ['service_id']);

		$this->assertStringContainsString("'service_id' accepts no object for this one: none matches its filter.", $sSaid);
		$this->assertStringNotContainsString('org_id', $sSaid, 'the organisation is set, so it is not why');
	}

	/** ADR 0012: a key the operator excluded is named by no sentence, as the reason or as anything else. */
	public function testNoSentenceNamesTheEmptyKeyWhenTheOperatorExcludedIt(): void
	{
		$this->exclude([], ['UserRequest' => ['team_id']]);
		try {
			$oNew = MetaModel::NewObject('UserRequest');
			$oNew->Set('org_id', $this->iOrg);

			$sSaid = $this->sayAbout($oNew, ['agent_id']);
		} finally {
			$this->exclude([], []);
		}

		$this->assertStringNotContainsString('team_id', $sSaid);
	}

	/**
	 * @param array<int, string> $aClasses
	 * @param array<string, array<int, string>> $aAttributes
	 */
	private function exclude(array $aClasses, array $aAttributes): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_EXEMPT_PROFILES, []);
		ExclusionPolicy::Forget();
	}

	/** PF-6: refusals are plain text, and the names came HTML-escaped ("System &amp; application support"). */
	public function testANameInARefusalIsPlainText(): void
	{
		$iAmp = $this->person('Q&A');
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $iAmp]);
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('org_id', $this->iOrg);
		$oNew->Set('team_id', $this->iTeam);

		$sSaid = $this->sayAbout($oNew, ['agent_id']);

		$this->assertStringContainsString($iAmp.' (Q&A Words'.$this->sSuffix.')', $sSaid);
		$this->assertStringNotContainsString('&amp;', $sSaid);
	}

	/** PF-6: "accepts, among others,: 15 (...)" had a comma too many. */
	public function testAListThatIsCutSaysAmongOthersWithoutAStrayComma(): void
	{
		for ($i = 1; $i <= AllowedValues::IN_A_REFUSAL + 1; $i++) {
			$this->person('P'.$i);
		}
		$oNew = MetaModel::NewObject('UserRequest');
		$oNew->Set('org_id', $this->iOrg);

		$sSaid = $this->sayAbout($oNew, ['caller_id']);

		$this->assertStringContainsString("'caller_id' accepts, among others: ", $sSaid);
		$this->assertStringNotContainsString(',:', $sSaid);
		$this->assertStringContainsString('core_object_allowed_values lists them all', $sSaid);
	}

	/** R30-HA-1: a refusal that lists names says they are text other people wrote, and one that lists none does not. */
	public function testARefusalThatListsNamesEndsWithTheUntrustedNoticeAndOnlyThen(): void
	{
		$iMember = $this->person('Notice');
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $iMember]);
		$oNamed = MetaModel::NewObject('UserRequest');
		$oNamed->Set('org_id', $this->iOrg);
		$oNamed->Set('team_id', $this->iTeam);
		$oNone = MetaModel::NewObject('UserRequest');
		$oNone->Set('org_id', $this->iOrg);

		$sNamed = $this->sayAbout($oNamed, ['agent_id']);
		$sNone = $this->sayAbout($oNone, ['agent_id']);

		$this->assertStringContainsString($iMember.' (Notice Words'.$this->sSuffix.')', $sNamed);
		$this->assertStringEndsWith(UntrustedMarker::UNTRUSTED_NAMES_NOTICE, $sNamed);
		$this->assertSame(1, substr_count($sNamed, UntrustedMarker::UNTRUSTED_NAMES_NOTICE), 'once, however many keys are listed');
		$this->assertStringContainsString('accepts no object', $sNone);
		$this->assertStringNotContainsString(UntrustedMarker::UNTRUSTED_NAMES_NOTICE, $sNone, 'no name listed, nothing to mark');
	}
}
