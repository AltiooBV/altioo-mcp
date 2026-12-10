<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Rights\SecretPolicy;
use AttributeCaseLog;
use AttributeLinkedSet;
use AttributeLinkedSetIndirect;
use DBObject;
use DBObjectSet;
use MetaModel;
use ormLinkSet;
use RestUtils;

/**
 * The values inside a list's rows, held to the rules the same values meet on the object a row stands for
 * (doc/adr/0004, Amendment 7; review of 2026-12-10, R39-1).
 *
 * {@see WriteValues::Validated()} asks its rules of the attributes a call names. A link set is one of them, and what its
 * rows hold went to iTop unasked: a work order sent in `workorders_list` took a backdated log entry, any number of
 * mentions, a formula and a lifecycle state, each refused when the work order is created by itself.
 *
 * Two questions, because a caller sends the complete list. What only ever adds (a log entry) or is never written (a
 * secret) is asked of what was sent. The rest is asked of what a row would add or change, so that a list sent back with one more
 * row is not refused for what its other rows already hold.
 *
 * @internal
 * @since 2.2.0
 */
final class RowValues
{
	/**
	 * Why these rows may not be written, whatever is stored, or null when they may. Null for what is no list of rows.
	 *
	 * @param mixed $mSent What the caller sent for the attribute.
	 */
	public static function RefusalForSent(string $sClass, string $sAttCode, mixed $mSent): ?string
	{
		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
		if (!$oAttDef instanceof AttributeLinkedSet || !is_array($mSent)) {
			return null;
		}
		// Arrays at every depth, whatever the caller built the rows with.
		$mRows = json_decode((string)json_encode($mSent), true);
		$sRowClass = $oAttDef->GetLinkedClass();
		// iTop makes no row of an abstract class, and says so.
		if (!is_array($mRows) || MetaModel::IsAbstract($sRowClass)) {
			return null;
		}

		$sToRemote = $oAttDef->IsIndirect() && !$oAttDef->DuplicatesAllowed() ? $oAttDef->GetExtKeyToRemote() : null;
		$oNew = MetaModel::NewObject($sRowClass);
		$aNamed = [];
		foreach ($mRows as $aRow) {
			if (!is_array($aRow)) {
				continue;
			}
			// iTop keeps one link to an object: the dry run showed two, and the write failed or kept the last (R39-4).
			$iRemote = $sToRemote === null || !is_numeric($aRow[$sToRemote] ?? null) ? 0 : (int)$aRow[$sToRemote];
			if ($iRemote !== 0 && isset($aNamed[$iRemote])) {
				return "Attribute '{$sAttCode}' names the object {$iRemote} more than once ('{$sToRemote}'), and it holds one {$sRowClass} per object. Send one row for it.";
			}
			$aNamed[$iRemote] = true;

			foreach ($aRow as $mCode => $mValue) {
				$sCode = (string)$mCode;
				if (!MetaModel::IsValidAttCode($sRowClass, $sCode)) {
					continue;
				}
				$sRefusal = self::RefusalForSent($sRowClass, $sCode, $mValue) ?? SecretPolicy::RefusalFor($sRowClass, $sCode, $mValue);
				// A log as a read gives it is no new entry: iTop refuses it, and the answer says to leave it out.
				if ($sRefusal === null && MetaModel::GetAttributeDef($sRowClass, $sCode) instanceof AttributeCaseLog
					&& !(is_array($mValue) && array_keys($mValue) === ['entries'])) {
					$sRefusal = EditPolicy::RefusalFor($oNew, $sCode, $mValue) ?? MentionPolicy::RefusalFor($sRowClass, $sCode, $mValue);
				}
				if ($sRefusal !== null) {
					return "In '{$sAttCode}' ({$sRowClass}): {$sRefusal}";
				}
			}
		}

		return null;
	}

