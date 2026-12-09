<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectGrades;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Service\Write\DeletionCascade;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use UserRights;
use DBObject;
use DBObjectSet;
use DeletionPlan;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * Delete an existing iTop object.
 *
 * iTop's DBDelete handles cascading deletion plans automatically.
 * The response includes the deletion plan summary so the caller
 * knows what related objects were also affected.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectDelete extends AbstractMCPTool
{

	public function getNamespace(): string
	{
		return 'core';
	}

	/** Reading and writing the objects themselves. */
	public function getToolset(): string
	{
		return 'objects';
	}


	protected function defaultTitle(): string
	{
		return 'Delete Object';
	}

	public function getDescription(): ?string
	{
		return 'Delete one object. iTop\'s cascading rules may delete or update related ones: the dry run reports that deletion plan, what else goes or changes, attachments included. Show the user the plan, not just the object. '
			.'The whole cascade is checked against this user\'s rights, so it can be refused for what it would reach; the refusal names that class when this user may read it. '
			.'An Attachment is the exception to the delete right: whoever may edit the object it belongs to may remove it, unless that object is read-only in its state.';
	}

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Delete iTop object',
			readOnlyHint: false,
			destructiveHint: true, // permanent + cascade
			idempotentHint: false, // 2nd call typically errors
			openWorldHint: false,
		);
	}

	public function getOutputSchema(): ?array
	{
		return WriteOutcome::OutcomeSchema([
			'deletionPlan' => DeletionCascade::DeletionPlanSchema(),
		]);
	}

	public function getInputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'class'   => [
					'type'        => 'string',
					'description' => 'iTop class name, from core_class_list.',
				],
				'id'  => [
					'type'        => 'integer',
					'description' => 'The ID of the object to delete.',
					'minimum'     => 1,
				],
				'obsolete_ok' => WriteOutcome::ObsoleteOkSchemaProperty('delete'),
				'simulate' => [
					'type'        => 'boolean',
					'description' => 'true (the default) computes and returns the deletion plan without deleting anything. Show the plan to the user, then call again with simulate=false to delete.',
					'default'     => true,
				],
				'comment'  => ChangeTracking::CommentSchemaProperty('the object is being deleted'),
			],
			'required' => ['class', 'id'],
		];
	}

	/**
	 * Calls the object deletion.
	 *
	 * @param string $class The class of the object to delete
	 * @param int $id The ID of the object to delete
	 * @param bool $simulate When true (default), only the deletion plan is computed and returned
	 * @param bool $obsolete_ok Delete an obsolete object even though this account hides them
	 * @param string|null $comment Why the object is being deleted, recorded on the audit row
	 * @return array The result of the deletion operation
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown, if access is denied, if the object is not found, or if the deletion plan has a stopper.
	 */
	public static function execute(
		string  $class,
		int     $id,
		bool    $simulate = true,
		bool    $obsolete_ok = false,
		?string $comment = null,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		if ($id < 1) {
			throw ToolRefusal::Because("Invalid ID. Please specify a valid object ID.");
		}

		if (!ExclusionPolicy::Serves($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}
		$sAccessRefusal = AccessGrants::RefusalFor($class, $id);
		if ($sAccessRefusal !== null) {
			throw ToolRefusal::Because($sAccessRefusal);
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}

		if (MetaModel::DBIsReadOnly()) {
			throw ToolRefusal::Because("The database is in read-only mode, cannot delete objects.");
		}

		if (MetaModel::IsAbstract($class)) {
			throw ToolRefusal::Because("Class '{$class}' is abstract, cannot delete.");
		}

		// An attachment is removed by whoever may edit its host, as the console's edit form lets them (ADR 0026): the
		// host check below replaces the delete right on the class, here and per object. Any other class is as it was.
		$bAttachment = MetaModel::IsValidClass('Attachment') && MetaModel::IsParentClass('Attachment', $class);
		if (!$bAttachment && !UserRights::IsActionAllowed($class, UR_ACTION_DELETE)) {
			throw ToolRefusal::Because("Access denied: cannot delete objects of class '{$class}'.");
		}

		// Check access rights on the specific object before retrieving it, to avoid information leaks about the existence of the object
		$oSearch = ObjectQuery::ById($class, $id);
		$oSet = new DBObjectSet($oSearch);
		// Based on GetRelated - object search manages read access
		if ($oSet->Count() === 0) {
			throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
		}

		// Fetch() instantiates the leaf from the finalclass column it has
		// already read, so the object in hand names its own class.
		// GetFinalClassName() was a query asking for something that had already
		// arrived. Rewound immediately: IsActionAllowed() below is handed this
		// same set, and the rights addon is free to iterate it.
		$oObject = $oSet->Fetch();
		$oSet->Rewind();

		$sFinalClass = get_class($oObject);
		if ($sFinalClass !== $class) {
			if (ExclusionPolicy::ExcludesClass($sFinalClass) || !UserRights::IsActionAllowed($sFinalClass, UR_ACTION_READ)) {
				throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
			}
			$oSetFinal = new DBObjectSet(ObjectQuery::ById($sFinalClass, $id));
			// Based on GetRelated - object search manages read access
			if ($oSetFinal->Count() === 0) {
				throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
			}
			// Even if the rights are allowed, this is not the correct class to use.
			throw ToolRefusal::Because("Object {$class}::{$id} is of class '{$sFinalClass}'. Rerun the delete with the correct final class."); // hide that the object exists
		}

		if (!$bAttachment && !UserRights::IsActionAllowed($class, UR_ACTION_DELETE, $oSet)) {
			throw ToolRefusal::Because(
				"Access denied: cannot delete objects of class '{$class}'.".self::retirementHint($oObject, $sFinalClass)
			);
		}
		if ($oObject->IsReadOnly()) {
			throw ToolRefusal::Because("Object {$class}::{$id} is in read-only mode, cannot delete object.");
		}

		// An attachment is removed from its host's edit form in the console, so what the console asks of the host is
		// asked here: the host exists and is readable and served, the account may modify it (this object, not only the
		// class), and the attachments module does not freeze it for the back office (closed tickets by default). The
		// cascade check above no longer stops these incidentally for a non-administrator (review 2026-11-23, B8).
		// An unreadable or excluded host is answered as one that is not there, so it names nothing.
		$oAttachmentHost = null;
		if ($bAttachment) {
			$sHostRefusal = null;
			$sHostClass = (string)$oObject->Get('item_class');
			$iHostId = (int)$oObject->Get('item_id');
			if ($sHostClass === '' || $iHostId < 1) {
				$sHostRefusal = 'This attachment is attached to no saved object (a draft upload), so it is not deleted here.';
			} elseif (!MetaModel::IsValidClass($sHostClass) || ExclusionPolicy::ExcludesClass($sHostClass) || !UserRights::IsActionAllowed($sHostClass, UR_ACTION_READ)) {
				$sHostRefusal = 'The object this attachment belongs to was not found.';
			} else {
				$oHostSet = new DBObjectSet(ObjectQuery::ById($sHostClass, $iHostId));
				$oAttachmentHost = $oHostSet->Count() === 0 ? null : $oHostSet->Fetch();
				$oHostSet->Rewind();
				if ($oAttachmentHost === null || ExclusionPolicy::ExcludesClass(get_class($oAttachmentHost))) {
					$oAttachmentHost = null;
					$sHostRefusal = 'The object this attachment belongs to was not found.';
				} elseif (UserRights::IsActionAllowed(get_class($oAttachmentHost), UR_ACTION_MODIFY, $oHostSet) !== UR_ALLOWED_YES) {
					$sHostRefusal = 'Access denied: cannot edit the object this attachment belongs to, so cannot remove its attachments.';
				} elseif (class_exists('AttachmentPlugIn') && !method_exists('AttachmentPlugIn', 'IsReadonlyState')) {
					// The question the console asks before it lets a file go from a frozen object (closed tickets by default) is no
					// longer there to ask. Skipping it would make every frozen object's files removable, so nothing is removed until
					// this extension is updated for the iTop installed (review 2026-11-27, R27-CF-1; ADR 0026, Amendment 2).
					$sHostRefusal = 'Attachments cannot be removed here: this iTop\'s attachments module no longer offers the check that freezes the files of a closed object, which this endpoint asks before removing one. Remove it in the console, or update this extension.';
				} elseif ($oAttachmentHost->IsReadOnly()
					|| (class_exists('AttachmentPlugIn')
						&& \AttachmentPlugIn::IsReadonlyState($oAttachmentHost, $oAttachmentHost->GetState(), \AttachmentPlugIn::ENUM_GUI_BACKOFFICE))) {
					$sHostRefusal = 'The object this attachment belongs to is read-only in its current state, so its attachments cannot be removed.';
				}
			}
			if ($sHostRefusal !== null) {
				throw ToolRefusal::Because($sHostRefusal);
			}
		}

		// Before the plan is computed: an object this account cannot see in its
		// own searches is one it is probably acting on from a stale id.
		WritePlan::RefuseHiddenObsolete($oObject, $sFinalClass, $obsolete_ok, 'delete');

		// CheckToDelete() returns a *boolean* (!FoundStopper()) and fills the
		// plan by reference; the reasons live on the plan itself.
		$oDeletionPlan = new DeletionPlan();
		if (!$oObject->CheckToDelete($oDeletionPlan)) {
			$aIssues = $oDeletionPlan->GetIssues();
			throw ToolRefusal::Because(
				"Object {$class}::{$id} cannot be deleted."
				.(empty($aIssues)
					? ' Some related objects must be deleted or updated explicitly first.'
					: ' Reasons: '.implode(', ', $aIssues))
			);
		}

		// iTop builds the plan with rights off, so what it came back with may
		// reach classes this caller was never granted. Refused rather than
		// filtered, and refused on a dry run as well as on the real call - see
		// DeletionCascade::CheckDeletionRights().
		DeletionCascade::CheckDeletionRights($oDeletionPlan, "{$class}::{$id}", $class, $id, $oAttachmentHost !== null);
		// Before the write: what the deletion removes cannot be read after it. The files that go with it are iTop's
		// attachments module's doing, outside the plan, and are said beside it (review 2026-12-09, R30-1); a deletion
		// that would remove files this channel does not serve is refused as one reaching another excluded class is.
		$aPlanNames = DeletionCascade::PlanNames($oDeletionPlan);
		$aPlanFiles = DeletionCascade::PlanAttachments($oDeletionPlan, "{$class}::{$id}");

		if (!$simulate) {
			// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
			// tool's own source, once the call is known to commit and before it writes.
			$sCapRefusal = WriteCap::RefusalFor(1);
			if ($sCapRefusal !== null) {
				throw ToolRefusal::Because($sCapRefusal);
			}

			// Said before the write: a deletion also updates the objects that
			// pointed at this one, and the reason belongs in their history too.
			ChangeTracking::Explain($comment);

			// What the console does when an attachment is removed: the host hears of it first and its history gets a line.
			$sRemovedFile = '';
			if ($oAttachmentHost !== null) {
				try {
					$sRemovedFile = DeletionCascade::AttachmentRemoving($oAttachmentHost, $oObject);
				} catch (\Throwable $e) {
					// Another extension's listener vetoed the removal, as it can in the console's form. Nothing was deleted.
					throw ToolRefusal::Because(ErrorReport::OpaqueFailure("The attachment {$class}::{$id} was not removed: an extension refused it", $e));
				}
			}
			try {
				$oDeletionPlan = new DeletionPlan();
				$oObject->DBDelete($oDeletionPlan);
				// What was removed, for the audit row: an attachment counts as the object it belonged to (ADR 0019).
				if ($oAttachmentHost !== null) {
					WriteSummary::Note(get_class($oAttachmentHost), $oAttachmentHost->GetKey(), WriteSummary::DETACHED);
					DeletionCascade::AttachmentRemoved($oAttachmentHost, $sRemovedFile);
				} else {
					WriteSummary::NoteDeletion($oDeletionPlan);
					DeletionCascade::NoteAttachmentsRemoved($aPlanFiles);
				}
			} catch (\Throwable $e) {
				// A throw here does not mean the row is still there. DBDelete()
				// removes it and then runs what follows - the objects that
				// pointed at it, the AfterDelete hooks - so the failure can
				// arrive with the deletion already done, exactly as a creation's
				// can arrive with the row already written.
				//
				// Reporting that as a plain failure is what an operator acts on
				// when they are removing something on purpose: they are told the
				// cleanup did not work, and go looking for a record that is not
				// there. So the object is asked for rather than assumed, and a
				// deletion that happened is reported as one with the failure
				// attached - and only ever on positive evidence, since the
				// opposite mistake says a thing is gone when it is not.
				DeletionCascade::NoteAttachmentsRemoved($aPlanFiles); // whatever was removed before it failed
				if (!WriteOutcome::IsGone($class, $id)) {
					throw ToolRefusal::Because(ErrorReport::OpaqueFailure("Failed to delete {$class}::{$id}", $e));
				}
				if ($oAttachmentHost !== null) {
					WriteSummary::Note(get_class($oAttachmentHost), $oAttachmentHost->GetKey(), WriteSummary::DETACHED);
				} else {
					WriteSummary::Note($class, $id, WriteSummary::DELETED);
				}

				$aPlan = DeletionCascade::SerializeDeletionPlan($oDeletionPlan, $class, $id, $aPlanNames, $aPlanFiles);

				return ToolOutput::StructuredWrite(['class' => $class]
					+ WriteOutcome::Identity($class, $id)
					+ [
						'simulated'    => false,
						'valid'        => true,
						'deletionPlan' => $aPlan,
						'warning'      => ErrorReport::OpaqueFailure(
							"The {$class}::{$id} was deleted, but the call failed after the deletion",
							$e
						),
					] + DeletionCascade::UntrustedPlan([$aPlan]));
			}
		}

		$aPlan = DeletionCascade::SerializeDeletionPlan($oDeletionPlan, $class, $id, $aPlanNames, $aPlanFiles);

		if ($simulate) {
			// A rehearsal's reason is on its audit row as a write's is (R29-5).
			ChangeTracking::ExplainRehearsal($comment);
		}

		return ToolOutput::StructuredWrite(['class' => $class]
			+ WriteOutcome::Identity($class, $id)
			+ [
				'simulated'    => $simulate,
				'valid'        => true,
				'deletionPlan' => $aPlan,
			] + DeletionCascade::UntrustedPlan([$aPlan]));
	}

	/**
	 * The other way to retire an object, when deleting it is refused.
	 *
	 * A profile that may not delete is the normal case rather than the
	 * exception - service desks retire tickets and decommission CIs through
	 * the lifecycle, and deletion is reserved for administrators. The refusal
	 * said only that the door was shut, so a caller had to know the datamodel
	 * to find the door that is open, and an agent asked to clean something up
	 * stopped there.
	 *
	 * Only transitions this caller may actually apply: StimuliOn() grades each
	 * one by UR_ACTION_MODIFY on the object and by IsStimulusAllowed(), and
	 * offering a transition that would itself be refused replaces one dead end
	 * with another.
	 *
	 * Guarded and silent when there is nothing to say - a class with no
	 * lifecycle, an object in a state with no way out, a caller who may not
	 * move it either. A refusal must not fail while explaining itself.
	 */
	private static function retirementHint(DBObject $oObject, string $sClass): string
	{
		try {
			$oInstanceSet = null;
			$aStimuli = ObjectGrades::StimuliOn($oObject, $sClass, null, $oInstanceSet);
			if ($aStimuli === null) {
				return '';
			}

			$aAllowed = [];
			foreach ($aStimuli['available'] ?? [] as $aStimulus) {
				if (($aStimulus['allowed'] ?? 'no') !== 'no') {
					$aAllowed[] = (string)$aStimulus['stimulus'];
				}
			}

			if ($aAllowed === []) {
				return '';
			}

			return sprintf(
				' Retiring an object is usually a transition rather than a deletion: from state "%s" you may apply %s'
				.' with core_object_apply_stimulus.',
				(string)($aStimuli['state'] ?? ''),
				implode(', ', $aAllowed)
			);
		} catch (\Throwable $e) {
			return '';
		}
	}
}
