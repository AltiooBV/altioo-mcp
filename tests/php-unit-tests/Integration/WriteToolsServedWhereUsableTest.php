<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\MCPExtensionCollector;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Core\ServerInstructions;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Service\Server\ServedElements;
use Altioo\iTop\Extension\MCP\Service\Server\WriteReach;
use Altioo\iTop\Extension\MCP\Test\Support\CallsToolsOnTheWire;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use DBObjectSearch;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use UserRights;

require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0028: a tool of this module that writes an object is served, in console mode, only when some class would let
 * the account past the rights that tool asks of a class, every profile the account holds counted together.
 *
 * One account per case, and every case is derived from what the running iTop grants (`survey()` asks UserRights, class
 * by class, for each profile the instance holds) rather than from a list of profiles kept here: a profile that
 * iTop adds or changes is a different case, not a failure. A case no profile of this iTop makes is skipped with the
 * reason, except where the version is known to ship one.
 *
 * What a client is served is read from `tools/list` of a real server, built as the endpoint builds it.
 *
 * @group integration
 */
class WriteToolsServedWhereUsableTest extends ItopDataTestCaseAlias
{
	use CallsToolsOnTheWire;

	/** The tools that write an object, which ADR 0028 decides. */
	private const WRITING = WriteReach::TOOLS;

	/** The access mode a test set, put back by tearDown() whatever happened. */
	private ?int $iAccessMode = null;

	/** The first iTop version that ships profiles which grant no write at all (the three ReadOnly profiles of 3.3). */
	private const FIRST_VERSION_WITH_READ_ONLY_PROFILES = '3.3';

	protected function setUp(): void
	{
		parent::setUp();
		MCPExtensionCollector::CollectAll();
	}

	protected function tearDown(): void
	{
		$this->restoreAccessMode();
		RequestScope::Close();
		AccessPolicy::Forget();
		ServedAccess::Forget();
		parent::tearDown();
	}

	// ---- accounts -------------------------------------------------------------------------------------------------

	private static function profileId(string $sName): int
	{
		$oProfile = (new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles WHERE name = :name'), [], ['name' => $sName]))->Fetch();

		return (int)$oProfile->GetKey();
	}

	/** @return array<int, string> Every profile this iTop holds, the administrator's included. */
	private static function profileNames(): array
	{
		$aNames = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL_AllData('SELECT URP_Profiles'));
		while ($oProfile = $oSet->Fetch()) {
			$aNames[] = (string)$oProfile->Get('name');
		}
		sort($aNames);

		return $aNames;
	}

	/** An account holding exactly these profiles, logged in. @param array<int, string> $aProfiles */
	private function loginWith(array $aProfiles): void
	{
		$sSuffix = bin2hex(random_bytes(4));
		$iOrg = (int)$this->CreateOrganization('Reach '.$sSuffix)->GetKey();
		$iPerson = (int)$this->CreatePerson(1, $iOrg)->GetKey();
		$oUser = $this->CreateUser('reach-'.$sSuffix, self::profileId($aProfiles[0]), 'Reach-'.$sSuffix.'-1!', $iPerson);
		foreach (array_slice($aProfiles, 1) as $sProfile) {
			$this->createObject('URP_UserProfile', ['userid' => (int)$oUser->GetKey(), 'profileid' => self::profileId($sProfile), 'reason' => 'WriteToolsServedWhereUsableTest']);
		}
		UserRights::Login('reach-'.$sSuffix);
		ServedAccess::Forget();
	}

	// ---- what the account is granted, asked of iTop -------------------------------------------------------------------