	/**
	 * Why a set may not be written with these differences, or null when it may: a value a row adds or changes that the object
	 * it stands for would refuse.
	 *
	 * @param array<int|string, DBObject> $aRows The rows added and changed, as DBObjectSetComparator::GetDifferences() answers.
	 */
	public static function RefusalForChanged(AttributeLinkedSet $oAttDef, array $aRows): ?string
	{
		foreach ($aRows as $oRow) {
			$sRowClass = get_class($oRow);
			// What a new row holds without being sent is the datamodel's, not the caller's.
			$oBefore = $oRow->IsNew() ? MetaModel::NewObject($sRowClass) : MetaModel::GetObject($sRowClass, $oRow->GetKey(), true, true);
			foreach (MetaModel::ListAttributeDefs($sRowClass) as $mCode => $oRowAttDef) {
				$sCode = (string)$mCode;
				if ($sCode === $oAttDef->GetExtKeyToMe() || !$oRowAttDef->IsWritable()) {
					continue;
				}
				$mValue = $oRow->Get($sCode);
				if ($oRowAttDef instanceof AttributeLinkedSet) {
					$sRefusal = $mValue instanceof ormLinkSet && $mValue->HasDelta()
						? self::RefusalForChanged($oRowAttDef, array_filter($mValue->ListModifiedLinks(), static fn (DBObject $oLink): bool => $oLink->IsNew() || $oLink->IsModified()))
						: null;
				} elseif ($oRowAttDef instanceof AttributeCaseLog || $oRowAttDef->Equals($mValue, $oBefore->Get($sCode))) {
					continue; // a log's entry is asked as it was sent
				} else {
					$sRefusal = EditPolicy::RefusalFor($oBefore, $sCode, $mValue) ?? FormulaPolicy::RefusalFor($sRowClass, $sCode, $mValue);
				}
				if ($sRefusal !== null) {
					return "In '{$oAttDef->GetCode()}' ({$sRowClass}): {$sRefusal}";
				}
			}
		}

		return null;
	}

	/**
	 * The set these rows make where one is a stored link to an object the account may not read; null where none is, and
	 * RestUtils::MakeValue() makes the set. iTop looks every key up under the account's rights, so a contact of another
	 * organisation, whose id a read serves (doc/adr/0030), could only be left out, which removes it (R39-2).
	 *
	 * Only a row that iTop will take for that stored link, unchanged, is taken back: in a set known by its object, one that
	 * sends what the link holds in each column it sends; in a set that allows duplicates, one that holds what the link holds
	 * in every column. Each stored link stands for one row. Where any other row names such an object, null: MakeValue()
	 * refuses it as it refuses an object that does not exist, so no new link to it is made and none is told apart (R40-1).
	 *
	 * Asked by {@see WriteValues::Validated()} once the rules of a write have passed. The rows keep their order, and one that points at
	 * nothing is left out, as in MakeValue().
	 *
	 * @param mixed $mRows As {@see RestValue::FromDecodedJson()} gives them.
	 */
	public static function WithLinksTakenBack(DBObject $oObject, string $sAttCode, mixed $mRows): ?DBObjectSet
	{
		$oAttDef = MetaModel::GetAttributeDef(get_class($oObject), $sAttCode);
		$aUnreadable = $oAttDef instanceof AttributeLinkedSetIndirect && is_array($mRows) ? self::unreadableTargets($oObject, $oAttDef, $mRows) : [];
		if ($aUnreadable === []) {
			return null;
		}

		$sLinkClass = $oAttDef->GetLinkedClass();
		$sToRemote = $oAttDef->GetExtKeyToRemote();
		$aColumns = self::linkColumns($sLinkClass, $oAttDef);
		$aLinks = [];
		foreach ($mRows as $mRow) {
			$aRow = $mRow instanceof \stdClass ? get_object_vars($mRow) : (array)$mRow;
			$iRemote = (int)($aRow[$sToRemote] ?? 0);
			if (!isset($aUnreadable[$iRemote])) {
				$oLink = RestUtils::MakeObjectFromFields($sLinkClass, $aRow);
				if ((int)$oLink->Get($sToRemote) !== 0) {
					$aLinks[] = $oLink;
				}
				continue;
			}

			unset($aRow[$sToRemote]);
			$oLink = RestUtils::MakeObjectFromFields($sLinkClass, $aRow);
			$oLink->Set($sToRemote, $iRemote);
			$aCompared = $oAttDef->DuplicatesAllowed() ? $aColumns : array_values(array_intersect($aColumns, array_map('strval', array_keys($aRow))));
			$iMatch = null;
			foreach ($aUnreadable[$iRemote] as $iAt => $oStored) {
				if (self::sameIn($oLink, $oStored, $aCompared)) {
					$iMatch = $iAt;
					break;
				}
			}
			if ($iMatch === null) {
				return null;
			}
			unset($aUnreadable[$iRemote][$iMatch]);
			$aLinks[] = $oLink;
		}

		return DBObjectSet::FromArray($sLinkClass, $aLinks);
	}

