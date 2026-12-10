<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use DBObject;
use DBObjectSet;
use DBSearch;
use Expression;

/**
 * One page of a search where a hidden value neither matches nor orders (doc/adr/0004, Amendment 3).
 *
 * {@see FormHiding::Guard()} has already rewritten the conditions for the lifecycle. What is left is done here: a sort on
 * a field some state hides puts the objects that hide it last, in id order, as if they held no value; and for a class whose
 * PHP decides what it hides, each object the conditions matched is asked, and one that hides a field a condition read is
 * dropped, up to {@see FormHiding::MostChecked()} objects per call.
 *
 * @api
 * @since 2.2.0
 */
final class ShownSet
{
	/**
	 * @param array<string, bool>                                                            $aOrderBy As DBObjectSet takes it.
	 * @param array{php: array<string, array<int, string>>, nested: bool, too_many?: string} $aGuarded What FormHiding::Guard() returned for this search.
	 * @param (\Closure(DBObject): bool)|null                                                 $fKeep    A further question for each object of such a class.
	 *
	 * @return array{objects: array<int, DBObject>, total: int, refusal: string|null}
	 */
	public static function Page(DBSearch|\DBObjectSearch $oSearch, array $aOrderBy, int $iLimit, int $iOffset, array $aGuarded, ?\Closure $fKeep = null): array
	{
		if ($aGuarded['nested']) {
			return self::refused(FormHiding::NestedRefusal());
		}
		if (isset($aGuarded['too_many'])) {
			return self::refused(FormHiding::TooMany($aGuarded['too_many']));
		}

		$sClass = $oSearch->GetClass();
		$aSorted = array_values(array_filter(array_map('strval', array_keys($aOrderBy)), static fn (string $sCode): bool => $sCode !== 'id'));

		if ($aGuarded['php'] !== [] || $fKeep !== null || (FormHiding::DecidedInPhp($sClass) && $aSorted !== [])) {
			return self::objectByObject($oSearch, $aOrderBy, $iLimit, $iOffset, $aGuarded['php'], $aSorted, $fKeep);
		}

		$aHideable = array_values(array_filter($aSorted, static fn (string $sCode): bool => FormHiding::MayBeHiddenByState($sClass, $sCode)));
		if ($aHideable === []) {
			$oSet = new DBObjectSet($oSearch, $aOrderBy, [], null, $iLimit, $iOffset);

			return ['objects' => self::fetched($oSet), 'total' => $oSet->Count(), 'refusal' => null];
		}

		// Those that show every sorted field, in order; then those that hide one, by id.
		$sAlias = $oSearch->GetClassAlias();
		$oShown = $oSearch->DeepClone();
		$aHidden = [];
		foreach ($aHideable as $sCode) {
			$sShown = FormHiding::StateCondition($sClass, $sAlias, $sCode);
			if ($sShown !== null) {
				$oShown->AddConditionExpression(Expression::FromOQL($sShown));
			}
			$aHidden[] = FormHiding::StateCondition($sClass, $sAlias, $sCode, false) ?? "`{$sAlias}`.`id` > 0";
		}
		$oHidden = $oSearch->DeepClone();
		$oHidden->AddConditionExpression(Expression::FromOQL('('.implode(' OR ', $aHidden).')'));
		$aHiddenOrder = array_diff_key($aOrderBy, array_flip($aHideable)) + ['id' => true];

		$oFirst = new DBObjectSet($oShown, $aOrderBy, [], null, $iLimit, $iOffset);
		$iFirst = $oFirst->Count();
		$oLast = new DBObjectSet($oHidden, $aHiddenOrder, [], null, $iLimit, max(0, $iOffset - $iFirst));
		$iLast = $oLast->Count();

		$aObjects = $iOffset < $iFirst ? self::fetched($oFirst) : [];
		if (count($aObjects) < $iLimit) {
			$oLast->SetLimit($iLimit - count($aObjects), max(0, $iOffset - $iFirst));
			$aObjects = array_merge($aObjects, self::fetched($oLast));
		}

		return ['objects' => $aObjects, 'total' => $iFirst + $iLast, 'refusal' => null];
	}

	/**
	 * Every object the search matched that shows each field a condition read, asked one by one, for an answer made of
	 * them all (a count by group on a class whose PHP decides what it hides); at most {@see FormHiding::MostChecked()}.
	 *
	 * @param array{php: array<string, array<int, string>>, nested: bool, too_many?: string} $aGuarded
	 *
	 * @return array{objects: array<int, DBObject>, total: int, refusal: string|null}
	 */
	public static function All(DBSearch|\DBObjectSearch $oSearch, array $aGuarded): array
	{
		if ($aGuarded['nested']) {
			return self::refused(FormHiding::NestedRefusal());
		}
		if (isset($aGuarded['too_many'])) {
			return self::refused(FormHiding::TooMany($aGuarded['too_many']));
		}

		return self::objectByObject($oSearch, [], FormHiding::MostChecked(), 0, $aGuarded['php'], [], static fn (DBObject $oObject): bool => true);
	}

