<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\StoredValue;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use AttributeLinkedSet;
use AttributeLinkedSetIndirect;
use DBObject;
use DBObjectSet;
use MetaModel;
use ormLinkSet;

/**
 * The columns of a link set's rows that a read leaves out, kept when the set is written back.
 *
 * A caller sends the complete list, made from the rows they were served. A row leaves out what the link's form hides
 * (doc/adr/0004, Amendment 3), what the operator excluded (doc/adr/0012), what the account may not read and, in portal
 * mode, what the portal's table does not have; iTop builds a new link from what it is sent and copies every column of it onto the stored one, so a column the caller
 * never saw would be emptied without a word. So would one they were shown and did not repeat: `[{"contact_id": 3}]`, the
 * form the hint gives, put "do not notify" back to its default. Where iTop finds the stored link by the object it
 * points at, a column the row does not send is kept too (doc/adr/0004, Amendment 6).
 *
 * @internal
 * @since 2.2.0
 */
final class UnservedColumns
{
	/**
	 * The columns each row sent, by the id of the link MakeValue() made of it, so a later rule can tell a column the row left
	 * out from one it gave a default (R41-2). The link is held with them, so its id is not given to another object. Request
	 * state: RequestScope::Close() calls Forget().
	 *
	 * @var array<int, array{0: DBObject, 1: array<int, string>}>
	 */
	private static array $aSentCodes = [];

	/** Drops what the rows of this request sent. */
	public static function Forget(): void
	{
		self::$aSentCodes = [];
	}

	/**
	 * The columns of a stored link of this list that its caller is shown, the key to the host left out.
	 *
	 * @return array<int, string>
	 */
	public static function Served(DBObject $oObject, AttributeLinkedSet $oAttDef, DBObject $oStored): array
	{
		$aServedRows = ObjectAccess::Current()->ServedRowColumns($oObject, $oAttDef->GetCode());

		return array_values(array_diff(
			self::columns($oStored, $oAttDef),
			self::unservedOn($oStored, $oAttDef, $aServedRows[(int)$oStored->GetKey()] ?? null)
		));
	}

	/**
	 * Gives each row of $oNewSet the stored value of every column that a read of the stored link leaves out, and, for a
	 * link known by its object, of every column the row does not send.
	 *
	 * The stored link is the one to the same object, as iTop finds it; where iTop compares whole rows (a 1-n set, or
	 * one that allows duplicates), it is one that holds the same in every column served.
	 *
	 * A row that sends such a column is refused whatever the value, and before iTop compares the rows: a right value
	 * made the row the stored one and a wrong one made it a new one, which told the two apart (R35-2). Every stored link
	 * is asked, also one an earlier row already stands for, or the same row sent twice would tell it again.
	 *
	 * @param DBObjectSet $oNewSet As RestUtils::MakeValue() made it.
	 * @param mixed       $mSent   What the caller sent: a list of attcode => value rows.
	 *
	 * @return string|null The refusal, or null when the rows are completed.
	 *
	 * @psalm-suppress TypeDoesNotContainType Psalm runs without iTop and cannot see its attribute hierarchy.
	 */
	public static function Keep(DBObject $oObject, string $sAttCode, DBObjectSet $oNewSet, mixed $mSent): ?string
	{
		$oAttDef = MetaModel::GetAttributeDef(get_class($oObject), $sAttCode);
		$oStoredSet = $oObject->Get($sAttCode);
		if (!$oAttDef instanceof AttributeLinkedSet || !$oStoredSet instanceof ormLinkSet) {
			return null;
		}

		$sToRemote = $oAttDef instanceof AttributeLinkedSetIndirect ? $oAttDef->GetExtKeyToRemote() : null;
		self::noteSent($oNewSet, $mSent, $sToRemote === null ? null : (string)$sToRemote);
		$bByRemote = $sToRemote !== null && !$oAttDef->DuplicatesAllowed();

		// The stored links by what finds them, in one group per class and list of columns left out: each row is
		// looked up once per group, not compared with every link (R35-10).
		$aGroups = [];
		$aServedRows = ObjectAccess::Current()->ServedRowColumns($oObject, $sAttCode);
		$oStoredSet->Rewind();
		while ($oLink = $oStoredSet->Fetch()) {
			// A row the caller is not shown is none of theirs: ObjectAccess::KeepHiddenLinks() puts it back.
			if ($oLink->IsNew() || !StoredValue::IsListed($oAttDef, $oLink) || ($aServedRows !== null && !isset($aServedRows[(int)$oLink->GetKey()]))) {
				continue;
			}
			$aUnserved = self::unservedOn($oLink, $oAttDef, $aServedRows[(int)$oLink->GetKey()] ?? null);
			if ($aUnserved === [] && !$bByRemote) {
				continue;
			}
			$sGroup = get_class($oLink).' '.implode(' ', $aUnserved);
			$aGroups[$sGroup] ??= [
				'class'    => get_class($oLink),
				'unserved' => $aUnserved,
				'by'       => $bByRemote ? [(string)$sToRemote] : array_values(array_diff(self::columns($oLink, $oAttDef), $aUnserved)),
				'links'    => [],
			];
			$aGroups[$sGroup]['links'][self::mark($oLink, $aGroups[$sGroup]['by'])][] = $oLink;
		}
		$oStoredSet->Rewind();
		if ($aGroups === []) {
			return null;
		}

		$aSent = [];
		foreach (is_array($mSent) ? array_values($mSent) : [] as $iSent => $mRow) {
			$aRow = $mRow instanceof \stdClass ? get_object_vars($mRow) : (array)$mRow;
			// MakeValue() makes no link of a row that points at nothing.
			if ($sToRemote === null || (int)($aRow[$sToRemote] ?? 0) !== 0) {
				$aSent[] = ['at' => $iSent + 1, 'codes' => array_map('strval', array_keys($aRow))];
			}
		}

		$aUsed = [];
		$oNewSet->Rewind();
		for ($iRow = 0; $oNew = $oNewSet->Fetch(); $iRow++) {
			$oStored = null;
			$aKept = [];
			foreach ($aGroups as $sGroup => $aGroup) {
				if ($aGroup['class'] !== get_class($oNew)) {
					continue;
				}
				$sMark = self::mark($oNew, $aGroup['by']);
				$aLinks = $aGroup['links'][$sMark] ?? [];
				if ($aLinks === []) {
					continue;
				}
				$aNamed = array_intersect($aGroup['unserved'], $aSent[$iRow]['codes'] ?? []);
				if ($aNamed !== []) {
					$oNewSet->Rewind();

					return sprintf(
						"Attribute '%s': row %d sends '%s', which the stored %s it stands for does not show. Leave it out: the list keeps what is stored.",
						$sAttCode,
						$aSent[$iRow]['at'],
						implode("', '", $aNamed),
						$aGroup['class']
					);
				}
				// One stored link for one row; but where iTop finds the link by its object, a repeated row is the same link (R35-6).
				$iUsed = $bByRemote ? 0 : ($aUsed[$sGroup][$sMark] ?? 0);
				if ($oStored === null && isset($aLinks[$iUsed])) {
					$oStored = $aLinks[$iUsed];
					$aKept = $bByRemote && isset($aSent[$iRow])
						? array_diff(self::columns($oStored, $oAttDef), $aSent[$iRow]['codes'], [(string)$sToRemote])
						: $aGroup['unserved'];
					$aUsed[$sGroup][$sMark] = $iUsed + 1;
				}
			}
			foreach ($oStored === null ? [] : $aKept as $sCode) {
				$oNew->Set($sCode, $oStored->Get($sCode));
			}
		}
		$oNewSet->Rewind();

		return null;
	}

