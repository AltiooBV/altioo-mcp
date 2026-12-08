<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Audit;

use Altioo\iTop\Extension\MCP\Helper\ObjectId;
use DeletionPlan;

/**
 * What a write tool committed, said by the tool, beside what iTop recorded (ADR 0019, Amendment 1).
 *
 * An audit row's `written_objects` and `changed_objects` come from the change iTop records (`CMDBChangeOp`). iTop keeps
 * none of that for a class below `CMDBObject` (`Attachment`, `KeyValueStore`, `InlineImage`, a user's preferences and
 * dashboards, among others), nor for an attribute it is told not to track, so a write of one left a row saying nothing
 * had changed: the write cap added it up as nothing and `core_my_activity` showed nothing (review 2026-11-27, R27-HA-2).
 *
 * Each write tool says here what it committed, once it has, and the controller adds the objects the change log does not
 * name. What a tool says only ever adds: what iTop recorded is counted whether or not a tool said anything. A dry run
 * says nothing.
 *
 * Static for the request, as {@see ReadSummary} is, and forgotten once the row is written.
 *
 * @api
 * @since 2.2.0
 */
final class WriteSummary
{
	/** @since 2.2.0 */
	public const CREATED = ChangeSummary::VERB_CREATED;

	/** @since 2.2.0 */
	public const UPDATED = ChangeSummary::VERB_UPDATED;

	/** @since 2.2.0 */
	public const DELETED = ChangeSummary::VERB_DELETED;

	/** A file added to the object named, which is the one counted and listed, as in iTop's history. @since 2.2.0 */
	public const ATTACHED = ChangeSummary::VERB_ATTACHED;

	/** A file removed from the object named. @since 2.2.0 */
	public const DETACHED = ChangeSummary::VERB_DETACHED;

	/** @var array<int, array{class: string, key: int, verb: string, attcode: string|null}> In the order written. */
	private static array $aWritten = [];

	/**
	 * Records that the call wrote an object. A key below 1 is an object that was never stored, and is not recorded.
	 *
	 * @param int|string|null $mId  The id as iTop reports it.
	 * @param string          $sVerb One of the constants of this class.
	 *
	 * @since 2.2.0
	 */
	public static function Note(string $sClass, int|string|null $mId, string $sVerb): void
	{
		self::add($sClass, $mId, $sVerb, null);
	}

	/**
	 * Records an update, with the attributes that were pending when it was written. With none pending nothing was
	 * written, and nothing is recorded.
	 *
	 * @param int|string|null         $mId       The id as iTop reports it.
	 * @param array<array-key, mixed> $aAttCodes The attribute codes `ListChanges()` named before the write.
	 *
	 * @since 2.2.0
	 */
	public static function NoteUpdate(string $sClass, int|string|null $mId, array $aAttCodes): void
	{
		foreach ($aAttCodes as $mAttCode) {
			self::add($sClass, $mId, self::UPDATED, (string)$mAttCode);
		}
	}

	/**
	 * Records every object a deletion removed: the one asked for and what its cascade took with it, read from the plan
	 * the deletion filled.
	 *
	 * @since 2.2.0
	 */
	public static function NoteDeletion(DeletionPlan $oPlan): void
	{
		foreach ($oPlan->ListDeletes() as $sClass => $aDeletes) {
			foreach (array_keys($aDeletes) as $mId) {
				self::add((string)$sClass, $mId, self::DELETED, null);
			}
		}
	}

	/**
	 * Says that this tool, though it is graded as a write, writes no iTop object: a preference of its own, a setting kept
	 * outside the datamodel. It records nothing and counts nothing; it is what `Testing\ElementContract` accepts in place of
	 * {@see Note()}, {@see NoteUpdate()} or {@see NoteDeletion()} (ADR 0019, Amendment 2). A tool that writes an object says what it
	 * wrote instead; this is the author's word that it wrote none, which nothing checks.
	 *
	 * @since 2.2.0
	 */
	public static function NoteNothing(): void
	{
		// Nothing to record: the call is the statement.
	}

	/**
	 * What was recorded, as {@see ChangeSummary::Compose()} takes operations.
	 *
	 * @return array<int, array{class: string, key: int, verb: string, attcode: string|null}>
	 *
	 * @internal Read by the controller for the audit row.
	 */
	public static function Operations(): array
	{
		return self::$aWritten;
	}

	/**
	 * For tests, and for a runner that serves more than one request. @since 2.2.0
	 *
	 * @internal Request state, set and cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Forget(): void
	{
		self::$aWritten = [];
	}

	private static function add(string $sClass, int|string|null $mId, string $sVerb, ?string $sAttCode): void
	{
		$iId = ObjectId::Normalise($mId);
		if ($sClass === '' || $iId === null) {
			return;
		}
		self::$aWritten[] = ['class' => $sClass, 'key' => $iId, 'verb' => $sVerb, 'attcode' => $sAttCode];
	}
}