	/**
	 * What the logged-in account's grants let some class do, per tool, read from UserRights and the datamodel alone: a
	 * restatement of ADR 0028's rule, not a call of the code under test.
	 *
	 * @return array<string, bool>
	 */
	private function grants(): array
	{
		$aOut = array_fill_keys(self::WRITING, false);
		$aAttachmentHosts = MetaModel::GetModuleSetting('itop-attachments', 'allowed_classes', ['Ticket']);
		$bAttachment = MetaModel::IsValidClass('Attachment');
		$bAttachmentRead = $bAttachment && UserRights::IsActionAllowed('Attachment', UR_ACTION_READ);
		$bAttachmentCreate = $bAttachment && UserRights::IsActionAllowed('Attachment', UR_ACTION_CREATE);

		foreach (MetaModel::GetClasses() as $sClass) {
			if (MetaModel::IsAbstract($sClass) || !ExclusionPolicy::Serves($sClass) || ChangeLogReservation::IsReserved($sClass) || !UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
				continue;
			}
			$bModify = (bool)UserRights::IsActionAllowed($sClass, UR_ACTION_MODIFY);
			$bBulkModify = (bool)UserRights::IsActionAllowed($sClass, UR_ACTION_BULK_MODIFY);
			$bCreate = (bool)UserRights::IsActionAllowed($sClass, UR_ACTION_CREATE);
			$bDelete = (bool)UserRights::IsActionAllowed($sClass, UR_ACTION_DELETE);
			$bHost = false;
			foreach ($aAttachmentHosts as $sHost) {
				$bHost = $bHost || is_a($sClass, (string)$sHost, true);
			}

			$aOut['core_object_create'] = $aOut['core_object_create'] || $bCreate;
			$aOut['core_object_bulk_create'] = $aOut['core_object_bulk_create'] || ($bCreate && $bBulkModify);
			$aOut['core_object_update'] = $aOut['core_object_update'] || $bModify;
			$aOut['core_object_bulk_update'] = $aOut['core_object_bulk_update'] || ($bModify && $bBulkModify);
			// ADR 0026: modifying a host is what removes its attachment.
			$aOut['core_object_delete'] = $aOut['core_object_delete'] || $bDelete || ($bModify && $bHost && $bAttachmentRead);
			$aOut['core_object_bulk_delete'] = $aOut['core_object_bulk_delete'] || ($bDelete && UserRights::IsActionAllowed($sClass, UR_ACTION_BULK_DELETE));

			if ($bModify && MetaModel::HasLifecycle($sClass)) {
				foreach (array_keys(MetaModel::EnumStimuli($sClass)) as $sStimulus) {
					$aOut['core_object_apply_stimulus'] = $aOut['core_object_apply_stimulus'] || UserRights::IsStimulusAllowed($sClass, (string)$sStimulus);
				}
			}
			if ($bModify) {
				$bBlob = false;
				foreach (MetaModel::ListAttributeDefs($sClass) as $sAttCode => $oAttDef) {
					$bBlob = $bBlob || ($oAttDef instanceof \AttributeBlob && $oAttDef->IsWritable() && UserRights::IsActionAllowedOnAttribute($sClass, (string)$sAttCode, UR_ACTION_MODIFY) !== UR_ALLOWED_NO);
				}
				$aOut['core_object_attach'] = $aOut['core_object_attach'] || $bBlob || ($bAttachmentCreate && $bHost);
			}
		}

		return $aOut;
	}

	/**
	 * What each profile grants alone, one account per profile.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private function survey(): array
	{
		$aSurvey = [];
		foreach (self::profileNames() as $sProfile) {
			$this->loginWith([$sProfile]);
			$aSurvey[$sProfile] = $this->grants();
			UserRights::Logoff();
		}

		return $aSurvey;
	}

	/**
	 * The first profile whose grants fit, or a skip saying that this iTop has none.
	 *
	 * @param array<string, array<string, bool>> $aSurvey
	 * @param callable(array<string, bool>): bool $fFits
	 */
	private function profileWhere(array $aSurvey, callable $fFits, string $sCase): string
	{
		foreach ($aSurvey as $sProfile => $aGrants) {
			if ($fFits($aGrants)) {
				return $sProfile;
			}
		}
		$this->markTestSkipped("No profile of this iTop grants {$sCase}.");
	}

	// ---- what the client is served -----------------------------------------------------------------------------------