	/**
	 * Whether every word is in the fields the object's form shows, for a class whose PHP decides what it hides. Compared
	 * case-insensitively; a word the database matched through an accent alone is not found here, which drops the object.
	 *
	 * @param array<int, string> $aCodes
	 * @param array<int, string> $aNeedles
	 */
	public static function ShowsWords(DBObject $oObject, array $aCodes, array $aNeedles): bool
	{
		$aShown = [];
		foreach ($aCodes as $sCode) {
			if (!FormHiding::HiddenOn($oObject, $sCode)) {
				$aShown[] = (string)$oObject->Get($sCode);
			}
		}
		$sShown = implode(' ', $aShown);
		foreach ($aNeedles as $sNeedle) {
			if (mb_stripos($sShown, trim($sNeedle, '"')) === false) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Each object asked: those a condition matched on a field they hide are dropped, those that hide a sorted field go
	 * last by id. Without a condition to check, the walk stops once the page is known and the total is the database's.
	 *
	 * @param array<string, bool>               $aOrderBy
	 * @param array<string, array<int, string>> $aRead    By alias, the fields a condition read.
	 * @param array<int, string>                $aSorted
	 * @param (\Closure(DBObject): bool)|null    $fKeep
	 *
	 * @return array{objects: array<int, DBObject>, total: int, refusal: string|null}
	 */
	private static function objectByObject(DBSearch|\DBObjectSearch $oSearch, array $aOrderBy, int $iLimit, int $iOffset, array $aRead, array $aSorted, ?\Closure $fKeep): array
	{
		$sClass = $oSearch->GetClass();
		$sAlias = $oSearch->GetClassAlias();
		$bFiltered = $aRead !== [] || $fKeep !== null;

		$oWalked = $oSearch->DeepClone();
		$aAliases = array_values(array_unique(array_merge([$sAlias], array_keys($aRead))));
		if (count($aAliases) > 1) {
			$aSelected = [];
			foreach ($oWalked->GetJoinedClasses() as $sSome => $sSomeClass) {
				if (in_array($sSome, $aAliases, true)) {
					$aSelected[$sSome] = $sSomeClass;
				}
			}
			$oWalked->SetSelectedClasses(array_keys($aSelected));
		}
		$oSet = new DBObjectSet($oWalked, $aOrderBy);
		$iMatched = $oSet->Count();
		if ($bFiltered && $iMatched > FormHiding::MostChecked()) {
			return self::refused(FormHiding::TooMany($sClass));
		}

		$aShown = [];
		$aLast = [];
		$iWanted = $iOffset + $iLimit;
		while ($aRow = $oSet->FetchAssoc()) {
			$oObject = $aRow[$sAlias] ?? null;
			if (!$oObject instanceof DBObject) {
				continue;
			}
			$iKey = (int)$oObject->GetKey();
			if (isset($aShown[$iKey]) || isset($aLast[$iKey])) {
				continue; // another row of a join, for an object already placed
			}
			if (!self::rowShows($aRow, $aRead) || ($fKeep !== null && !$fKeep($oObject))) {
				continue;
			}
			$bLast = false;
			foreach ($aSorted as $sCode) {
				if (FormHiding::HiddenOn($oObject, $sCode)) {
					$bLast = true;
					break;
				}
			}
			if ($bLast) {
				$aLast[$iKey] = $oObject;
			} else {
				$aShown[$iKey] = $oObject;
			}
			if (!$bFiltered && count($aShown) >= $iWanted) {
				break;
			}
		}
		ksort($aLast);
		$aOrder = array_merge(array_values($aShown), array_values($aLast));
		$iTotal = $bFiltered ? count($aOrder) : $iMatched;

		return ['objects' => array_slice($aOrder, $iOffset, $iLimit), 'total' => $iTotal, 'refusal' => null];
	}

	/**
	 * @param array<string, DBObject|null>      $aRow
	 * @param array<string, array<int, string>> $aRead
	 */
	private static function rowShows(array $aRow, array $aRead): bool
	{
		foreach ($aRead as $sAlias => $aCodes) {
			$oObject = $aRow[$sAlias] ?? null;
			if (!$oObject instanceof DBObject) {
				continue; // an outer join with nothing on that side: no value was read
			}
			foreach (array_unique($aCodes) as $sCode) {
				if (FormHiding::HiddenOn($oObject, $sCode)) {
					return false;
				}
			}
		}

		return true;
	}

	/** @return array<int, DBObject> */
	private static function fetched(DBObjectSet $oSet): array
	{
		$aObjects = [];
		while ($oObject = $oSet->Fetch()) {
			$aObjects[] = $oObject;
		}

		return $aObjects;
	}

	/** @return array{objects: array<int, DBObject>, total: int, refusal: string} */
	private static function refused(string $sRefusal): array
	{
		return ['objects' => [], 'total' => 0, 'refusal' => $sRefusal];
	}
}