	/**
	 * Why a set that allows several links to one object may not be written with these differences, or null when it may.
	 *
	 * iTop knows such a link only by its whole row, so an edited row is a new link and the stored one is deleted, with the
	 * columns the caller was never shown (R35-5). Asked of which columns those are, never of what they hold. Nor may a
	 * stored link give way to one that is empty where it holds something: a device sent as its id alone lost its ports (R39-3).
	 *
	 * @param array<int|string, DBObject> $aAdded   As DBObjectSetComparator::GetDifferences() answers.
	 * @param array<int|string, DBObject> $aRemoved As the same.
	 */
	public static function RefusalToRecreate(DBObject $oObject, AttributeLinkedSet $oAttDef, array $aAdded, array $aRemoved): ?string
	{
		if (!$oAttDef->IsIndirect() || !$oAttDef->DuplicatesAllowed() || $aAdded === [] || $aRemoved === []) {
			return null;
		}

		$sToRemote = $oAttDef->GetExtKeyToRemote();
		$aAgain = [];
		foreach ($aAdded as $oLink) {
			$aAgain[(int)$oLink->Get($sToRemote)][] = $oLink;
		}
		$aServedRows = ObjectAccess::Current()->ServedRowColumns($oObject, $oAttDef->GetCode());
		foreach ($aRemoved as $oLink) {
			$aNew = $aAgain[(int)$oLink->Get($sToRemote)] ?? [];
			if ($aNew === []) {
				continue;
			}
			$sLinkClass = $oAttDef->GetLinkedClass();
			if (self::unservedOn($oLink, $oAttDef, $aServedRows[(int)$oLink->GetKey()] ?? null) !== []) {
				return "Attribute '{$oAttDef->GetCode()}': this list would delete a stored {$sLinkClass} and create another to the same object, "
					.'without the columns this connection does not show. '
					.(PortalMode::Current() !== null
						? 'Send that row back as it was read.'
						: "Send that row back as it was read, and change the {$sLinkClass} itself with core_object_update; core_object_search_by_class finds it.");
			}
			if (array_filter($aNew, static fn (DBObject $oNew): bool => !self::isEmptier($oNew, $oLink, $oAttDef)) === []) {
				return "Attribute '{$oAttDef->GetCode()}': this list would delete a stored {$sLinkClass} and create another to the same object, "
					.'empty in a column the stored one fills. A link is kept only when its whole row matches: send that row back as it was read, '
					.'with every column, and the new one beside it. To empty a column, or to replace the link, '
					.(PortalMode::Current() !== null ? 'use iTop itself.' : "change the {$sLinkClass} with core_object_update.");
			}
		}

		return null;
	}