	/** @return array<int, string> The tool names `tools/list` answers for the logged-in account. */
	private function listed(): array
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
		$this->assertObjectNotHasProperty('error', $aList['body'], 'tools/list answered an error');
		$this->assertObjectNotHasProperty('nextCursor', $aList['body']->result, 'tools/list came back paginated');

		return array_map(static fn (object $oTool): string => (string)$oTool->name, $aList['body']->result->tools);
	}

	/** The instructions the initialize answer carries for the logged-in account. */
	private function instructions(): string
	{
		ServedAccess::Forget();
		AccessPolicy::Remember(AccessPolicy::Unrestricted());
		ServedElements::RememberServed();

		return ServerInstructions::ForCaller(AccessPolicy::Current());
	}

	/**
	 * A class this account reads and the right is refused on, for what a tool still served says per class. The
	 * first readable class without the right, or an unreadable one (the tool answers as for any class that is not
	 * there).
	 */
	private function classWithout(int $iAction): string
	{
		$sUnreadable = null;
		foreach (MetaModel::GetClasses() as $sClass) {
			if (MetaModel::IsAbstract($sClass) || !ExclusionPolicy::Serves($sClass) || ChangeLogReservation::IsReserved($sClass) || AttachmentReservation::IsReserved($sClass) || !MetaModel::HasCategory($sClass, 'bizmodel')) {
				continue;
			}
			if (!UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
				$sUnreadable ??= $sClass;
				continue;
			}
			if (!UserRights::IsActionAllowed($sClass, $iAction)) {
				return $sClass;
			}
		}
		if ($sUnreadable === null) {
			$this->markTestSkipped('This account may do it on every class it reads and reads every class.');
		}

		return $sUnreadable;
	}

	/** Runs a tool's own check: the refusal it gives, whatever served it. @param callable(): mixed $fCall */
	private function refusalOf(callable $fCall): string
	{
		try {
			$fCall();
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail('The call was not refused.');
	}

	// ---- the cases ------------------------------------------------------------------------------------------------------

	/** Every profile this iTop holds, alone: a tool is served exactly when some class lets it be used. */
	public function testEveryProfileIsServedExactlyTheWritingToolsSomeClassLetsItUse(): void
	{
		foreach (self::profileNames() as $sProfile) {
			$this->loginWith([$sProfile]);
			$aGrants = $this->grants();
			$aListed = $this->listed();

			foreach (self::WRITING as $sTool) {
				$this->assertSame($aGrants[$sTool], in_array($sTool, $aListed, true), "{$sProfile}: {$sTool} is ".($aGrants[$sTool] ? 'withheld although a class lets it be used' : 'served although no class lets it be used'));
			}
			// What the rule does not touch: the person's own preference and every read.
			foreach (['core_set_obsolete_data', 'core_current_user', 'core_class_list'] as $sTool) {
				$this->assertContains($sTool, $aListed, "{$sProfile}: {$sTool} is not served");
			}
			UserRights::Logoff();
		}
	}

	/** The administrator is the control: it is served all of them, so the test above can fail the other way. */
	public function testAnAdministratorIsServedEveryWritingTool(): void
	{
		$this->loginWith(['Administrator']);

		$this->assertSame([], array_values(array_diff(self::WRITING, $this->listed())));
	}

	public function testAnAccountWhoseProfilesGrantNoWriteIsServedNoWritingTool(): void
	{
		$aSurvey = $this->survey();
		$sProfile = null;
		foreach ($aSurvey as $sName => $aGrants) {
			// One that reads, so that it is the account of a person who uses the endpoint: iTop's "Portal power user"
			// alone grants nothing at all.
			if (!in_array(true, $aGrants, true) && !in_array($sName, ['Altioo MCP Services User', 'REST Services User', 'Portal power user'], true) && strpos($sName, 'MCP ') !== 0) {
				$sProfile = $sName;
				break;
			}
		}
		if ($sProfile === null) {
			if (version_compare(ITOP_VERSION, self::FIRST_VERSION_WITH_READ_ONLY_PROFILES, '>=')) {
				$this->fail('iTop '.ITOP_VERSION.' ships read-only profiles and none of them was found.');
			}
			$this->markTestSkipped('iTop '.ITOP_VERSION.' ships no profile that grants no write (the three ReadOnly profiles are new in '.self::FIRST_VERSION_WITH_READ_ONLY_PROFILES.').');
		}

		$this->loginWith([$sProfile]);
		$aListed = $this->listed();

		$this->assertSame([], array_values(array_intersect(self::WRITING, $aListed)), "{$sProfile} is served a tool that writes");
		$this->assertContains('core_object_get', $aListed, 'what it may do is still served');
		$this->assertContains('core_set_obsolete_data', $aListed, 'the person\'s own preference is not a write of an object');

		// It is told so, in its first lines, rather than pointed at tools it does not have.
		$sText = (string)preg_replace('/\s+/', ' ', $this->instructions());
		$this->assertStringContainsString('No tool that creates or changes an object is served on this connection: the iTop profiles of this account grant it no write on any class.', $sText);
		$this->assertSame(ServedAccess::WRITES_BY_RIGHTS, ServedAccess::WritesWithheldBy());

		// And a tool that is not served is still answered by its own checks, as before, if one is reached (a stale client).
		$sClass = $this->classWithout(UR_ACTION_CREATE);
		$this->assertStringContainsString(UserRights::IsActionAllowed($sClass, UR_ACTION_READ) ? "cannot create objects of class '{$sClass}'" : "Unknown class '{$sClass}'", $this->refusalOf(static fn () => ObjectCreate::execute($sClass, ['name' => 'x'], true)));
	}

	public function testAnAccountThatMayWriteButApplyNoTransitionIsNotServedTheTransitionTool(): void
	{
		$aSurvey = $this->survey();
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => ($a['core_object_create'] || $a['core_object_update']) && !$a['core_object_apply_stimulus'], 'a write and no transition');

		$this->loginWith([$sProfile]);
		$aListed = $this->listed();

		$this->assertNotContains('core_object_apply_stimulus', $aListed, "{$sProfile} may apply no transition and is served the tool");
		$this->assertTrue(in_array('core_object_create', $aListed, true) || in_array('core_object_update', $aListed, true), "{$sProfile} may write and is served no writing tool");

		// What it is still served refuses per class, as before: a class it may not create is not created.
		if (in_array('core_object_create', $aListed, true)) {
			$sClass = $this->classWithout(UR_ACTION_CREATE);
			$this->assertStringContainsString(UserRights::IsActionAllowed($sClass, UR_ACTION_READ) ? "cannot create objects of class '{$sClass}'" : "Unknown class '{$sClass}'", $this->refusalOf(static fn () => ObjectCreate::execute($sClass, ['name' => 'x'], true)));
		}
		if (in_array('core_object_update', $aListed, true)) {
			$sClass = $this->classWithout(UR_ACTION_MODIFY);
			$this->assertStringContainsString(UserRights::IsActionAllowed($sClass, UR_ACTION_READ) ? "cannot modify objects of class '{$sClass}'" : "Unknown class '{$sClass}'", $this->refusalOf(static fn () => ObjectUpdate::execute($sClass, 1, ['name' => 'x'], true)));
		}
	}

	/** `core_current_user` says `write` only to an account served a tool that changes an object: not for its preference. */
	public function testTheWriteCapabilityIsReportedOnlyWhereAnObjectCanBeChanged(): void
	{
		$aSurvey = $this->survey();
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => !in_array(true, $a, true), 'no write at all');
		$this->loginWith([$sProfile]);
		$this->assertContains('core_set_obsolete_data', $this->listed());
		$this->assertSame(['read'], ServedAccess::Current()['capabilities'], "{$sProfile} may change no object");
		UserRights::Logoff();

		$this->loginWith(['Administrator']);
		$this->listed();
		$this->assertContains('write', ServedAccess::Current()['capabilities']);
	}

	/** Every profile of the account counts: a transition granted by the second one is a transition the account may apply. */
	public function testATransitionGrantedByAnotherProfileOfTheAccountKeepsTheTool(): void
	{
		$aSurvey = $this->survey();
		$sWithout = $this->profileWhere($aSurvey, static fn (array $a): bool => ($a['core_object_create'] || $a['core_object_update']) && !$a['core_object_apply_stimulus'], 'a write and no transition');
		$sWith = null;
		foreach ($aSurvey as $sName => $aGrants) {
			if ($aGrants['core_object_apply_stimulus'] && $sName !== 'Administrator') {
				$sWith = $sName;
				break;
			}
		}
		if ($sWith === null) {
			$this->markTestSkipped('No profile of this iTop grants a transition apart from the administrator.');
		}

		$this->loginWith([$sWithout]);
		$this->assertNotContains('core_object_apply_stimulus', $this->listed(), "{$sWithout} alone");
		UserRights::Logoff();

		$this->loginWith([$sWithout, $sWith]);
		$this->assertContains('core_object_apply_stimulus', $this->listed(), "{$sWithout} and {$sWith} together");
	}

	public function testAnAccountThatMayDeleteNothingIsNotServedTheDeleteTools(): void
	{
		$aSurvey = $this->survey();
		// One that writes without deleting if this iTop has any (stock iTop has none: every profile that writes deletes
		// somewhere), else one that may do nothing.
		$sProfile = null;
		foreach ([static fn (array $a): bool => !$a['core_object_delete'] && ($a['core_object_create'] || $a['core_object_update']), static fn (array $a): bool => !$a['core_object_delete']] as $fFits) {
			foreach ($aSurvey as $sName => $aGrants) {
				if ($fFits($aGrants) && !in_array($sName, ['Altioo MCP Services User', 'REST Services User'], true)) {
					$sProfile = $sName;
					break 2;
				}
			}
		}
		if ($sProfile === null) {
			$this->markTestSkipped('Every profile of this iTop may delete something.');
		}

		$this->loginWith([$sProfile]);
		$aListed = $this->listed();

		$this->assertNotContains('core_object_delete', $aListed, "{$sProfile} may delete nothing");
		$this->assertNotContains('core_object_bulk_delete', $aListed, "{$sProfile} may delete nothing");

		// Asked directly, the tool's own checks still answer.
		$sClass = $this->classWithout(UR_ACTION_DELETE);
		$this->assertStringContainsString(UserRights::IsActionAllowed($sClass, UR_ACTION_READ) ? "cannot delete objects of class '{$sClass}'" : "Unknown class '{$sClass}'", $this->refusalOf(static fn () => ObjectDelete::execute($sClass, 1, true)));
	}

	public function testAnAccountWithNoBulkRightIsNotServedTheBulkTools(): void
	{
		$aSurvey = $this->survey();
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => $a['core_object_create'] && $a['core_object_update'] && !$a['core_object_bulk_create'] && !$a['core_object_bulk_update'], 'a create and a modify and no bulk right');

		$this->loginWith([$sProfile]);
		$aListed = $this->listed();

		$this->assertContains('core_object_create', $aListed, "{$sProfile} may create");
		$this->assertContains('core_object_update', $aListed, "{$sProfile} may modify");
		foreach (['core_object_bulk_create', 'core_object_bulk_update'] as $sTool) {
			$this->assertNotContains($sTool, $aListed, "{$sProfile} holds no bulk right and is served {$sTool}");
		}

		// The tool still served keeps its own gate: a class it may modify one at a time and not in bulk says so.
		foreach (MetaModel::GetClasses() as $sClass) {
			if (!MetaModel::IsAbstract($sClass) && ExclusionPolicy::Serves($sClass) && UserRights::IsActionAllowed($sClass, UR_ACTION_READ) && UserRights::IsActionAllowed($sClass, UR_ACTION_MODIFY) && !UserRights::IsActionAllowed($sClass, UR_ACTION_BULK_MODIFY)) {
				$this->assertStringContainsString("in bulk. Acting on them one at a time may still be allowed.", $this->refusalOf(static fn () => ObjectBulkUpdate::execute($sClass, [1], ['name' => 'x'], true)));

				return;
			}
		}
		$this->markTestSkipped("{$sProfile} may modify nothing it may not also modify in bulk.");
	}

	/** Portal mode is not asked: the portal's own rules decide there, and a console right that does not exist is no reason. */
	public function testPortalModeIsServedWhatThePortalOffersWhateverTheConsoleRights(): void
	{
		if (!class_exists('Combodo\iTop\Portal\Brick\BrickCollection')) {
			$this->markTestSkipped('Needs the stock portal.');
		}
		$aSurvey = $this->survey();
		// The portal's account holds no right to create an attachment, and the portal attaches files all the same.
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => !$a['core_object_attach'] && $a['core_object_create'], 'a create and no way to attach');
		$this->loginWith([$sProfile]);
		$this->assertNotContains('core_object_attach', $this->listed(), 'in the console it cannot attach');

		RequestScope::EnterPortal('itop-portal');
		$oTool = MCPRegistry::GetTools()['core_object_attach'];

		$this->assertFalse(ServedElements::isHidden('core_object_attach', $oTool, [], AccessPolicy::Unrestricted()), 'the portal-aware tool is not asked of console rights in portal mode');
	}

	/** A pack's tool that took one of the names is not this module's own and is not asked (ADR 0014). */
	public function testAPacksToolOfTheSameNameIsNotAsked(): void
	{
		require_once dirname(__DIR__).'/Support/SpoofedCorePortalTool.php';
		require_once dirname(__DIR__).'/Support/SpoofedCoreTool.php';

		$aSurvey = $this->survey();
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => !in_array(true, $a, true), 'no write at all');
		$this->loginWith([$sProfile]);
		$oSpoof = new \Altioo\iTop\Extension\MCP\Core\Spoof\SpoofedCoreTool();

		$this->assertFalse(ServedElements::isHidden('core_object_create', $oSpoof, [], AccessPolicy::Unrestricted()));
		$this->assertTrue(ServedElements::isHidden('core_object_create', MCPRegistry::GetTools()['core_object_create'], [], AccessPolicy::Unrestricted()), 'the module\'s own tool is');
	}

	/** The state of the database is not what the account is granted: a read-only instance does not empty every list. */
	public function testAReadOnlyDatabaseIsLeftToTheToolsOwnAnswer(): void
	{
		$aSurvey = $this->survey();
		$sProfile = $this->profileWhere($aSurvey, static fn (array $a): bool => $a['core_object_create'] && $a['core_object_update'], 'a create and a modify');
		$this->loginWith([$sProfile]);

		$oConfig = MetaModel::GetConfig();
		$this->iAccessMode = (int)$oConfig->Get('access_mode');
		$oConfig->Set('access_mode', ACCESS_READONLY);
		try {
			$this->assertTrue(MetaModel::DBIsReadOnly());
			$aListed = $this->listed();
			foreach (['core_object_create', 'core_object_update'] as $sTool) {
				$this->assertContains($sTool, $aListed, "{$sProfile} is served no {$sTool} while the database is read-only");
			}
			$sReadable = null;
			foreach (MetaModel::GetClasses() as $sClass) {
				if (!MetaModel::IsAbstract($sClass) && ExclusionPolicy::Serves($sClass) && !ChangeLogReservation::IsReserved($sClass) && !AttachmentReservation::IsReserved($sClass) && MetaModel::HasCategory($sClass, 'bizmodel') && UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
					$sReadable = $sClass;
					break;
				}
			}
			$this->assertNotNull($sReadable);
			$this->assertStringContainsString('database is in read-only mode', $this->refusalOf(static fn () => ObjectCreate::execute((string)$sReadable, ['name' => 'x'], true)));
		} finally {
			$this->restoreAccessMode();
		}
	}

	private function restoreAccessMode(): void
	{
		if ($this->iAccessMode !== null) {
			MetaModel::GetConfig()->Set('access_mode', $this->iAccessMode);
			$this->iAccessMode = null;
		}
	}
}
