<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\ObjectId;
use Altioo\iTop\Extension\MCP\Service\Audit\ReadSummary;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use DeletionPlan;
use MetaModel;
use Throwable;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * What a deletion would take with it: the cascade checked against the caller's rights, and the plan described to the caller.
 *
 * @api
 * @since 2.0.0
 */
final class DeletionCascade
{
	/** @var array<int, array{plan: DeletionPlan, files: array<int, array<string, mixed>>}> What PlanAttachments() answered for each plan, by the plan's object id, for the request (the plan is kept, so its id is not reused). */
	private static array $aAnsweredFiles = [];

	/** Files named per object before the rest are counted instead. */
	private const MAX_FILES_LISTED = 20;

	/**
	 * What a deletion would take with it, as a schema.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function DeletionPlanSchema(): array
	{
		$aObjectRef = [
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => [
				'class'        => ['type' => 'string'],
				'id'           => ['type' => 'integer'],
				'friendlyname' => ['type' => 'string'],
			],
		];

		return [
			'type'        => 'object',
			'description' => 'What iTop\'s cascading rules would do besides deleting the object itself.',
			'properties'  => [
				'deleted' => [
					'type'        => 'array',
					'items'       => $aObjectRef,
					'description' => 'Related objects deleted along with it.',
				],
				'updated' => [
					'type'        => 'array',
					'items'       => $aObjectRef,
					'description' => 'Related objects left in place but modified, e.g. an external key reset.',
				],
				'attachments' => [
					'type'        => 'array',
					'description' => 'Files that go with a deleted object, which iTop\'s attachments module removes outside the plan above: one entry per object (the one named in the call, or one of `deleted`) that has any.',
					'items'       => [
						'type'                 => 'object',
						'additionalProperties' => true,
						'properties'           => [
							'class'      => ['type' => 'string'],
							'id'         => ['type' => 'integer'],
							'count'      => ['type' => 'integer', 'description' => 'How many files go with that object.'],
							'files'      => [
								'type'  => 'array',
								'items' => [
									'type'                 => 'object',
									'additionalProperties' => true,
									'properties'           => ['id' => ['type' => 'integer'], 'filename' => ['type' => 'string']],
								],
								'description' => 'The files this user may read, as their ids and names.',
							],
							'not_listed' => ['type' => 'integer', 'description' => 'Files that go too and are not listed here, with no name: this user may not read them, or they are past the first '.self::MAX_FILES_LISTED.'. Absent when none.'],
						],
					],
				],
			],
			'required'    => ['deleted', 'updated', 'attachments'],
		];
	}

	/**
	 * Refuses a deletion whose cascade reaches objects this caller may not
	 * read, delete or modify.
	 *
	 * iTop does not do this, and the omission is deliberate on its side:
	 * MakeDeletionPlan() walks the references with
	 * GetReferencingObjectsForDeletion() in its allow-all-data mode, so the
	 * plan is complete whoever asked for it, and the console checks the delete right
	 * on the object the user clicked and on nothing the cascade drags along
	 * (cmdbabstract.class.inc.php). That is defensible there. A person clicked
	 * a button, saw the impact analysis iTop renders, and confirmed it.
	 *
	 * It is not defensible here. The caller is a language model acting on an
	 * instruction, often without a person reading the plan before the second
	 * call, and cascade is precisely the path by which "delete this one ticket"
	 * reaches classes an operator withheld on purpose. A right that can be
	 * routed around by deleting something else is not a right, and nothing in
	 * the audit trail would show it happening: the row says the tool deleted
	 * the ticket it was asked to delete.
	 *
	 * So this endpoint is stricter than the console, and knowingly: a deletion
	 * the console would perform can be refused here. That is the intended
	 * trade. An operator who wants the cascade to go through grants the rights
	 * on the classes it reaches, which is the same thing said out loud.
	 *
	 * Three questions per class in the plan, and the order matters. A class the
	 * caller cannot read at all is never named - the refusal says only that
	 * something unreadable is in the way, so a caller cannot map out the
	 * datamodel by deleting things and reading the error. A class it can read
	 * is named, because that is what makes the refusal actionable. The instance
	 * set is passed on the second and third, so an addon that grades rights per
	 * object gets to answer about these objects rather than about the class.
	 *
	 * One exemption, narrow on purpose (review 2026-11-23, B8; decided by Guy Couronne, 2026-11-24): deleting an
	 * Attachment also deletes the CMDBChangeOp rows that record it ("attachment added"), which iTop declares
	 * DEL_SILENT because they are its own bookkeeping (it resets their key to the attachment, which is how the plan
	 * lists them), and no non-administrator may read them. Those rows are not judged when, and only when, the
	 * object being deleted is an Attachment, the row is a change operation, every key the plan resets on it is a
	 * DEL_SILENT key to Attachment, and that key holds this very attachment. The console does the
	 * same: DeleteObjects() asks the delete right on the object clicked and nothing on the cascade. Every other
	 * row of the plan is judged as before, and the refusal still names a class the user may read.
	 *
	 * @param DeletionPlan $oPlan  A plan already computed by CheckToDelete().
	 * @param string       $sWhat  What is being deleted, e.g. "UserRequest::12", named in the refusal.
	 * @param string|null  $sRootClass The class of the object being deleted, for the one exemption above.
	 * @param int|null     $iRootId    Its id.
	 * @param bool         $bHostChecked The delete tool asked, in its own source, what ADR 0026 asks of an attachment's host and it passed. The Attachment itself, the root of the plan, is then not judged under the delete right (that entry only); everything else in the plan is.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When the cascade reaches something this caller may not touch.
	 *
	 * @since 1.0.0
	 */
	public static function CheckDeletionRights(DeletionPlan $oPlan, string $sWhat, ?string $sRootClass = null, ?int $iRootId = null, bool $bHostChecked = false): void
	{
		// A delete that would reach objects of a class this channel does not serve is not made here, and not
		// reported with them left out: a plan that shows less than what happens is how a delete goes wrong. It
		// does not say which class (doc/adr/0012).
		foreach ([$oPlan->ListDeletes(), $oPlan->ListUpdates()] as $aClasses) {
			foreach (array_keys($aClasses) as $sReached) {
				/** @psalm-suppress InvalidCast */
				if (ExclusionPolicy::ExcludesClass((string)$sReached)) {
					throw ToolRefusal::Because("{$sWhat} cannot be deleted here: it reaches related objects this channel does not serve. Do it in the iTop console.");
				}
			}
		}

		$aRefused  = [];
		$bUnreadable = false;

		foreach ($oPlan->ListDeletes() as $sClass => $aEntries) {
			self::JudgeCascadedClass(
				$sClass,
				self::ObjectsOf(self::WithoutItsRoot($sClass, $aEntries, $sRootClass, $iRootId, $bHostChecked), 'to_delete'),
				UR_ACTION_DELETE,
				'deleted',
				$aRefused,
				$bUnreadable
			);
		}

		foreach ($oPlan->ListUpdates() as $sClass => $aEntries) {
			self::JudgeCascadedClass(
				$sClass,
				self::ObjectsOf(self::WithoutItsOwnBookkeeping($sClass, $aEntries, $sRootClass, $iRootId), 'to_reset'),
				UR_ACTION_MODIFY,
				'modified',
				$aRefused,
				$bUnreadable
			);
		}

		if ($bUnreadable) {
			$aRefused[] = 'It also reaches related objects this user may not read.';
		}

		if (empty($aRefused)) {
			return;
		}

		throw ToolRefusal::Because(sprintf(
			'%s cannot be deleted: iTop\'s cascading rules would reach objects this user is not allowed to touch. %s '
			.'This endpoint checks the whole cascade, not just the object named in the call. '
			.'Ask an administrator for the missing rights, or delete the related objects explicitly first.',
			$sWhat,
			implode(' ', $aRefused)
		));
	}