	/**
	 * Whether $oNew is empty where $oStored holds something: a column its row left out, which the new link holds at its default,
	 * where the stored one holds something else; or a column the row sent with no value in it. A column sent with a value is an
	 * edit, also when that value is the default (R40-2). Where the row is not known, a column is read as left out where it holds
	 * the default (R41-2): only a pack that asks EditPolicy::RefusalForLinkSet() itself, without Keep(), reaches that.
	 *
	 * @psalm-suppress TypeDoesNotContainType Psalm runs without iTop and cannot see its attribute hierarchy.
	 */
	private static function isEmptier(DBObject $oNew, DBObject $oStored, AttributeLinkedSet $oAttDef): bool
	{
		$aSent = self::$aSentCodes[spl_object_id($oNew)][1] ?? null;
		$oBlank = MetaModel::NewObject(get_class($oNew));
		$sToRemote = $oAttDef instanceof AttributeLinkedSetIndirect ? $oAttDef->GetExtKeyToRemote() : null;
		foreach (self::columns($oNew, $oAttDef) as $sCode) {
			if ($sCode === $sToRemote) {
				continue;
			}
			$oCodeDef = MetaModel::GetAttributeDef(get_class($oNew), $sCode);
			$sNew = self::mark($oNew, [$sCode]);
			$sStored = self::mark($oStored, [$sCode]);
			$bLeftOut = $aSent !== null ? !in_array($sCode, $aSent, true) : $sNew === self::mark($oBlank, [$sCode]);
			if ($sNew !== $sStored && ($bLeftOut || (self::isEmpty($oCodeDef, $oNew->Get($sCode)) && !self::isEmpty($oCodeDef, $oStored->Get($sCode))))) {
				return true;
			}
		}

		return false;
	}

	/** @param mixed $mValue */
	private static function isEmpty(\AttributeDefinition $oCodeDef, mixed $mValue): bool
	{
		return $mValue === null || $mValue === '' || $oCodeDef->IsNull($mValue);
	}

	/** Notes the columns each row sent against the link made of it, in the order MakeValue() made them. */
	private static function noteSent(DBObjectSet $oNewSet, mixed $mSent, ?string $sToRemote): void
	{
		$aRows = [];
		foreach (is_array($mSent) ? array_values($mSent) : [] as $mRow) {
			$aRow = $mRow instanceof \stdClass ? get_object_vars($mRow) : (array)$mRow;
			if ($sToRemote === null || (int)($aRow[$sToRemote] ?? 0) !== 0) {
				$aRows[] = array_map('strval', array_keys($aRow));
			}
		}
		$oNewSet->Rewind();
		for ($iRow = 0; $oNew = $oNewSet->Fetch(); $iRow++) {
			if (isset($aRows[$iRow])) {
				self::$aSentCodes[spl_object_id($oNew)] = [$oNew, $aRows[$iRow]];
			}
		}
		$oNewSet->Rewind();
	}

	/**
	 * The columns iTop copies from a row that is sent: every one but the key to the host.
	 *
	 * @return array<int, string>
	 */
	private static function columns(DBObject $oLink, AttributeLinkedSet $oAttDef): array
	{
		$aCodes = [];
		foreach (MetaModel::ListAttributeDefs(get_class($oLink)) as $sCode => $oLinkAttDef) {
			if ($sCode !== $oAttDef->GetExtKeyToMe() && $sCode !== 'finalclass' && $oLinkAttDef->IsWritable()
				&& $oLinkAttDef->IsBasedOnDBColumns() && $oLinkAttDef->IsScalar()) {
				$aCodes[] = (string)$sCode;
			}
		}

		return $aCodes;
	}

	/**
	 * @param array<int, string>|null $aServed The columns the mode's row has, or null when it has every one the rights and the form allow.
	 *
	 * @return array<int, string>
	 */
	private static function unservedOn(DBObject $oLink, AttributeLinkedSet $oAttDef, ?array $aServed): array
	{
		$sClass = get_class($oLink);
		$oInstanceSet = null;
		$aUnserved = [];
		foreach (self::columns($oLink, $oAttDef) as $sCode) {
			if (($aServed !== null && !in_array($sCode, $aServed, true))
				|| ExclusionPolicy::ExcludesAttribute($sClass, $sCode)
				|| !ObjectSerializer::MayReadAttribute($oLink, $sClass, $sCode, $oInstanceSet)) {
				$aUnserved[] = $sCode;
			}
		}

		return $aUnserved;
	}

	/**
	 * What the link holds in these columns, told apart as iTop's own comparison of two sets does (DBObject::Fingerprint()).
	 *
	 * @param array<int, string> $aCodes
	 */
	private static function mark(DBObject $oLink, array $aCodes): string
	{
		$sMark = '';
		foreach ($aCodes as $sCode) {
			$sMark .= chr(0).MetaModel::GetAttributeDef(get_class($oLink), $sCode)->Fingerprint($oLink->Get($sCode));
		}

		return $sMark;
	}
}
