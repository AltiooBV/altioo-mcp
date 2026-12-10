<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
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
 * (doc/adr/0004, Amendment 3), what the operator excluded (doc/adr/0012) and what the account may not read; iTop
 * builds a new link from what it is sent and copies every column of it onto the stored one, so a column the caller
 * never saw would be emptied without a word.
 *
 * @internal
 * @since 2.2.0
 */
final class UnservedColumns
{
	/**
	 * Gives each row of $oNewSet the stored value of every column that a read leaves out and the caller did not send.
	 *
	 * The stored link is the one to the same object, as iTop finds it; where iTop compares whole rows (a 1-n set, or
	 * one that allows duplicates), it is one that holds the same in every column served.
	 *
	 * @param DBObjectSet $oNewSet As RestUtils::MakeValue() made it.
	 * @param mixed       $mSent   What the caller sent: a list of attcode => value rows.
	 *
	 * @psalm-suppress TypeDoesNotContainType Psalm runs without iTop and cannot see its attribute hierarchy.
	 */
	public static function Keep(DBObject $oObject, string $sAttCode, DBObjectSet $oNewSet, mixed $mSent): void
	{
		$oAttDef = MetaModel::GetAttributeDef(get_class($oObject), $sAttCode);
		$oStoredSet = $oObject->Get($sAttCode);
		if (!$oAttDef instanceof AttributeLinkedSet || !$oStoredSet instanceof ormLinkSet) {
			return;
		}

		$aStored = [];
		$oStoredSet->Rewind();
		while ($oLink = $oStoredSet->Fetch()) {
			$aUnserved = self::unservedOn($oLink, $oAttDef);
			if ($aUnserved !== []) {
				$aStored[] = ['link' => $oLink, 'unserved' => $aUnserved];
			}
		}
		$oStoredSet->Rewind();
		if ($aStored === []) {
			return;
		}

		$sToRemote = $oAttDef instanceof AttributeLinkedSetIndirect ? $oAttDef->GetExtKeyToRemote() : null;
		$aSent = array_values(array_filter(is_array($mSent) ? $mSent : [], 'is_array'));
		if ($sToRemote !== null) {
			// MakeValue() makes no link of a row that points at nothing.
			$aSent = array_values(array_filter($aSent, static fn (array $aRow): bool => !empty($aRow[$sToRemote])));
		}
		$bByRemote = $sToRemote !== null && !$oAttDef->DuplicatesAllowed();

		$oNewSet->Rewind();
		for ($iRow = 0; $oNew = $oNewSet->Fetch(); $iRow++) {
			foreach ($aStored as $iStored => ['link' => $oLink, 'unserved' => $aUnserved]) {
				if (get_class($oLink) !== get_class($oNew)) {
					continue;
				}
				$bSame = $bByRemote
					? (int)$oLink->Get((string)$sToRemote) === (int)$oNew->Get((string)$sToRemote)
					: self::holdTheSame($oLink, $oNew, array_diff(self::columns($oLink, $oAttDef), $aUnserved));
				if (!$bSame) {
					continue;
				}
				foreach (array_diff($aUnserved, array_keys($aSent[$iRow] ?? [])) as $sCode) {
					$oNew->Set($sCode, $oLink->Get($sCode));
				}
				unset($aStored[$iStored]);
				break;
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

	/** @return array<int, string> */
	private static function unservedOn(DBObject $oLink, AttributeLinkedSet $oAttDef): array
	{
		$sClass = get_class($oLink);
		$oInstanceSet = null;
		$aUnserved = [];
		foreach (self::columns($oLink, $oAttDef) as $sCode) {
			if (ExclusionPolicy::ExcludesAttribute($sClass, $sCode) || !ObjectSerializer::MayReadAttribute($oLink, $sClass, $sCode, $oInstanceSet)) {
				$aUnserved[] = $sCode;
			}
		}

		return $aUnserved;
	}

	/** @param array<int, string> $aCodes */
	private static function holdTheSame(DBObject $oLink, DBObject $oNew, array $aCodes): bool
	{
		foreach ($aCodes as $sCode) {
			if (!MetaModel::GetAttributeDef(get_class($oLink), $sCode)->Equals($oLink->Get($sCode), $oNew->Get($sCode))) {
				return false;
			}
		}

		return true;
	}
}