	/**
	 * Records what is wrong with one class of the cascade, if anything is.
	 *
	 * @param array<int, DBObject> $aObjects
	 * @param array<int, string>   $aRefused     Appended to.
	 * @param bool                 $bUnreadable  Raised when a class cannot be named at all.
	 */
	private static function JudgeCascadedClass(
		string $sClass,
		array $aObjects,
		int $iAction,
		string $sWhatWouldHappen,
		array &$aRefused,
		bool &$bUnreadable
	): void
	{
		if (empty($aObjects)) {
			return;
		}

		// Asked without the set first, and answered without naming the class:
		// a caller who may not read the class has no business learning that it
		// exists, let alone that it points at what they just tried to delete.
		if (!UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
			$bUnreadable = true;

			return;
		}

		// An object of a class the account may read can still be out of its reach: another organisation's, whose
		// ticket this person is the caller of. iTop builds the plan with the rights off, and the rights add-on is not
		// asked about a set it is given, so what a query under the account does not return is not readable (the
		// reviewer's cascade finding, 2026-11-28). Said without a class, as for a class that cannot be read at all.
		if (!self::AllReturnedByAQuery($sClass, $aObjects)) {
			$bUnreadable = true;

			return;
		}

		$oSet = self::SetOf($sClass, $aObjects);

		if ($oSet !== null && !self::Grants($sClass, UR_ACTION_READ, $oSet)) {
			// The class is readable and these objects are not, which is an
			// object-level rule the class-level question above cannot see.
			$aRefused[] = sprintf(
				"It would have %s objects of class '%s' that this user may not read.",
				$sWhatWouldHappen,
				$sClass
			);

			return;
		}

		if (!self::Grants($sClass, $iAction, $oSet)) {
			$aRefused[] = sprintf(
				"It would have %s %d object(s) of class '%s', which this user may not %s.",
				$sWhatWouldHappen,
				count($aObjects),
				$sClass,
				$iAction === UR_ACTION_DELETE ? 'delete' : 'modify'
			);
		}
	}

