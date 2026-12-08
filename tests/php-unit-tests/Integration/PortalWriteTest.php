<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassList;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassSchema;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\PortalList;
use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Test\Support\CallsToolsOnTheWire;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSettings;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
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
 * Portal mode's writes, against the stock portal.
 *
 * What a portal user does to their requests: reply on the public log, close
 * one that is resolved, and open a new one from the service catalogue. Each
 * is held to the portal's forms and scopes - a field the portal shows
 * read-only is refused, a stimulus the state does not accept is refused, and
 * a service outside the user's contracts cannot be filed against.
 *
 * The catalogue is built here: a service is offered to an organisation only
 * through a customer contract, which no sample data can be relied on to have.
 */
class PortalWriteTest extends ItopDataTestCaseAlias
{
	use CallsToolsOnTheWire;

	private const PORTAL = 'itop-portal';

	private int $iOrg;

	private int $iContact;

	private string $sLogin;

	/** The user's own request, new. */
	private int $iNew;

	/** The user's own request, resolved, with the team and the agent a resolved request has. */
	private int $iResolved;

	private int $iTeam;

	private int $iAgent;

	/** Someone else's request in the same organisation. */
	private int $iOther;

	/** A subcategory offered to the user's organisation. */
	private int $iSubcategory;

	private int $iService;

	/** A subcategory offered to another organisation only. */
	private int $iForeignSubcategory;

	/** A person of another organisation, whom the portal does not show. */
	private int $iForeignContact;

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
		$this->iOrg = (int)$this->CreateOrganization('PortalWriteTest '.$sSuffix)->GetKey();
		$iProvider = (int)$this->CreateOrganization('PortalWriteTest provider '.$sSuffix)->GetKey();
		$iForeign = (int)$this->CreateOrganization('PortalWriteTest foreign '.$sSuffix)->GetKey();
		$this->iContact = (int)$this->CreatePerson(1, $this->iOrg)->GetKey();

		[$this->iService, $this->iSubcategory] = $this->catalogue('Mine '.$sSuffix, $iProvider, $this->iOrg);
		[, $this->iForeignSubcategory] = $this->catalogue('Theirs '.$sSuffix, $iProvider, $iForeign);
		$this->iForeignContact = (int)$this->CreatePerson(3, $iForeign)->GetKey();

		$this->iAgent = (int)$this->CreatePerson(4, $iProvider)->GetKey();
		$this->iTeam = (int)$this->createObject('Team', ['name' => 'Team '.$sSuffix, 'org_id' => $iProvider])->GetKey();
		$this->createObject('lnkPersonToTeam', ['team_id' => $this->iTeam, 'person_id' => $this->iAgent]);

		$this->iNew = (int)$this->CreateUserRequest(1, ['org_id' => $this->iOrg, 'caller_id' => $this->iContact])->GetKey();
		$this->iResolved = $this->resolvedRequest(2, $this->iTeam, $this->iAgent);
		$this->iOther = (int)$this->CreateUserRequest(3, [
			'org_id' => $this->iOrg, 'caller_id' => (int)$this->CreatePerson(2, $this->iOrg)->GetKey(),
		])->GetKey();

		$this->sLogin = 'portal-write-'.$sSuffix;
		$this->CreateUser($this->sLogin, self::profileId('Portal user'), 'Portal-Write-'.$sSuffix.'-1!', $this->iContact);

