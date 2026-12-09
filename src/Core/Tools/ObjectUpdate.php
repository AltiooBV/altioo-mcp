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
use Altioo\iTop\Extension\MCP\Helper\JsonPayload;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\MentionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use UserRights;
use DBObjectSet;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;

/**
 * Update attributes on an existing iTop object.
 *
 * Only the provided fields are updated; omitted attributes are left untouched.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectUpdate extends AbstractMCPTool implements PortalAware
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
		return 'Update Object';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return self::PORTAL_DESCRIPTION.' '.FilterDate::InstanceHint(false);
		}

		return 'Update attributes of one object; omitted ones are left untouched. '
			.'Only what the console form offers in the current state can be set: the state, and fields it locks, change with core_object_apply_stimulus. '
			.'Read `overridden` as carefully as `changes`: a derived attribute is recomputed, so setting it changes nothing.'
			.' '.FilterDate::InstanceHint(false).MentionPolicy::Hint();
	}

	/** What this tool is to a portal-mode connection, which has no class schema yet. */
	private const PORTAL_DESCRIPTION = 'Change an object as this user\'s portal edit form would let them, such as adding a log entry. '
			.'core_object_get lists, for an object, the fields that may be set now (settable_fields); anything else is refused, and so is a state change, which is core_object_apply_stimulus. '
			.'A case log field takes the text of one new entry, and adds it; earlier entries are never replaced. '
			.'Dry run by default (simulate). Read `overridden` on the answer as carefully as `changes`.';

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Update iTop object',
			readOnlyHint: false,
			destructiveHint: false, // modifies, but not “delete/overwrite world”
			idempotentHint: false, // a case log's add_item adds another entry on every retry (review 2026-11-23, S1)
			openWorldHint: false, // closed CMDB domain
		);
	}

	public function getOutputSchema(): ?array
	{
		return WriteOutcome::OutcomeSchema([
			'after' => WriteOutcome::AfterSchemaProperty(),
			'changes'    => WriteOutcome::ChangesSchemaProperty('Only the attributes this update actually modifies.'),
			'overridden' => WriteOutcome::OverriddenSchemaProperty(),
			'defaulted'  => WriteOutcome::DefaultedSchemaProperty(),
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
					'description' => 'The ID of the object to update.',
					'minimum'     => 1,
				],
				'fields' => [
					'type'                 => JsonPayload::MAP_TYPE,
					'description'          => 'Key/value pairs to update. Keys are attribute codes. Call core_class_schema for the attribute codes of the class, their types and which ones are mandatory.',
					'additionalProperties' => true,
				],
				'simulate' => DryRun::SimulateSchemaProperty('apply the change'),
				'obsolete_ok' => WriteOutcome::ObsoleteOkSchemaProperty('update'),
				'comment'  => ChangeTracking::CommentSchemaProperty('the change is being made'),
			],
			'required' => ['class', 'id', 'fields'],
		];
	}

	/**
	 * @param string $class The class of the object to update, e.g. 'UserRequest'
	 * @param int $id The ID of the object to update, e.g. 123
	 * @param array $fields An array of attribute => value pairs to update
	 * @param bool $simulate When true (default), the change is validated and described but not written
	 * @param bool $obsolete_ok Act on an obsolete object even though this account hides them
	 * @param string|null $comment Why the change is being made, recorded on the audit row
	 * @return array The class and ID of the object, and the attributes the call changes or would change
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown, if access is denied, or if the object is not found.
	 */
	public static function execute(
		string  $class,
		int     $id,
		array   $fields,
		bool    $simulate = DryRun::SIMULATE_BY_DEFAULT,
		?string $comment = null,
		bool    $obsolete_ok = false,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		if ($id < 1) {
			throw ToolRefusal::Because("Invalid ID. Please specify a valid object ID.");
		}
		if (empty($fields)) {
			throw ToolRefusal::Because('No fields provided for update.');
		}

		if (!ExclusionPolicy::Serves($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}
		$sAccessRefusal = AccessGrants::RefusalFor($class, $id, $fields);
		if ($sAccessRefusal !== null) {
			throw ToolRefusal::Because($sAccessRefusal);
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}
		// An attachment is never edited as an object, in the console or here (ADR 0026, Amendment 1).
		if (AttachmentReservation::IsReserved($class)) {
			throw ToolRefusal::Because(AttachmentReservation::Refusal($class));
		}

		if (MetaModel::DBIsReadOnly()) {
			throw ToolRefusal::Because("The database is in read-only mode, cannot update objects.");
		}

		if (MetaModel::IsAbstract($class)) {
			throw ToolRefusal::Because("Class '{$class}' is abstract, cannot update.");
		}

		if (!UserRights::IsActionAllowed($class, UR_ACTION_MODIFY)) {
			throw ToolRefusal::Because("Access denied: cannot modify objects of class '{$class}'.");
		}

		// What this request's mode adds to UserRights: in portal mode, the
		// portal's scopes, forms and lifecycle (doc/adr/0006).
		$oAccess = self::portalRefusal(static fn () => ObjectAccess::Current());

		// Check access rights on the specific object before retrieving it, to avoid information leaks about the existence of the object
		$oSearch = ObjectQuery::ById($class, $id);
		$oSet = new DBObjectSet($oSearch);
		// Based on GetRelated - object search manages read access
		if ($oSet->Count() === 0 || $oAccess->Hides($class, $id)) {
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
			throw ToolRefusal::Because("Object {$class}::{$id} is of class '{$sFinalClass}'. Rerun the update with the correct final class."); // hide that the object exists
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_MODIFY, $oSet)) {
			throw ToolRefusal::Because("Access denied: cannot update objects of class '{$class}'.");
		}
		$sModeRefusal = self::portalRefusal(static fn () => $oAccess->RefusalToChange($oObject) ?? $oAccess->RefusalToSet($oObject, $fields));
		if ($sModeRefusal !== null) {
			throw ToolRefusal::Because($sModeRefusal);
		}

		// A key whose accepted values follow what the operator excluded is not set, whatever the value: asked before any
		// value is looked at, so that a member, a non-member and an id that does not exist are answered alike
		// (doc/adr/0012, Amendment 6).
		$sKeyRefusal = ExclusionPolicy::RefusalToSetKeys($class, array_keys($fields));
		if ($sKeyRefusal !== null) {
			throw ToolRefusal::Because($sKeyRefusal);
		}

		// Get the object
		if ($oObject->IsReadOnly()) {
			throw ToolRefusal::Because("Object {$class}::{$id} is in read-only mode, cannot update object.");
		}

		// Before anything is validated: an object this account cannot see in
		// its own searches is one it is probably acting on from a stale id.
		WritePlan::RefuseHiddenObsolete($oObject, $sFinalClass, $obsolete_ok, 'update');

		// A set holding this object and nothing else, built fresh: $oSet has
		// been Fetch()ed above and its cursor is spent, and the rights addon is
		// free to iterate whatever it is handed.
		$oInstanceSet = DBObjectSet::FromObject($oObject);

		// Validate fields before applying any changes. Every rule a value has
		// to pass is in one place, shared with the stimulus and the portal.
		[$aValidatedValues, $aIssues] = WriteValues::Validated($oObject, $class, $fields, $oInstanceSet);
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to update due to fields : ".implode(', ', $aIssues));
		}

		// Before anything is Set(): what the form makes mandatory among the fields sent, and holds a value now.
		$aHeld = self::portalRefusal(static fn () => EditPolicy::MandatoryHeld($oObject, $oAccess->MandatoryOn($oObject, array_keys($aValidatedValues))));

		// Most validations passed, apply the changes
		foreach ($aValidatedValues as $sAttCode => $realValue) {
			try {
				$oObject->Set($sAttCode, $realValue);
			} catch (\Throwable $e) {
				$aIssues[$sAttCode] = ErrorReport::RejectedValue("Failed to set attribute '{$sAttCode}'", $e);
			}
		}
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to update due to setting fields : ".implode(', ', $aIssues));
		}

		// Once everything is Set(), because a datamodel filter reads the
		// object and this call may have moved what it reads. See EditPolicy.
		$aIssues = EditPolicy::RefusalsForExternalKeys($oObject, array_keys($aValidatedValues))
			+ $oAccess->RefusalsForReach($oObject, array_keys($aValidatedValues));
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to update due to fields : ".implode(', ', $aIssues).AllowedValues::ChoicesFor($oAccess, $oObject, array_keys($aIssues)));
		}

		// Before the check, because the check is what moves them: CheckToWrite()
		// runs DoComputeValues(), and a class that derives an attribute from
		// others overwrites whatever was just Set() into it. This is the last
		// moment the object holds what the caller asked for.
		$aRequested = WritePlan::Requested($oObject, $class, array_keys($aValidatedValues));

		// iTop's own pre-write check, run before anything is written rather
		// than discovered by DBUpdate() throwing from inside the ORM.
		DryRun::Check($oObject, "{$class}::{$id}", static fn (): string => AllowedValues::ChoicesFor($oAccess, $oObject, AllowedValues::EmptyKeys($oAccess, $oObject)));

		// iTop's check lets a field its state makes mandatory be emptied; the form does not.
		$sEmptied = EditPolicy::RefusalForEmptied($oObject, $aHeld);
		if ($sEmptied !== null) {
			throw ToolRefusal::Because($sEmptied.AllowedValues::ChoicesFor($oAccess, $oObject, AllowedValues::EmptyKeys($oAccess, $oObject)));
		}

		// What the check threw away, and - for those attributes only - whether
		// what the caller sent was even a legal value. DoCheckToWrite() never
		// asked, because by the time it looked the value was gone.
		$aOverridden = WritePlan::Overridden($oObject, $class, $aRequested);
		WritePlan::CheckRequested($oObject, $aRequested, $aOverridden, "{$class}::{$id}");

		// After the check and before the write: this is the only point where
		// the pending values are still pending, and it is what tells the user
		// that "set status to closed" also cleared three other attributes.
		$aChanges = WriteOutcome::Changes($oObject, $class);

		// The portal shows what its view form shows; a write that fills in
		// more reports no more than a read would (doc/adr/0005).
		$aChanges = self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aChanges, array_keys($aValidatedValues)));

		if ($simulate) {
			// A rehearsal's reason is on its audit row as a write's is: the row is what lists it (R29-5).
			ChangeTracking::ExplainRehearsal($comment);
			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, $id)
				+ [
					'simulated'  => true,
					'valid'      => true,
					'after'        => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate),
					'changes'    => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden' => WriteOutcome::Map($aOverridden),
					'defaulted'  => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
				]
				+ WriteOutcome::LinksKept($class, array_keys($aValidatedValues)));
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		// The object and the link rows the call would add, change or remove: a link row is an object the cap counts (ADR 0019).
		$sCapRefusal = WriteCap::RefusalFor(1 + WriteCap::LinkRowsOf($oObject, array_keys($aValidatedValues)));
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		// What is on disk before the write, to say afterwards what the write changed (review 2026-11-23, B4).
		$aBefore = WriteOutcome::Snapshot($oObject);

		// Said before the write, because the change record is built by the
		// write itself and reads what was last said.
		ChangeTracking::Explain($comment);

		// What is about to be written, for the audit row, whether or not iTop keeps a history of it (ADR 0019).
		$aPending = array_keys($oObject->ListChanges());

		try {
			$oObject->DBUpdate();

			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, $id)
				+ [
					'simulated'  => false,
					'valid'      => true,
					'after'        => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate, WriteOutcome::AlsoRead($oObject, $aBefore, $aChanges, fn (array $aShown): array => self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aShown, array_keys($aValidatedValues))))),
					'changes'    => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden' => WriteOutcome::Map($aOverridden),
					'defaulted'  => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
				]
				+ WriteOutcome::LinksKept($class, array_keys($aValidatedValues)));
		} catch (\Throwable $e) {
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure("Failed to update {$class}::{$id}", $e));
		} finally {
			// iTop clears the pending values once the row is written, so a failure after that is still said.
			if ($oObject->ListChanges() === []) {
				WriteSummary::NoteUpdate($class, $id, $aPending);
			}
		}
	}
}