	/**
	 * Whether a query under the caller's rights returns every one of these objects, which is what reading them is:
	 * the organisation limit and the datamodel's own filters apply to a query and not to the plan.
	 *
	 * Anything that cannot be asked counts as not returned: a plan that cannot be judged is not allowed.
	 *
	 * @param array<int, DBObject> $aObjects
	 */
	private static function AllReturnedByAQuery(string $sClass, array $aObjects): bool
	{
		$aIds = [];
		foreach ($aObjects as $oObject) {
			$aIds[(int)$oObject->GetKey()] = (int)$oObject->GetKey();
		}
		if ($aIds === []) {
			return true;
		}

		try {
			return (new DBObjectSet(ObjectQuery::ByIds($sClass, array_values($aIds))))->Count() >= count($aIds);
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * Whether the caller is allowed this action on these objects.
	 *
	 * IsActionAllowed() is tri-state, and the two states are read the way the
	 * bulk tools already read them: with the objects in hand,
	 * UR_ALLOWED_DEPENDS has been resolved and anything short of a yes is a no;
	 * without them - the set could not be built - only an outright refusal
	 * counts, because "depends on the object" is not an answer that can be
	 * given about objects nobody passed.
	 *
	 * The first half is the strict reading, and it is the one that belongs on
	 * a cascade: a DEPENDS treated as a yes here is a right the caller was
	 * never actually granted.
	 */
	private static function Grants(string $sClass, int $iAction, ?DBObjectSet $oSet): bool
	{
		$iAllowed = UserRights::IsActionAllowed($sClass, $iAction, $oSet);

		return $oSet === null
			? $iAllowed !== UR_ALLOWED_NO
			: $iAllowed === UR_ALLOWED_YES;
	}

	/**
	 * The entries of one class of the plan's deletions, less the attachment the call deletes when its host passed.
	 *
	 * @param array<int, array<string, mixed>> $aEntries
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function WithoutItsRoot(string $sClass, array $aEntries, ?string $sRootClass, ?int $iRootId, bool $bHostChecked): array
	{
		if (!$bHostChecked || $sRootClass === null || $iRootId === null
			|| !MetaModel::IsValidClass('Attachment') || !MetaModel::IsParentClass('Attachment', $sRootClass)
			|| $sClass !== $sRootClass) {
			return $aEntries;
		}

		return array_filter($aEntries, static fn (array $aData): bool => ObjectId::Normalise(($aData['to_delete'] ?? null) instanceof DBObject ? $aData['to_delete']->GetKey() : null) !== $iRootId);
	}

	/**
	 * The entries of one class of the plan's updates, less the bookkeeping rows of an attachment being deleted.
	 *
	 * See {@see CheckDeletionRights()} for what is exempt and why. iTop plans such a row as an update, not a
	 * deletion (its key to the attachment is nullable): it is reset when the attachment goes. Everything is asked of
	 * the plan's own entry: the class of the root, the class of the row, every key the plan resets on it, the
	 * propagation mode the datamodel gives that key, and the attachment the key holds.
	 *
	 * @param array<int, array<string, mixed>> $aEntries
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function WithoutItsOwnBookkeeping(string $sClass, array $aEntries, ?string $sRootClass, ?int $iRootId): array
	{
		if ($sRootClass === null || $iRootId === null
			|| !MetaModel::IsValidClass('Attachment') || !MetaModel::IsParentClass('Attachment', $sRootClass)
			|| !MetaModel::IsParentClass('CMDBChangeOp', $sClass)) {
			return $aEntries;
		}

		return array_filter($aEntries, static function (array $aData) use ($iRootId): bool {
			$oRow = $aData['to_reset'] ?? null;
			$aReset = $aData['attributes'] ?? [];
			if (!$oRow instanceof DBObject || $aReset === []) {
				return true;
			}
			foreach ($aReset as $sAttCode => $oAttDef) {
				if (!$oAttDef instanceof \AttributeExternalKey
					|| !MetaModel::IsParentClass('Attachment', $oAttDef->GetTargetClass())
					|| $oAttDef->GetDeletionPropagationOption() !== DEL_SILENT
					|| !self::StoredKeyIs($oRow, (string)$sAttCode, $iRootId)) {
					return true; // anything else is judged
				}
			}

			return false; // this attachment's own record
		});
	}

	/**
	 * Whether the row, as stored, holds this key. The plan's own object is no witness: iTop has reset the key in it
	 * by the time the plan is read. Asked of the database, with the rights off because the question is only whether
	 * one known row points at one known object, and the answer is a yes or a no that nothing is read from.
	 */
	private static function StoredKeyIs(DBObject $oRow, string $sAttCode, int $iId): bool
	{
		try {
			$oSearch = DBObjectSearch::FromOQL_AllData('SELECT '.get_class($oRow).' WHERE id = :row AND '.$sAttCode.' = :key');

			return (new DBObjectSet($oSearch, [], ['row' => (int)$oRow->GetKey(), 'key' => $iId]))->Count() === 1;
		} catch (Throwable $e) {
			return false; // not provable is not exempt
		}
	}

	/**
	 * The objects behind one class of a plan entry.
	 *
	 * @param array<int, array<string, mixed>> $aEntries
	 *
	 * @return array<int, DBObject>
	 */
	private static function ObjectsOf(array $aEntries, string $sKey): array
	{
		$aObjects = [];

		foreach ($aEntries as $aData) {
			$mObject = $aData[$sKey] ?? null;
			if ($mObject instanceof DBObject) {
				$aObjects[] = $mObject;
			}
		}

		return $aObjects;
	}

	/**
	 * Those objects as a set, so a rights addon that grades per object can.
	 *
	 * Null when the set cannot be built, which makes the caller fall back to
	 * the class-level answer rather than skip the check: a set this module
	 * failed to assemble is not evidence that anything is allowed.
	 *
	 * @param array<int, DBObject> $aObjects
	 */
	private static function SetOf(string $sClass, array $aObjects): ?DBObjectSet
	{
		try {
			return DBObjectSet::FromArray($sClass, $aObjects);
		} catch (Throwable $e) {
			return null;
		}
	}

	/**
	 * Remembers what the deletion of one object of a call takes with it, so that a later entry of the same call that is among
	 * those objects can be reported as what it is (review 2026-11-18, AC-2). The objects are named by hierarchy and id, which is
	 * how iTop keys them, so a subclass and its parent are the same object.
	 *
	 * @param array<string, string> $aLedger Hierarchy and id => the entry (`Class::id`) whose deletion took it. Filled.
	 *
	 * @since 2.1.0
	 */
	public static function NoteCascade(DeletionPlan $oPlan, string $sClass, int $iId, array &$aLedger): void
	{
		$sRoot = MetaModel::GetRootClass($sClass);
		foreach ($oPlan->ListDeletes() as $sDeletedClass => $aEntries) {
			foreach (array_keys($aEntries) as $mDeletedId) {
				$iDeletedId = ObjectId::Normalise($mDeletedId);
				$sDeletedRoot = MetaModel::GetRootClass((string)$sDeletedClass);
				if ($iDeletedId === null || ($iDeletedId === $iId && $sDeletedRoot === $sRoot)) {
					continue; // the entry itself
				}
				$aLedger[$sDeletedRoot.'::'.$iDeletedId] ??= "{$sClass}::{$iId}";
			}
		}
	}

	/**
	 * The entry of the call whose deletion took this object along, or null when none did.
	 *
	 * @param array<string, string> $aLedger As {@see NoteCascade()} filled it.
	 *
	 * @since 2.1.0
	 */
	public static function CascadeOf(string $sClass, int $iId, array $aLedger): ?string
	{
		return $aLedger[MetaModel::GetRootClass($sClass).'::'.$iId] ?? null;
	}

	/**
	 * The host hears that one of its attachments is going, as the console's edit form makes it hear, and the file's
	 * name is kept for the history line {@see AttachmentRemoved()} writes. Plumbing only: whether the attachment may
	 * go is decided by the delete tool, in its own source (ADR 0014).
	 *
	 * What a listener throws is **not** swallowed: in iTop's form the event is fired before the delete and an
	 * exception from a listener stops it (EventService::FireEvent() rethrows, at once for an EventException and after
	 * the other listeners for any other), so another extension's veto holds here too. The caller turns it into a
	 * refusal that does not repeat the listener's message. Only reading the file's name may fail quietly.
	 *
	 * @return string The file's name, '' when it cannot be read.
	 * @throws Throwable What a listener of EVENT_REMOVE_ATTACHMENT_FROM_OBJECT threw.
	 * @since 2.2.0
	 */
	public static function AttachmentRemoving(DBObject $oHost, DBObject $oAttachment): string
	{
		try {
			$oBlob = $oAttachment->Get('contents');
			$sName = $oBlob instanceof \ormDocument ? $oBlob->GetFileName() : '';
		} catch (Throwable $e) {
			ErrorReport::Log('Could not read the name of an attachment being removed: '.$e->getMessage());
			$sName = '';
		}

		$aData = ['attachment' => $oAttachment];
		$oHost->FireEvent(EVENT_REMOVE_ATTACHMENT_FROM_OBJECT, $aData);

		return $sName;
	}

	/**
	 * The "attachment removed" line the console leaves in the host's history (AttachmentPlugIn::UpdateAttachments()
	 * writes a CMDBChangeOpAttachmentRemoved with the file's name), which deleting the Attachment alone would not.
	 * A failure to write it is logged and does not turn a deletion that happened into a failure.
	 *
	 * @since 2.2.0
	 */
	public static function AttachmentRemoved(DBObject $oHost, string $sFilename): void
	{
		if (!class_exists('CMDBChangeOpAttachmentRemoved')) {
			return;
		}
		try {
			$oOp = new \CMDBChangeOpAttachmentRemoved();
			$oOp->Set('filename', $sFilename);
			$oOp->Set('objclass', get_class($oHost));
			$oOp->Set('objkey', $oHost->GetKey());
			$oOp->DBInsertNoReload();
		} catch (Throwable $e) {
			ErrorReport::Log('Could not write the "attachment removed" line of '.get_class($oHost).'::'.$oHost->GetKey().': '.$e->getMessage());
		}
	}

	/**
	 * What a deletion would take with it, as the two lists both delete tools
	 * report. An entry carries the object's friendlyname where {@see PlanNames()}
	 * gives one, so that a link reads as what it links and not as a number
	 * (retest of 2026-11-28).
	 *
	 * One implementation, read straight after {@see CheckDeletionRights()}: a
	 * rights rule applied to one copy of this and not the other is the bug a
	 * per-tool copy invites.
	 *
	 * No right is applied here by filtering which entries there are. It does not have to be: by the time
	 * a plan is serialised, CheckDeletionRights() has refused every plan holding
	 * an object this caller may not read and was not exempt, so the class and id
	 * of everything left are things they could have looked up themselves. That is
	 * the other half of why the check is a refusal rather than a mask - a plan
	 * shown to a person before they approve it has to be complete, and the only
	 * way for it to be both complete and safe is for the incomplete case not to
	 * exist.
	 *
	 * One thing is left out of it: the change log's own rows that iTop resets
	 * without a word, such as the "attachment added" line of an attachment being
	 * removed (review 2026-11-23, retest). They are history kept about the
	 * object, not something that happens to the user's data, they are served by no
	 * read tool, and a person approving the plan cannot act on their ids. Only an
	 * update is left out, and only when every key iTop resets on the row is one it
	 * declares silent; a change-log row that were deleted would be listed.
	 * CheckDeletionRights() has judged the whole plan before this, so leaving a
	 * row out here allows nothing.
	 *
	 * Each entry names its class, since an id alone says nothing: a business process, a solution and a server
	 * can all be number 1 (review 2026-11-23, B7). The object the call is about is left out when it is passed,
	 * as the schema's "besides deleting the object itself" says: iTop's plan lists it too.
	 *
	 * @param string|null $sClass The class of the object the call deletes, to leave it out of the plan.
	 * @param int|null    $iId    Its id.
	 * @param array<string, array<int, string>>|null $aNames What {@see PlanNames()} answered before the deletion; null reads them
	 *                    now, which is right for a dry run and finds nothing of what a real deletion has removed.
	 * @param array<int, array<string, mixed>>|null $aAttachments What {@see PlanAttachments()} answered before the deletion. Null is
	 *                    what that method answered for this plan, if it was asked, and otherwise asked now: right for a dry run, which
	 *                    refuses when the files cannot be served, and finding nothing of what a real deletion has already removed. So
	 *                    a tool that deletes asks {@see PlanAttachments()} before the write, as it asks {@see PlanNames()}, and a pack's
	 *                    contract check warns when it never does (R31-PA-1).
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 * @since 2.2.0 Entries carry their class and, where the account may read the object, its friendlyname; the object itself is left out when named, and so are the change log's silent updates.
	 * @since 2.2.0 The plan lists the files that go with the objects it deletes, under `attachments`.
	 * @since 2.2.0 Without `$aAttachments` the files are asked here, not reported as none.
	 */
	public static function SerializeDeletionPlan(?DeletionPlan $oPlan, ?string $sClass = null, ?int $iId = null, ?array $aNames = null, ?array $aAttachments = null): array
	{
		if ($oPlan === null) {
			return ['deleted' => [], 'updated' => [], 'attachments' => []];
		}

		$aNames ??= self::PlanNames($oPlan);
		// Never "none" for what was not asked: iTop's attachments module removes a host's files whatever the caller of this
		// method did, so a plan that left them out would say less than what happens (R31-PA-1).
		$aAttachments ??= self::$aAnsweredFiles[spl_object_id($oPlan)]['files'] ?? self::PlanAttachments($oPlan, $sClass !== null && $iId !== null ? "{$sClass}::{$iId}" : 'This object');
		$fEntry = static function (string $sReached, int|string $mReachedId) use ($aNames): array {
			$sName = $aNames[$sReached][(int)$mReachedId] ?? null;

			return ['class' => $sReached] + WriteOutcome::Identity($sReached, $mReachedId) + ($sName === null ? [] : ['friendlyname' => $sName]);
		};

		$aDeleted = [];
		$aUpdated = [];
		$sRoot = $sClass === null ? null : MetaModel::GetRootClass($sClass);

		foreach ($oPlan->ListDeletes() as $sReached => $aEntries) {
			foreach (array_keys($aEntries) as $mReachedId) {
				// The same object whether named by a subclass or its parent, as NoteCascade() reads it.
				if ($sRoot !== null && $iId !== null && ObjectId::Normalise($mReachedId) === $iId && MetaModel::GetRootClass((string)$sReached) === $sRoot) {
					continue;
				}
				$aDeleted[] = $fEntry((string)$sReached, $mReachedId);
			}
		}

		foreach ($oPlan->ListUpdates() as $sReached => $aEntries) {
			foreach ($aEntries as $mReachedId => $aData) {
				if (self::IsSilentHistory((string)$sReached, (array)$aData)) {
					continue;
				}
				$aUpdated[] = $fEntry((string)$sReached, $mReachedId);
			}
		}

		// The ids behind each entry are for the audit row ({@see NoteAttachmentsRemoved()}), not for the caller.
		$aFiles = array_map(static function (array $aEntry): array {
			unset($aEntry['ids']);

			return $aEntry;
		}, $aAttachments ?? []);

		return ['deleted' => $aDeleted, 'updated' => $aUpdated, 'attachments' => array_values($aFiles)];
	}

	/**
	 * The friendly names of a plan's objects that this caller may be told, to ask **before** a deletion: what it removes
	 * cannot be read after it.
	 *
	 * Read by a query under the caller's rights and not off the plan's own objects, which iTop loads with the rights off:
	 * {@see CheckDeletionRights()} asks the rights of a class, which the shipped addon answers whatever the objects, and
	 * an id was all a plan said of one. An object the query does not give this caller has no name here. Nor has one of a
	 * class whose name is not served (doc/adr/0012), or of the change log. Each name given is noted as a read.
	 *
	 * @return array<string, array<int, string>> Class => id => friendlyname.
	 *
	 * @since 2.2.0
	 */
	public static function PlanNames(?DeletionPlan $oPlan): array
	{
		if ($oPlan === null) {
			return [];
		}

		$aIds = [];
		foreach ([$oPlan->ListDeletes(), $oPlan->ListUpdates()] as $aClasses) {
			foreach ($aClasses as $sClass => $aEntries) {
				foreach (array_keys($aEntries) as $mId) {
					$iId = ObjectId::Normalise($mId);
					if ($iId !== null) {
						$aIds[(string)$sClass][$iId] = $iId;
					}
				}
			}
		}

		$aNames = [];
		foreach ($aIds as $sClass => $aOfClass) {
			try {
				if (ChangeLogReservation::IsReserved($sClass) || !ExclusionPolicy::Serves($sClass)
					|| ExclusionPolicy::ExcludesAttribute($sClass, 'friendlyname') || !UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
					continue;
				}
				$oSet = new DBObjectSet(ObjectQuery::ByIds($sClass, $aOfClass));
				while ($oObject = $oSet->Fetch()) {
					$iId = (int)$oObject->GetKey();
					// Asked of the object's own class too, should the plan file it under a parent: the name is that class's.
					$sOwn = get_class($oObject);
					if ($sOwn !== $sClass && (!ExclusionPolicy::Serves($sOwn) || ExclusionPolicy::ExcludesAttribute($sOwn, 'friendlyname')
						|| !UserRights::IsActionAllowed($sOwn, UR_ACTION_READ))) {
						continue;
					}
					$aNames[$sClass][$iId] = (string)$oObject->GetRawName();
					ReadSummary::Note($sOwn, $iId);
				}
			} catch (Throwable $e) {
				// A name is a help to the reader of the plan, never a reason to fail the call: the entry keeps its class and id.
				ErrorReport::Log('Could not name the '.$sClass.' objects of a deletion plan: '.get_class($e));
			}
		}

		return $aNames;
	}

	/**
	 * The files that go with what a deletion removes, which iTop does outside the deletion plan.
	 *
	 * The attachments module deletes the attachments of every object it removes whose class is one it serves
	 * (its `allowed_classes` setting, `Ticket` by default and its subclasses): iTop 3.2 from the object's own
	 * delete (`iApplicationObjectExtension::OnDBDelete()`), 3.3 from the event fired after it
	 * (`EVENT_DB_AFTER_DELETE`), in both cases for each object of the plan, the cascade's included, with the query
	 * `SELECT Attachment WHERE item_class = <the object's class> AND item_id = <its id>`. None of it is in the plan,
	 * so a ticket whose plan said nothing else goes lost its files all the same (review 2026-12-09, R30-1).
	 *
	 * The query is the module's own, asked as the caller (what the module does is what is listed: files this account's
	 * scope does not return are not removed either). A file is **named** (id and file name) where the caller may read the
	 * attachment and its `contents`; the rest are counted, never named. Absent as everywhere under
	 * [ADR 0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md): when `Attachment` is excluded, a
	 * deletion that would remove any is **refused, naming nothing**, as one reaching another excluded class is
	 * ({@see CheckDeletionRights()}), because a plan that shows less than what happens is how a delete goes wrong.
	 * Asked before the write, since what it removes cannot be read afterwards.
	 *
	 * @param DeletionPlan|null $oPlan  A plan already computed by CheckToDelete().
	 * @param string            $sWhat  What is being deleted, e.g. "UserRequest::12", named in a refusal.
	 *
	 * @return array<int, array{class: string, id: int, count: int, files: array<int, array{id: int, filename?: string}>, not_listed?: int, ids: array<int, int>}>
	 *               One entry per object that has any; `ids` is every attachment's key, for {@see NoteAttachmentsRemoved()}.
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When files would go and this channel does not serve them.
	 *
	 * @since 2.2.0
	 */
	public static function PlanAttachments(?DeletionPlan $oPlan, string $sWhat): array
	{
		$aEntries = self::planAttachmentsOf($oPlan, $sWhat);
		if ($oPlan !== null) {
			// Remembered for {@see SerializeDeletionPlan()}, which is asked after a real deletion, when they can no longer be found.
			self::$aAnsweredFiles[spl_object_id($oPlan)] = ['plan' => $oPlan, 'files' => $aEntries];
		}

		return $aEntries;
	}

	/**
	 * For tests, and for a runner that serves more than one request.
	 *
	 * @internal Request state, cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Forget(): void
	{
		self::$aAnsweredFiles = [];
	}

	/** @return array<int, array<string, mixed>> */
	private static function planAttachmentsOf(?DeletionPlan $oPlan, string $sWhat): array
	{
		if ($oPlan === null || !MetaModel::IsValidClass('Attachment')) {
			return [];
		}

		$aAllowed = array_filter((array)MetaModel::GetModuleSetting('itop-attachments', 'allowed_classes', ['Ticket']), 'is_string');
		$aOwners = []; // class => id => id, the class of the object itself
		foreach ($oPlan->ListDeletes() as $sClass => $aEntries) {
			foreach ($aEntries as $mId => $aData) {
				$iId = ObjectId::Normalise($mId);
				$oObject = is_array($aData) ? ($aData['to_delete'] ?? null) : null;
				$sOwn = $oObject instanceof DBObject ? get_class($oObject) : (string)$sClass;
				if ($iId === null) {
					continue;
				}
				foreach ($aAllowed as $sAllowed) {
					if (is_a($sOwn, $sAllowed, true)) {
						$aOwners[$sOwn][$iId] = $iId;
						break;
					}
				}
			}
		}
		if ($aOwners === []) {
			return [];
		}

		$aFound = []; // class => id => array<int, DBObject>
		foreach ($aOwners as $sOwn => $aIds) {
			foreach (array_chunk(array_values($aIds), 200) as $aChunk) {
				$oSearch = DBObjectSearch::FromOQL('SELECT Attachment WHERE item_class = :class AND item_id IN (:ids)');
				$oSet = new DBObjectSet($oSearch, ['id' => true], ['class' => $sOwn, 'ids' => $aChunk]);
				while ($oAttachment = $oSet->Fetch()) {
					$aFound[$sOwn][(int)$oAttachment->Get('item_id')][] = $oAttachment;
				}
			}
		}
		if ($aFound === []) {
			return [];
		}

		if (ExclusionPolicy::ExcludesClass('Attachment')) {
			throw ToolRefusal::Because("{$sWhat} cannot be deleted here: it reaches related objects this channel does not serve. Do it in the iTop console.");
		}

		$bMayName = !ExclusionPolicy::ExcludesAttribute('Attachment', 'contents');
		$aEntries = [];
		foreach ($aFound as $sOwn => $aById) {
			ksort($aById);
			foreach ($aById as $iId => $aAttachments) {
				$aFiles = [];
				$aKeys = [];
				foreach ($aAttachments as $oAttachment) {
					$aKeys[] = (int)$oAttachment->GetKey();
					if (count($aFiles) >= self::MAX_FILES_LISTED || !self::MayReadAttachment($oAttachment)) {
						continue;
					}
					$aFile = ['id' => (int)$oAttachment->GetKey()];
					$sName = $bMayName ? self::FileNameOf($oAttachment) : null;
					if ($sName !== null) {
						$aFile['filename'] = $sName;
					}
					$aFiles[] = $aFile;
					ReadSummary::Note('Attachment', (int)$oAttachment->GetKey());
				}
				$aEntry = ['class' => $sOwn, 'id' => $iId, 'count' => count($aKeys), 'files' => $aFiles];
				if (count($aKeys) > count($aFiles)) {
					$aEntry['not_listed'] = count($aKeys) - count($aFiles);
				}
				$aEntry['ids'] = $aKeys;
				$aEntries[] = $aEntry;
			}
		}

		return $aEntries;
	}

	/**
	 * Says, on the audit row, which of the files {@see PlanAttachments()} listed are gone: each is an object written, which
	 * iTop keeps no history of and the write cap and `core_my_activity` would otherwise not see (ADR 0019, Amendment 1).
	 * Asked of the database, so a file the deletion did not reach is not said.
	 *
	 * @param array<int, array<string, mixed>> $aEntries As {@see PlanAttachments()} answered, before the deletion.
	 *
	 * @since 2.2.0
	 */
	public static function NoteAttachmentsRemoved(array $aEntries): void
	{
		$aKeys = [];
		foreach ($aEntries as $aEntry) {
			foreach ((array)($aEntry['ids'] ?? []) as $iKey) {
				$aKeys[(int)$iKey] = (int)$iKey;
			}
		}
		if ($aKeys === [] || !MetaModel::IsValidClass('Attachment')) {
			return;
		}

		$aRemaining = [];
		try {
			foreach (array_chunk(array_values($aKeys), 200) as $aChunk) {
				$oSearch = DBObjectSearch::FromOQL_AllData('SELECT Attachment WHERE id IN (:ids)');
				$oSet = new DBObjectSet($oSearch, [], ['ids' => $aChunk]);
				while ($oRemaining = $oSet->Fetch()) {
					$aRemaining[(int)$oRemaining->GetKey()] = true;
				}
			}
		} catch (Throwable $e) {
			// Not provable is not said: a file reported removed that is still there would be a false statement on the row.
			ErrorReport::Log('Could not tell which attachments a deletion removed: '.get_class($e));

			return;
		}

		foreach ($aKeys as $iKey) {
			if (!isset($aRemaining[$iKey])) {
				WriteSummary::Note('Attachment', $iKey, WriteSummary::DELETED);
			}
		}
	}

	/** Whether this account may read the attachment itself, as a read by id would ask it. */
	private static function MayReadAttachment(DBObject $oAttachment): bool
	{
		$oSet = self::SetOf('Attachment', [$oAttachment]);

		return UserRights::IsActionAllowed('Attachment', UR_ACTION_READ) !== UR_ALLOWED_NO && self::Grants('Attachment', UR_ACTION_READ, $oSet);
	}

	/** The file's name, where this account may read the attribute that holds it, else null. */
	private static function FileNameOf(DBObject $oAttachment): ?string
	{
		try {
			$oSet = null;
			if (!ObjectSerializer::MayReadAttribute($oAttachment, 'Attachment', 'contents', $oSet)) {
				return null;
			}
			$oBlob = $oAttachment->Get('contents');
			$sName = $oBlob instanceof \ormDocument ? $oBlob->GetFileName() : '';

			return $sName === '' ? null : $sName;
		} catch (Throwable $e) {
			return null;
		}
	}

	/**
	 * The marker for the names a plan carries, which are text other people wrote: nothing when no plan carries any.
	 *
	 * @param array<int, array<string, mixed>> $aPlans As {@see SerializeDeletionPlan()} answers.
	 * @param string                           $sAt    Where a plan is in the answer, e.g. "deletionPlan".
	 *
	 * @return array{untrusted_text?: array{fields: array<int, string>, note: string}}
	 *
	 * @since 2.2.0
	 */
	public static function UntrustedPlan(array $aPlans, string $sAt = 'deletionPlan'): array
	{
		$aFields = [];
		foreach ($aPlans as $aPlan) {
			foreach (['deleted', 'updated'] as $sList) {
				if (array_column((array)($aPlan[$sList] ?? []), 'friendlyname') !== []) {
					$aFields[$sList] = "{$sAt}.{$sList}[].friendlyname";
				}
			}
		}

		foreach ($aPlans as $aPlan) {
			foreach ((array)($aPlan['attachments'] ?? []) as $aEntry) {
				if (array_column((array)($aEntry['files'] ?? []), 'filename') !== []) {
					$aFields['attachments'] = "{$sAt}.attachments[].files[].filename";
				}
			}
		}

		return $aFields === [] ? [] : ['untrusted_text' => ['fields' => array_values($aFields), 'note' => UntrustedMarker::UNTRUSTED_NOTICE]];
	}

	/**
	 * Whether an update of the plan is the change log looking after itself: a row of it, on which every key reset is
	 * one the datamodel declares silent. Asked of the plan's own entry, so a dry run and the real deletion, whose
	 * rows are reset by the time it is read, answer alike.
	 *
	 * @param array<string, mixed> $aData
	 */
	private static function IsSilentHistory(string $sClass, array $aData): bool
	{
		$aReset = $aData['attributes'] ?? [];
		if (!ChangeLogReservation::IsReserved($sClass) || !is_array($aReset) || $aReset === []) {
			return false;
		}
		foreach ($aReset as $oAttDef) {
			if (!$oAttDef instanceof \AttributeExternalKey || $oAttDef->GetDeletionPropagationOption() !== DEL_SILENT) {
				return false;
			}
		}

		return true;
	}
}