		UserRights::Login($this->sLogin);
		RequestScope::EnterPortal(self::PORTAL);
	}

	protected function tearDown(): void
	{
		$this->exclude([]);
		RequestScope::Close();

		parent::tearDown();
	}

	public function testAReplyIsRehearsedFirstAndThenAddedToThePublicLog(): void
	{
		$aDry = ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iNew, ['public_log' => 'Any news?']));
		$this->assertTrue($aDry['simulated']);
		$this->assertArrayHasKey('public_log', (array)$aDry['changes']);
		$this->assertSame(0, $this->entriesIn($this->iNew), 'a dry run wrote');

		ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iNew, ['public_log' => 'Any news?'], false));
		$this->assertSame(1, $this->entriesIn($this->iNew));
	}

	/**
	 * A link item's key was searched under the account's rights, wider than the
	 * portal's scope, and which refusal came back said whether a hidden object
	 * matched: another organisation's data, a letter at a time.
	 */
	public function testALinkItemTakesAnIdAndCannotProbeWhatThePortalHides(): void
	{
		$iHidden = $this->iForeignContact;

		$aAnswers = array_map(fn (mixed $mKey): string => $this->refusalOfContact($mKey), [
			"SELECT Person WHERE id={$iHidden}",
			'SELECT Person WHERE id=-1',
			'SELECT Person',
			['name' => 'nobody'],
		]);
		$this->assertCount(1, array_unique($aAnswers), 'the answer depends on what the query matched: '.implode(' / ', $aAnswers));
		$this->assertStringContainsString('the id of a', $aAnswers[0]);

		$this->assertSame($this->refusalOfContact($iHidden), $this->refusalOfContact(99999999), 'an id the portal hides reads as one that does not exist');

		$aDry = ToolOutput::Decode(ObjectUpdate::execute('UserRequest', $this->iNew, ['contacts_list' => [['contact_id' => $this->iContact]]]));
		$this->assertTrue($aDry['valid'], 'an id the portal shows is still accepted');
	}

	/** A hidden code beside one the class lacks must not be told apart from it. */
	public function testAFieldListCannotMapWhatTheFormHides(): void
	{
		try {
			ObjectGet::execute('UserRequest', $this->iNew, 'org_id,zzz_no_such_code');
			$this->fail('the list was served');
		} catch (ToolCallException $oException) {
			$this->assertStringContainsString("'org_id'", $oException->getMessage());
			$this->assertStringContainsString("'zzz_no_such_code'", $oException->getMessage());
		}
	}

	/** What a transition still needs is what its form prompts for, whichever form shows it otherwise. */
	public function testATransitionNamesTheMandatoryFieldItStillNeeds(): void
	{
		try {
			ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_reopen');
			$this->markTestSkipped('This datamodel leaves no mandatory field empty on reopening.');
		} catch (ToolCallException $oException) {
			$this->assertStringContainsString('Missing mandatory attribute(s)', $oException->getMessage());
			$this->assertStringContainsString('request_type', $oException->getMessage());
		}
	}

	/**
	 * Review 2026-11-18, RT-11: `Prompted()` took the datamodel's target-state flags, so a transition set fields the portal's own
	 * transition form shows read-only or not at all. On `ev_reopen` of a resolved ticket the stock portal's form holds `public_log`
	 * (editable), `org_id` and `team_id` (read-only) and no `agent_id`, and a requester routed their own ticket to a team and an agent.
	 */
	public function testATransitionDoesNotSetWhatThePortalsTransitionFormShowsReadOnlyOrNotAtAll(): void
	{
		// A failure and not a skip where the stock portal does not offer it, or asks for more: this test holds a
		// security property, and one that cannot reach its scenario has stopped holding it (review 2026-11-27, R27-MA-1).
		$aStimuli = array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iResolved))['object']['stimuli']['available'] ?? [], 'stimulus');
		$this->assertContains('ev_reopen', $aStimuli, 'the premise: the stock portal offers ev_reopen on a resolved request');

		$aOwn = ['request_type' => 'incident', 'public_log' => 'Reopening, the problem is back.'];
		$aDry = ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_reopen', $aOwn));
		$this->assertTrue($aDry['simulated'], 'the control: what the portal form lets the user set is accepted');

		foreach (['agent_id' => $this->iContact, 'team_id' => 1] as $sCode => $mValue) {
			try {
				ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_reopen', $aOwn + [$sCode => $mValue], false);
				$this->fail("{$sCode} was set by a transition the portal form shows it read-only or not at all on");
			} catch (ToolCallException $oException) {
				$this->assertStringContainsString("'{$sCode}' is not a field the portal's", $oException->getMessage());
			}
		}
		$oAfter = MetaModel::GetObject('UserRequest', $this->iResolved, true, true);
		$this->assertSame('resolved', $oAfter->Get('status'), 'a refused transition moved the request');
		$this->assertSame($this->iAgent, (int)$oAfter->Get('agent_id'));
		$this->assertSame($this->iTeam, (int)$oAfter->Get('team_id'));
	}

	/**
	 * Review 2026-11-27, R27-HA-1 (doc/adr/0004, Amendment 2): a reopen named `team_id` and `agent_id`, which the stock
	 * portal's reopen form hides, and so said whether they held a value. The portal applies the transition with them
	 * empty, so they are not asked for, and what is missing is said in the same words either way.
	 */
	public function testAReopenAsksForNothingThePortalsFormHidesAndNamesNoneOfIt(): void
	{
		$iBare = $this->resolvedRequest(5, 0, 0);
		$this->assertContains('team_id', (new ObjectAccess())->MandatoryForStimulus(MetaModel::GetObject('UserRequest', $iBare), 'ev_reopen', ['team_id', 'agent_id']), 'the control: the console asks for them');
		$this->assertSame([], ObjectAccess::Current()->MandatoryForStimulus(MetaModel::GetObject('UserRequest', $iBare), 'ev_reopen', ['team_id', 'agent_id']));

		$aRefusals = [$this->refusalOfReopen($iBare, []), $this->refusalOfReopen($this->iResolved, [])];
		// request_type is what the target state makes mandatory and the form shows; public_log is what the form makes the user write.
		$this->assertSame("Missing mandatory attribute(s) for applying stimulus 'ev_reopen': request_type, public_log.", $aRefusals[0]);
		$this->assertSame($aRefusals[0], $aRefusals[1], 'the answer depends on what the hidden fields hold');

		$aOwn = ['request_type' => 'incident', 'public_log' => 'Reopening, the problem is back.'];
		$this->assertTrue(ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $iBare, 'ev_reopen', $aOwn))['valid']);
		ObjectApplyStimulus::execute('UserRequest', $iBare, 'ev_reopen', $aOwn, false);
		$oAfter = MetaModel::GetObject('UserRequest', $iBare, true, true);
		$this->assertSame('assigned', $oAfter->Get('status'), 'the portal applies it with the hidden fields empty');
		$this->assertSame(0, (int)$oAfter->Get('team_id'));
	}

	/**
	 * The portal's reopen form makes `public_log` must-change, which iTop's form field turns into a mandatory comment: the
	 * browser's form does not submit without one. The tool asks for the same, whatever the log already holds, and as the
	 * portal's kernel does not check what the user did not change (see ADR 0004, Amendment 2), nothing else would.
	 */
	public function testAReopenAsksForTheCommentThePortalsFormRequires(): void
	{
		$iBare = $this->resolvedRequest(7, 0, 0);
		$this->assertContains('public_log', ObjectAccess::Current()->MustChangeForStimulus(MetaModel::GetObject('UserRequest', $iBare), 'ev_reopen'), 'the premise: the stock reopen form flags it');
		$this->assertSame([], (new ObjectAccess())->MustChangeForStimulus(MetaModel::GetObject('UserRequest', $iBare), 'ev_reopen'), 'the control: the console form asks nothing the server enforces');

		foreach ([$iBare, $this->iResolved] as $iId) {
			$sWithout = $this->refusalOfReopen($iId, ['request_type' => 'incident']);
			$this->assertStringContainsString('public_log', $sWithout, 'a log that already holds entries still wants a new one');
			foreach (['', '   ', ['add_item' => ['message' => ' ']]] as $mBlank) {
				$this->assertStringContainsString('public_log', $this->refusalOfReopen($iId, ['request_type' => 'incident', 'public_log' => $mBlank]));
			}
			$this->assertTrue(ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $iId, 'ev_reopen', ['request_type' => 'incident', 'public_log' => 'Back again.']))['valid']);
			$this->assertTrue(ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $iId, 'ev_reopen', ['request_type' => 'incident', 'public_log' => ['add_item' => ['message' => 'Back again.']]]))['valid']);
		}
	}

	/**
	 * ADR 0012, Amendment 6, in portal mode: a reopen the exclusions always refuse is not offered, as a create action is
	 * not, so a portal user is neither shown it nor told to go to a console. Refused alike, empty or filled, naming nothing.
	 */
	public function testAReopenNeedingAnExcludedFieldIsNotOfferedAndNamesNothing(): void
	{
		$iBare = $this->resolvedRequest(6, 0, 0);
		$aOffered = static fn (int $iId): array => array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $iId))['object']['stimuli']['available'] ?? [], 'stimulus');
		$this->assertContains('ev_reopen', $aOffered($iBare), 'the control: without the exclusion the portal offers it');
		$this->exclude(['Team']);
		try {
			$aStill = [$aOffered($iBare), $aOffered($this->iResolved)];
			$aRefusals = [$this->refusalOfReopen($iBare, []), $this->refusalOfReopen($this->iResolved, [])];
			$sDirect = (string)ExclusionPolicy::RefusalToTransition('UserRequest', 'ev_reopen', 'assigned');
		} finally {
			$this->exclude([]);
		}

		$this->assertNotContains('ev_reopen', $aStill[0]);
		$this->assertNotContains('ev_reopen', $aStill[1]);
		// Alike but for the request's own id, which the refusal names.
		$this->assertSame(preg_replace('/\d+/', '#', $aRefusals[0]), preg_replace('/\d+/', '#', $aRefusals[1]));
		$this->assertStringContainsString('does not offer', $aRefusals[0]);
		foreach ([$aRefusals[0], $sDirect] as $sWords) {
			$this->assertStringNotContainsStringIgnoringCase('console', $sWords, 'a portal user has no console');
			foreach (['team', 'agent', 'request_type'] as $sName) {
				$this->assertStringNotContainsStringIgnoringCase($sName, $sWords);
			}
		}
		$this->assertStringContainsString(ExclusionSettings::SETTING_ATTRIBUTES, $sDirect);
	}

	/**
	 * Session C's own 8b, and its limit (doc/adr/0004, Amendment 2): the stock reopen form flags `public_log` must-change, which
	 * makes the user write a comment. With `UserRequest.public_log` excluded, no comment can be sent and none can be named, so a
	 * reopen is impossible here: refused for every request whatever the call sent, naming nothing, and not offered, on the object
	 * and in the class listing. Without the exclusion the same reopen is offered and asks for the comment (the control).
	 */
	public function testAReopenThatNeedsAnExcludedCommentIsNotOfferedAndNamesNothing(): void
	{
		$iBare = $this->resolvedRequest(8, 0, 0);
		$fOffered = static fn (int $iId): array => array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $iId))['object']['stimuli']['available'] ?? [], 'stimulus');
		$fListed = static function (): array {
			foreach (ToolOutput::Decode(ClassList::execute())['classes'] as $aClass) {
				if ($aClass['class'] === 'UserRequest') {
					return array_column($aClass['stimuli'], 'from_states', 'code');
				}
			}

			return [];
		};
		$this->assertContains('ev_reopen', $fOffered($iBare), 'the control: the stock portal offers the reopen');
		$this->assertContains('resolved', $fListed()['ev_reopen'] ?? [], 'the control: and lists it');
		$this->assertStringContainsString('public_log', $this->refusalOfReopen($iBare, ['request_type' => 'incident']), 'the control: without the exclusion it asks for the comment');

		$this->exclude([], ['UserRequest' => ['public_log']]);
		try {
			$aOffered = [$fOffered($iBare), $fOffered($this->iResolved)];
			$aListed = $fListed();
			$aRefusals = [];
			foreach ([$iBare, $this->iResolved] as $iId) {
				foreach ([[], ['request_type' => 'incident'], ['request_type' => 'incident', 'public_log' => 'Back again.']] as $aFields) {
					$aRefusals[] = $this->refusalOfReopen($iId, $aFields);
				}
			}
		} finally {
			$this->exclude([]);
		}

		$this->assertNotContains('ev_reopen', $aOffered[0]);
		$this->assertNotContains('ev_reopen', $aOffered[1]);
		$this->assertNotContains('resolved', $aListed['ev_reopen'] ?? [], 'the class listing offers it from no state');
		foreach ($aRefusals as $sRefusal) {
			$this->assertStringContainsString('does not offer', $sRefusal);
			foreach (['public_log', 'comment', 'excluded', 'console'] as $sName) {
				$this->assertStringNotContainsStringIgnoringCase($sName, $sRefusal);
			}
		}
		// The same words whatever the call sent and whichever request, but for the request's own id.
		$this->assertCount(1, array_unique(array_map(static fn (string $s): string => (string)preg_replace('/UserRequest \d+/', 'UserRequest #', $s), $aRefusals)));
	}

	/**
	 * The class-level listing says the same as the object: with `Team` excluded, core_class_list and core_class_schema do not
	 * list the reopen the portal never offers, and still list what it does (doc/adr/0012, Amendment 6).
	 */
	public function testTheClassListAndTheSchemaDoNotListAChangeThePortalWillNeverOffer(): void
	{
		$fListed = static function (): array {
			$aListed = [];
			foreach (ToolOutput::Decode(ClassList::execute())['classes'] as $aClass) {
				if ($aClass['class'] === 'UserRequest') {
					$aListed['list'] = array_column($aClass['stimuli'], 'from_states', 'code');
				}
			}
			$aListed['schema'] = array_column(ToolOutput::Decode(ClassSchema::execute('UserRequest'))['stimuli'], 'from_states', 'code');

			return $aListed;
		};
		$aBefore = $fListed();
		foreach (['list', 'schema'] as $sWhere) {
			$this->assertContains('resolved', $aBefore[$sWhere]['ev_reopen'] ?? [], "the control: the {$sWhere} lists the reopen without the exclusion");
		}

		$this->exclude(['Team']);
		try {
			$aAfter = $fListed();
		} finally {
			$this->exclude([]);
		}

		foreach (['list', 'schema'] as $sWhere) {
			$this->assertNotContains('resolved', $aAfter[$sWhere]['ev_reopen'] ?? [], "the {$sWhere} lists a reopen the portal never offers");
			$this->assertArrayHasKey('ev_close', $aAfter[$sWhere], "the {$sWhere} lost a change the exclusions do not refuse");
			$this->assertSame($aBefore[$sWhere]['ev_close'], $aAfter[$sWhere]['ev_close']);
		}
	}

	/** @param array<string, mixed> $aFields */
	private function refusalOfReopen(int $iId, array $aFields): string
	{
		try {
			ObjectApplyStimulus::execute('UserRequest', $iId, 'ev_reopen', $aFields);
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}
		$this->fail('the reopen was accepted');
	}

	/**
	 * @param array<int, string>                $aClasses
	 * @param array<string, array<int, string>> $aAttributes
	 */
	private function exclude(array $aClasses, array $aAttributes = []): void
	{
		$oConfig = MetaModel::GetConfig();
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, $aClasses);
		$oConfig->SetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, $aAttributes);
		ExclusionPolicy::Forget();
		PortalPolicy::Forget();
	}

	/** A resolved request of the portal user's, with this team and agent, 0 for none. */
	private function resolvedRequest(int $iNum, int $iTeam, int $iAgent): int
	{
		$iId = (int)$this->CreateUserRequest($iNum, ['org_id' => $this->iOrg, 'caller_id' => $this->iContact])->GetKey();
		$oResolved = MetaModel::GetObject('UserRequest', $iId);
		$oResolved->Set('status', 'resolved');
		$oResolved->Set('resolution_code', 'other');
		$oResolved->Set('solution', 'Fixed by PortalWriteTest.');
		$oResolved->Set('team_id', $iTeam);
		$oResolved->Set('agent_id', $iAgent);
		$oResolved->DBUpdate();

		return $iId;
	}

	/**
	 * ADR 0005, amended 2026-11-19 (Guy Couronne): a stimulus sets the fields of the portal's transition form and no longer the edit
	 * form's as well. `contacts_list` is a field of the stock edit form and not of the reopen transition form, which the portal never
	 * lets a transition submit; the refusal names what the transition does take and where to change the rest.
	 */
	public function testATransitionDoesNotTakeAFieldOfTheEditFormOnly(): void
	{
		$aStimuli = array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iResolved))['object']['stimuli']['available'] ?? [], 'stimulus');
		if (!in_array('ev_reopen', $aStimuli, true)) {
			$this->markTestSkipped('This portal does not offer ev_reopen on a resolved request.');
		}
		$aEdit = ObjectUpdate::execute('UserRequest', $this->iResolved, ['contacts_list' => [['contact_id' => $this->iContact]]]);
		$this->assertTrue(ToolOutput::Decode($aEdit)['valid'], 'the control: the edit form does take contacts_list');

		try {
			ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_reopen', ['request_type' => 'incident', 'contacts_list' => [['contact_id' => $this->iContact]]]);
			$this->fail('a transition took a field only the edit form leaves settable');
		} catch (ToolCallException $oException) {
			$this->assertStringContainsString("'contacts_list' is not a field the portal's transition form lets you set", $oException->getMessage());
			$this->assertStringContainsString('core_object_update', $oException->getMessage());
			$this->assertStringContainsString('request_type', $oException->getMessage());
		}
	}

	private function refusalOfContact(mixed $mKey): string
	{
		try {
			ObjectUpdate::execute('UserRequest', $this->iNew, ['contacts_list' => [['contact_id' => $mKey]]]);
		} catch (ToolCallException $oException) {
			return $oException->getMessage();
		}

		$this->fail('accepted: '.json_encode($mKey));
	}

	/** Read-only in the portal's form, so not the user's to set, whatever UserRights says. */
	public function testAFieldThePortalShowsReadOnlyIsRefused(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('caller_id');
		ObjectUpdate::execute('UserRequest', $this->iNew, ['caller_id' => $this->iContact]);
	}

	public function testTheStateIsNotAFieldOfTheForm(): void
	{
		$this->expectException(ToolCallException::class);
		ObjectUpdate::execute('UserRequest', $this->iNew, ['status' => 'closed']);
	}

	public function testAnotherCallersRequestCannotBeChanged(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('not found');
		ObjectUpdate::execute('UserRequest', $this->iOther, ['public_log' => 'Hello']);
	}

	public function testANewRequestCannotBeClosed(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('does not offer');
		ObjectApplyStimulus::execute('UserRequest', $this->iNew, 'ev_close');
	}

	public function testAResolvedRequestCanBeClosed(): void
	{
		$aStimuli = array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iResolved))['object']['stimuli']['available'] ?? [], 'stimulus');
		if (!in_array('ev_close', $aStimuli, true)) {
			$this->markTestSkipped('This portal does not offer ev_close on a resolved request.');
		}

		$aFields = MetaModel::IsValidAttCode('UserRequest', 'user_satisfaction') ? ['user_satisfaction' => '1'] : [];
		$aDry = ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_close', $aFields));
		$this->assertTrue($aDry['simulated']);
		$this->assertSame('closed', $aDry['would_move_to']);
		$this->assertSame('resolved', MetaModel::GetObject('UserRequest', $this->iResolved)->Get('status'), 'a dry run moved it');

		$aDone = ToolOutput::Decode(ObjectApplyStimulus::execute('UserRequest', $this->iResolved, 'ev_close', $aFields, false));
		$this->assertSame('closed', MetaModel::GetObject('UserRequest', $this->iResolved, true, true)->Get('status'));
		$this->assertSame('closed', ((array)$aDone['changes'])['status'] ?? null, 'the real run lists the state as the dry run does');
		$this->assertNull($aDone['would_move_to']);
	}

	/**
	 * The portal fills in the caller, the organisation and the service; the
	 * client sends only what the create form asks for.
	 */
	public function testARequestIsOpenedOnASubcategoryWithThePortalsRules(): void
	{
		$sAction = $this->subcategoryAction();

		$aDry = ToolOutput::Decode(ObjectCreate::execute(fields: ['title' => 'My screen is dark', 'description' => 'Since this morning.'], action: $sAction, from_id: $this->iSubcategory));
		$this->assertTrue($aDry['simulated']);
		$this->assertNull($aDry['id']);
		$aChanges = (array)$aDry['changes'];
		$this->assertSame($this->iContact, (int)$aChanges['caller_id'], 'the caller is the user');
		// Set by the portal's rules, but no form of the stock portal shows it, so a write
		// does not report it any more than a read would.
		$this->assertArrayNotHasKey('org_id', $aChanges, 'the portal hides the organisation, so the outcome does');
		$this->assertSame($this->iService, (int)$aChanges['service_id'], 'the service is the subcategory\'s');
		$this->assertSame($this->iSubcategory, (int)$aChanges['servicesubcategory_id']);

		$aDone = ToolOutput::Decode(ObjectCreate::execute(fields: ['title' => 'My screen is dark', 'description' => 'Since this morning.'], simulate: false, action: $sAction, from_id: $this->iSubcategory));
		$this->assertFalse($aDone['simulated']);
		$this->assertSame($this->iOrg, (int)MetaModel::GetObject('UserRequest', (int)$aDone['id'], true, true)->Get('org_id'), 'the organisation is the user\'s');
		$this->assertContains((int)$aDone['id'], array_map(
			static fn (array $aRow): int => (int)$aRow['id'],
			ToolOutput::Decode(PortalList::execute('ongoing-tickets-for-portal-user'))['objects']
		), 'the new request is in the user\'s list');
	}

	/**
	 * doc/adr/0004, Amendment 1: what a portal write is asked to give is what the portal's form lets the user set. A field
	 * the form hides or shows read-only is never asked for, so no refusal names it, though the datamodel makes it
	 * mandatory in the state.
	 */
	public function testWhatThePortalAsksForIsWhatItsFormLetsTheUserSet(): void
	{
		$oAccess = ObjectAccess::Current();
		$oNew = $oAccess->Prepared($this->subcategoryAction(), $this->iSubcategory);
		$this->assertInstanceOf(\DBObject::class, $oNew);
		$this->assertContains('caller_id', (new ObjectAccess())->MandatoryOn($oNew), 'the control: the first state makes the caller mandatory');
		// Emptied, so that nothing but the form keeps them out of the answer.
		$oNew->Set('caller_id', 0);
		$oNew->Set('org_id', 0);

		$aAsked = $oAccess->MandatoryOn($oNew);

		// The stock portal's form makes the service mandatory, which the datamodel does not.
		$this->assertContains('service_id', $aAsked, json_encode($aAsked));
		$this->assertNotContains('service_id', (new ObjectAccess())->MandatoryOn($oNew));
		$this->assertNotContains('caller_id', $aAsked);
		$this->assertNotContains('org_id', $aAsked);
		$this->assertSame([], $oAccess->MandatoryOn($oNew, ['caller_id', 'org_id']));
	}

	/** The rules set the caller; the form does not offer it. */
	public function testACallerSuppliedOnCreationIsRefused(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('caller_id');
		ObjectCreate::execute(fields: ['title' => 'x', 'description' => 'y', 'caller_id' => 1], action: $this->subcategoryAction(), from_id: $this->iSubcategory);
	}

	/** A subcategory under another organisation's contract is not one the user could have picked. */
	public function testASubcategoryOutsideTheUsersContractsIsRefused(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('from_id');
		ObjectCreate::execute(fields: ['title' => 'x', 'description' => 'y'], action: $this->subcategoryAction(), from_id: $this->iForeignSubcategory);
	}

	public function testAnActionThePortalDoesNotOfferIsRefusedWithoutEcho(): void
	{
		try {
			ObjectCreate::execute(fields: ['title' => 'x'], action: "x' OR 1=1 --");
			$this->fail('an unknown action ran');
		} catch (ToolCallException $oException) {
			$this->assertStringNotContainsString('OR 1=1', $oException->getMessage());
		}
	}

	/** The subcategory level lists what the contract offers, and nothing else. */
	public function testTheCatalogueIsTheUsersContracts(): void
	{
		$sList = $this->subcategoryList();
		$aIds = array_map(static fn (array $aRow): int => (int)$aRow['id'], ToolOutput::Decode(PortalList::execute($sList, '', 0, '', 100))['objects']);
		$this->assertContains($this->iSubcategory, $aIds);
		$this->assertNotContains($this->iForeignSubcategory, $aIds);

		// And narrowed to its service, which is a row of the level above.
		$aUnder = ToolOutput::Decode(PortalList::execute($sList, '', $this->iService));
		$this->assertSame([$this->iSubcategory], array_map(static fn (array $aRow): int => (int)$aRow['id'], $aUnder['objects']));

		// One that is not a row of the level above lists nothing, whether it
		// exists or not.
		$this->assertSame(0, ToolOutput::Decode(PortalList::execute($sList, '', 999999999))['total']);
	}

	/**
	 * What a client that has never seen this portal can do from the
	 * description alone: take a create action, follow its from_list up the
	 * parents to the top, walk back down by parent_id, and create - no list
	 * or action id known in advance.
	 */
	public function testACreateActionCanBeReachedFromTheDescriptionAlone(): void
	{
		$aOverview = ToolOutput::Decode(ClassList::execute());
		$aLists = array_column($aOverview['lists'], null, 'list');
		$aAction = current(array_filter($aOverview['create_actions'], static fn (array $a): bool => $a['from_list'] !== null));
		$this->assertIsArray($aAction, 'a create action starts from a list');

		// Up: from the action's list to the top of its hierarchy.
		$aPath = [$aAction['from_list']];
		while (($sParent = $aLists[end($aPath)]['parent'] ?? null) !== null) {
			$this->assertArrayHasKey($sParent, $aLists, 'a parent is itself a described list');
			$aPath[] = $sParent;
		}

		// Down: the first row at the top that has a row under it at every level.
		$iFrom = $this->firstLeaf(array_reverse($aPath), 0);
		$this->assertNotNull($iFrom, 'the hierarchy leads down to a row the action starts from');

		$aDry = ToolOutput::Decode(ObjectCreate::execute(fields: ['title' => 'Found my way', 'description' => 'From the description alone.'], action: (string)$aAction['action'], from_id: $iFrom));
		$this->assertTrue($aDry['valid']);
	}

	/**
	 * What each portal write answers, as it leaves the server, against the
	 * outputSchema it declares - WriteResultSchemaTest's check, here because
	 * the calls need this test's user and catalogue. From mcp/sdk 0.9.0 the
	 * server replaces a result outside its schema with `isError: true` after
	 * the write has run, so a portal user would be told a reply, a closure or
	 * a new request failed when it went through. Dry runs and real writes both,
	 * since their results differ.
	 */
	public function testEveryWriteAnswersInsideItsOutputSchema(): void
	{
		$aReply = ['class' => 'UserRequest', 'id' => $this->iNew, 'fields' => ['public_log' => 'Any news?']];
		$this->assertConforms('core_object_update', $aReply + ['simulate' => true]);
		$this->assertConforms('core_object_update', $aReply + ['simulate' => false]);

		$aRequest = ['action' => $this->subcategoryAction(), 'fields' => ['title' => 'My screen is dark', 'description' => 'Since this morning.'], 'from_id' => $this->iSubcategory];
		$this->assertConforms('core_object_create', $aRequest + ['simulate' => true]);
		$this->assertConforms('core_object_create', $aRequest + ['simulate' => false]);

		$aStimuli = array_column(ToolOutput::Decode(ObjectGet::execute('UserRequest', $this->iResolved))['object']['stimuli']['available'] ?? [], 'stimulus');
		if (!in_array('ev_close', $aStimuli, true)) {
			$this->markTestSkipped('This portal does not offer ev_close on a resolved request.');
		}
		$aFields = MetaModel::IsValidAttCode('UserRequest', 'user_satisfaction') ? ['user_satisfaction' => '1'] : [];
		$aClose = ['class' => 'UserRequest', 'id' => $this->iResolved, 'stimulus' => 'ev_close', 'fields' => (object)$aFields];
		$this->assertConforms('core_object_apply_stimulus', $aClose + ['simulate' => true]);
		$this->assertConforms('core_object_apply_stimulus', $aClose + ['simulate' => false]);
	}

	/**
	 * A row of the last list reached by walking the lists in order, each
	 * narrowed to a row of the one before; null when none leads down.
	 *
	 * @param array<int, string> $aPath Lists from the top down.
	 */
	private function firstLeaf(array $aPath, int $iParent): ?int
	{
		$sList = array_shift($aPath);
		foreach (ToolOutput::Decode(PortalList::execute($sList, '', $iParent, '', 100))['objects'] as $aRow) {
			$iFound = $aPath === [] ? (int)$aRow['id'] : $this->firstLeaf($aPath, (int)$aRow['id']);
			if ($iFound !== null) {
				return $iFound;
			}
		}

		return null;
	}

	/** The create action that starts from a subcategory, as the stock services brick declares it. */
	private function subcategoryAction(): string
	{
		foreach (ToolOutput::Decode(ClassList::execute())['create_actions'] as $aAction) {
			if ($aAction['from'] === 'ServiceSubcategory') {
				return (string)$aAction['action'];
			}
		}
		$this->markTestSkipped('The portal has no create action on a service subcategory.');
	}

	private function entriesIn(int $iId): int
	{
		return count(MetaModel::GetObject('UserRequest', $iId, true, true)->Get('public_log')->GetAsArray());
	}

	/** The browse level listing subcategories. */
	private function subcategoryList(): string
	{
		foreach (ToolOutput::Decode(ClassList::execute())['lists'] as $aList) {
			if ($aList['class'] === 'ServiceSubcategory') {
				return (string)$aList['list'];
			}
		}
		$this->markTestSkipped('The portal has no browse level on service subcategories.');
	}

	/**
	 * A family, a service in production with a subcategory, and a contract
	 * offering the service to a customer.
	 *
	 * @return array{0: int, 1: int} The service and the subcategory.
	 */
	private function catalogue(string $sName, int $iProvider, int $iCustomer): array
	{
		$iFamily = (int)$this->createObject('ServiceFamily', ['name' => 'Family '.$sName])->GetKey();
		$iService = (int)$this->createObject('Service', [
			'name' => 'Service '.$sName, 'org_id' => $iProvider, 'servicefamily_id' => $iFamily, 'status' => 'production',
		])->GetKey();
		$iSubcategory = (int)$this->createObject('ServiceSubcategory', [
			'name' => 'Subcategory '.$sName, 'service_id' => $iService, 'request_type' => 'service_request', 'status' => 'production',
		])->GetKey();
		$iContract = (int)$this->createObject('CustomerContract', [
			'name' => 'Contract '.$sName, 'org_id' => $iCustomer, 'provider_id' => $iProvider,
		])->GetKey();
		$this->createObject('lnkCustomerContractToService', ['customercontract_id' => $iContract, 'service_id' => $iService]);

		return [$iService, $iSubcategory];
	}

	private static function profileId(string $sName): int
	{
		$oSearch = DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name');
		$oProfile = (new DBObjectSet($oSearch, [], ['name' => $sName]))->Fetch();

		return (int)$oProfile->GetKey();
	}
}