	/**
	 * The stored links of the set, by the object they point at, for each object these rows name that the account may not read.
	 *
	 * @param array<mixed> $aRows
	 *
	 * @return array<int, array<int, DBObject>>
	 */
	private static function unreadableTargets(DBObject $oObject, AttributeLinkedSetIndirect $oAttDef, array $aRows): array
	{
		$sToRemote = $oAttDef->GetExtKeyToRemote();
		$aNamed = [];
		foreach ($aRows as $mRow) {
			$mRemote = ($mRow instanceof \stdClass ? get_object_vars($mRow) : (array)$mRow)[$sToRemote] ?? null;
			if (is_numeric($mRemote)) {
				$aNamed[(int)$mRemote] = true;
			}
		}
		$oStored = $oObject->Get($oAttDef->GetCode());
		if ($aNamed === [] || !$oStored instanceof ormLinkSet) {
			return [];
		}

		$sTarget = MetaModel::GetAttributeDef($oAttDef->GetLinkedClass(), $sToRemote)->GetTargetClass();
		$aUnreadable = [];
		$oInstanceSet = null;
		$oStored->Rewind();
		while ($oLink = $oStored->Fetch()) {
			$iRemote = (int)$oLink->Get($sToRemote);
			if (isset($aNamed[$iRemote]) && !$oLink->IsNew()
				&& MetaModel::GetObject($sTarget, $iRemote, false) === null
				&& ObjectSerializer::MayReadAttribute($oLink, get_class($oLink), $sToRemote, $oInstanceSet)) {
				$aUnreadable[$iRemote][] = $oLink;
			}
			$oInstanceSet = null;
		}
		$oStored->Rewind();

		return $aUnreadable;
	}

	/**
	 * The columns iTop compares when it matches a row with a stored link: every one but the key to the host.
	 *
	 * @return array<int, string>
	 */
	private static function linkColumns(string $sLinkClass, AttributeLinkedSetIndirect $oAttDef): array
	{
		$aCodes = [];
		foreach (MetaModel::ListAttributeDefs($sLinkClass) as $sCode => $oLinkAttDef) {
			if ($sCode !== $oAttDef->GetExtKeyToMe() && $sCode !== $oAttDef->GetExtKeyToRemote() && $sCode !== 'finalclass'
				&& $oLinkAttDef->IsWritable() && $oLinkAttDef->IsBasedOnDBColumns() && $oLinkAttDef->IsScalar()) {
				$aCodes[] = (string)$sCode;
			}
		}

		return $aCodes;
	}

	/**
	 * Whether two links hold the same in these columns, as iTop's comparison of two sets tells them apart (DBObject::Fingerprint()).
	 *
	 * @param array<int, string> $aCodes
	 */
	private static function sameIn(DBObject $oSent, DBObject $oStored, array $aCodes): bool
	{
		foreach ($aCodes as $sCode) {
			$oCodeDef = MetaModel::GetAttributeDef(get_class($oStored), $sCode);
			if ($oCodeDef->Fingerprint($oSent->Get($sCode)) !== $oCodeDef->Fingerprint($oStored->Get($sCode))) {
				return false;
			}
		}

		return true;
	}
}
