<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Api\AbstractBulkTool;
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\JsonPayload;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\MentionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use DBObject;
use DBObjectSet;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;

/**
 * Set the same attributes on a list of objects.
 *
 * The bulk case that comes up constantly - reassign these twelve tickets,
 * retire these thirty servers - and the one a model otherwise does by calling
 * core_object_update twelve times.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectBulkUpdate extends AbstractBulkTool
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
		return 'Update Objects in Bulk';
	}

	public function getDescription(): ?string
	{
		return 'Set the same attributes on several objects of one class. '
			.'Only what the console form offers in the current state can be set: the state, and fields it locks, change with core_object_apply_stimulus. '
			.'Each object is checked on its own, so a call can partly succeed.'
			.' '.FilterDate::InstanceHint(false).MentionPolicy::Hint();
	}

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Update iTop objects in bulk',
			readOnlyHint: false,
			destructiveHint: false, // modifies, does not destroy
			idempotentHint: false, // the same scalar values land the same way twice, but a case log's add_item adds another entry on every retry (review 2026-11-23, S1)
			openWorldHint: false,
		);
	}

	public function getOutputSchema(): ?array
	{
		return self::reportSchema([
			'changes'    => [
				'type'                 => 'object',
				'additionalProperties' => true,
				'description'          => 'Attribute code => the value this write set, or would set.',
			],
			'overridden' => WriteOutcome::OverriddenSchemaProperty(),
		]);
	}

	public function getInputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => self::targetSchemaProperties('apply the change') + [
				'fields' => [
					'type'                 => JsonPayload::MAP_TYPE,
					'description'          => 'Key/value pairs applied to every listed object. Keys are attribute codes. Call core_class_schema for the attribute codes of the class, their types and which ones are mandatory.',
					'additionalProperties' => true,
				],
				'obsolete_ok' => WriteOutcome::ObsoleteOkBriefSchemaProperty('modify'),
			],
			'required' => ['class', 'ids', 'fields'],
		];
	}

	/**
	 * @param string             $class    The class every listed object belongs to
	 * @param array<int, mixed>  $ids      Ids of the objects to update
	 * @param array<string, mixed> $fields  Attribute values applied to all of them
	 * @param bool               $simulate When true (default), nothing is written
	 * @param string|null        $comment  Why the batch is being applied, recorded on the audit row
	 * @param bool               $obsolete_ok Act on obsolete objects even though this account hides them: otherwise their rows fail, as core_object_update refuses
	 *
	 * @return mixed A per-object report
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When the class, the ids or the bulk right rule out the whole call.
	 */
	public static function execute(
		string  $class,
		array   $ids,
		array   $fields,
		bool    $simulate = true,
		?string $comment = null,
		bool    $obsolete_ok = false,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		if (empty($fields)) {
			throw ToolRefusal::Because('No fields provided for update.');
		}

		$aIds = self::checkIds($ids);
		self::checkBulkAllowed($class, UR_ACTION_BULK_MODIFY, UR_ACTION_MODIFY, 'modify');
		// An attachment is never edited as an object, in the console or here (ADR 0026, Amendment 1).
		if (AttachmentReservation::IsReserved($class)) {
			throw ToolRefusal::Because(AttachmentReservation::Refusal($class));
		}

		// The class-level gate, before a single object is read: an attribute
		// this caller may not write on the class is refused for the whole call
		// rather than a hundred times over.
		self::checkAttributesWritable($class, $fields);

		// A key whose accepted values follow what the operator excluded is not set, whatever the value and whatever the
		// object, so the whole call is refused (doc/adr/0012, Amendment 6).
		$sKeyRefusal = ExclusionPolicy::RefusalToSetKeys($class, array_keys($fields));
		if ($sKeyRefusal !== null) {
			throw ToolRefusal::Because($sKeyRefusal);
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		// Each object, the link-set entries the call sends for each, and the rows those link sets hold now, which the call can
		// remove (`"contacts_list": []` sends none and removes them all; one counting query per link set, no object loaded): an upper
		// bound, since an entry an object already holds is counted twice (ADR 0019: objects, not calls).
		$iLinkEntries = WriteCap::LinkEntriesIn($class, $fields);
		$iHeldRows = $simulate ? 0 : WriteCap::LinkRowsHeldBy($class, $aIds, $fields);
		$bNamesLinkSet = $iLinkEntries > 0 || $iHeldRows > 0;
		$sCapRefusal = $simulate ? null : WriteCap::RefusalFor(count($aIds) * (1 + $iLinkEntries) + $iHeldRows, $bNamesLinkSet);
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		// Once for the batch, before the loop: forty objects changed by one
		// call are one decision, and they share the one change record.
		ChangeTracking::Explain($comment);

		$aOutcomes = [];
		foreach ($aIds as $iRow => $iId) {
			$mObject = self::objectFor($class, $iId, UR_ACTION_MODIFY, 'modify');
			if (!$mObject instanceof DBObject) {
				$aOutcomes[] = self::outcome($iId, $iRow, false, $mObject);
				continue;
			}

			// An object this account cannot see in its own searches is probably being acted on from a stale id, as
			// core_object_update says: this row fails, the others go on (review 2026-11-23, S3).
			$sObsoleteRefusal = WritePlan::HiddenObsoleteRefusal($mObject, $class, $obsolete_ok, 'modify', true);
			if ($sObsoleteRefusal !== null) {
				$aOutcomes[] = self::outcome($iId, $iRow, false, $sObsoleteRefusal);
				continue;
			}

			// Per row, because checkBulkAllowed() saw only the class: whether a
			// row is the caller's own access is a property of the row.
			$sAccessRefusal = AccessGrants::RefusalFor($class, $iId, $fields);
			if ($sAccessRefusal !== null) {
				$aOutcomes[] = self::outcome($iId, $iRow, false, $sAccessRefusal);
				continue;
			}

			// Per object: the attribute rights of a User are not the attribute
			// rights of another User, and the class-level gate above cannot
			// tell them apart. The object goes in as a set of one, which is how
			// iTop is asked about one object.
			[$aValues, $aIssues] = self::validatedValues($class, $fields, DBObjectSet::FromObject($mObject));
			if (!empty($aIssues)) {
				$aOutcomes[] = self::outcome($iId, $iRow, false, implode(' ', $aIssues));
				continue;
			}

			try {
				// Before anything is Set(): what the form makes mandatory among the fields sent, and holds a value now.
				$aHeld = EditPolicy::MandatoryHeld($mObject, ObjectAccess::Current()->MandatoryOn($mObject, array_keys($aValues)));

				foreach ($aValues as $sAttCode => $value) {
					$mObject->Set($sAttCode, $value);
				}

				// Once everything is Set(), because a datamodel filter reads the
				// object and this row may have moved what it reads. See EditPolicy.
				$aBadKeys = EditPolicy::RefusalsForExternalKeys($mObject, array_keys($aValues));
				if (!empty($aBadKeys)) {
					throw ToolRefusal::Because(implode(' ', $aBadKeys).AllowedValues::ChoicesFor(ObjectAccess::Current(), $mObject, array_keys($aBadKeys)));
				}

				// Before the check, because the check is what moves them:
				// CheckToWrite() runs DoComputeValues(), and a class that
				// derives an attribute from others overwrites whatever was
				// just Set() into it. Per object, because a value can survive
				// on one row and be recomputed away on the next.
				$aRequested = WritePlan::Requested($mObject, $class, array_keys($aValues));

				// Per object, and before the write: the same values can be
				// valid on one object and not on the next - a state that
				// forbids the transition, a DoCheckToWrite() that reads other
				// attributes - and without this the answer arrives as an
				// exception from the ORM half way through the batch.
				DryRun::Check($mObject, "{$class}::{$iId}", static fn (): string => AllowedValues::ChoicesFor(ObjectAccess::Current(), $mObject, AllowedValues::EmptyKeys(ObjectAccess::Current(), $mObject)));
				$sEmptied = EditPolicy::RefusalForEmptied($mObject, $aHeld);
				if ($sEmptied !== null) {
					throw ToolRefusal::Because($sEmptied.AllowedValues::ChoicesFor(ObjectAccess::Current(), $mObject, AllowedValues::EmptyKeys(ObjectAccess::Current(), $mObject)));
				}

				$aOverridden = WritePlan::Overridden($mObject, $class, $aRequested);
				WritePlan::CheckRequested($mObject, $aRequested, $aOverridden, "{$class}::{$iId}");

				$aOutcome = self::outcome($iId, $iRow, true, $simulate ? 'Would be updated.' : 'Updated.');
				$aOutcome['changes']    = WriteOutcome::Map(WriteOutcome::Changes($mObject, $class));
				$aOutcome['overridden'] = WriteOutcome::Map($aOverridden);

				if (!$simulate) {
					// What is about to be written, for the audit row, whether or not iTop keeps a history of it (ADR 0019).
					$aPending = array_keys($mObject->ListChanges());
					try {
						$mObject->DBUpdate();
					} finally {
						// iTop clears the pending values once the row is written, so a failure after that is still said.
						if ($mObject->ListChanges() === []) {
							WriteSummary::NoteUpdate($class, $iId, $aPending);
						}
					}
				}

				$aOutcomes[] = $aOutcome;
			} catch (ToolCallException $e) {
				// One object that cannot take the change does not cancel the
				// other thirty-nine; it is reported as its own failure.
				$aOutcomes[] = self::outcome($iId, $iRow, false, $e->getMessage());
			} catch (\Throwable $e) {
				$aOutcomes[] = self::outcome($iId, $iRow, false, ErrorReport::OpaqueFailure("{$class}::{$iId} could not be updated", $e));
			}
		}

		// An entry that failed before anything was set still reports changes,
		// empty: the schema promises it on every entry.
		return ToolOutput::StructuredWrite(self::report($class, $simulate, $aOutcomes, ['changes' => WriteOutcome::Map([]), 'overridden' => WriteOutcome::Map([])]));
	}
}
