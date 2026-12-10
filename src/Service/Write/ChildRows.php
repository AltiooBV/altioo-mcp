<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Read\AttachOnlySet;
use AttributeLinkedSet;
use DBObject;
use MetaModel;
use RestUtils;
use Throwable;

/**
 * The rows of a link set as a caller sends them: which would replace a stored object by a copy of it, and which column
 * of a row iTop does not take (doc/adr/0004, Amendment 4).
 *
 * A row has no id. In a 1-n set the rows are objects of their own (a child request, a work order, a network
 * interface), and iTop knows a stored one only by a row that matches it in every column. A row that was edited, or
 * that holds a column nobody can send (a running stopwatch, a case log), is a new object to it: the stored one is
 * detached or deleted, and a copy without its log, timers and history takes its place.
 *
 * @internal
 * @since 2.2.0
 */
final class ChildRows
{
	/**
	 * Why a 1-n set may not be written with these differences, or null when it may.
	 *
	 * An n-n set is not asked: its rows are links, found again by the object they point at.
	 *
	 * @param array<int|string, DBObject> $aAdded   As DBObjectSetComparator::GetDifferences() answers.
	 * @param array<int|string, DBObject> $aRemoved As the same.
	 */
	public static function RefusalToReplace(AttributeLinkedSet $oAttDef, array $aAdded, array $aRemoved): ?string
	{
		$aCreated = array_filter($aAdded, static fn (DBObject $oLinked): bool => $oLinked->IsNew());
		if ($oAttDef->IsIndirect() || $aCreated === []) {
			return null;
		}

		$sAttCode = $oAttDef->GetCode();
		$sLinkedClass = $oAttDef->GetLinkedClass();
		if (AttachOnlySet::Is($oAttDef)) {
			return "Attribute '{$sAttCode}' attaches and detaches existing {$sLinkedClass} objects and creates none, and a row sent here would be a new one. "
				.AttachOnlySet::HowToAttach($oAttDef);
		}
		if ($aRemoved === []) {
			return null;
		}

		return "Attribute '{$sAttCode}': this list would remove a stored {$sLinkedClass} and create another in its place, without its history. "
			."A row stands for a stored object only when it matches it in every column, so one that was edited, or that leaves out a column, is a new object. "
			."Change a {$sLinkedClass} with core_object_update on it".(PortalMode::Current() !== null
				? ' and add one with core_object_create.' // the portal deletes nothing (R35-7)
				: ', add one with core_object_create, and remove one with core_object_delete.');
	}

	/**
	 * What to say after iTop refused a set's rows: the columns it does not take, all of them at once, or that the set
	 * is not written by rows. Empty when there is nothing to add.
	 *
	 * Only names the caller sent are said, never iTop's own words, which can carry SQL. A row that names an
	 * excluded column does not come here: ExternalKeyPolicy refuses it first, as an unknown one.
	 *
	 * @param mixed $mSent What the caller sent for the attribute.
	 */
	public static function HintForRefusedRows(string $sClass, string $sAttCode, mixed $mSent): string
	{
		try {
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			/** @psalm-suppress TypeDoesNotContainType Psalm runs without iTop and cannot see its attribute hierarchy. */
			if (!$oAttDef instanceof AttributeLinkedSet || !is_array($mSent)) {
				return '';
			}
			if (AttachOnlySet::Is($oAttDef)) {
				return ' '.AttachOnlySet::HowToAttach($oAttDef);
			}
			$sLinkedClass = $oAttDef->GetLinkedClass();
			// An abstract class refuses every row, whatever its columns.
			if (MetaModel::IsAbstract($sLinkedClass)) {
				return '';
			}

			foreach (array_values((array)RestValue::FromDecodedJson($mSent)) as $iRow => $mRow) {
				$aRow = is_object($mRow) ? get_object_vars($mRow) : [];
				if (self::isTaken($sLinkedClass, $aRow)) {
					continue;
				}
				$aRefused = array_filter(
					array_map('strval', array_keys($aRow)),
					static fn (string $sCode): bool => !self::isTaken($sLinkedClass, [$sCode => $aRow[$sCode]])
				);

				return $aRefused === [] ? '' : sprintf(
					" In row %d of the list, iTop does not take '%s': correct it or leave it out.",
					$iRow + 1,
					implode("', '", $aRefused)
				);
			}
		} catch (Throwable $e) {
			// A hint must not become the refusal.
		}

		return '';
	}

	/** @param array<array-key, mixed> $aRow */
	private static function isTaken(string $sLinkedClass, array $aRow): bool
	{
		try {
			RestUtils::MakeObjectFromFields($sLinkedClass, $aRow);

			return true;
		} catch (Throwable $e) {
			return false;
		}
	}
}
