<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use CMDBSource;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use DBSearch;
use Expression;
use MetaModel;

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
	/** Ids asked first when a page is looked for; doubled each time, so that a far page costs few queries. */
	private const CHUNK = 200;

	/** Objects held in memory at a time while they are asked. */
	private const LOADED = 200;

	/**
	 * @param array<string, bool>                                                            $aOrderBy As DBObjectSet takes it.
	 * @param array{php: array<string, array<int, string>>, nested: bool, too_many?: string} $aGuarded What FormHiding::Guard() returned for this search.
	 * @param (\Closure(DBObject): bool)|null                                                 $fKeep    A further question for each object of such a class.
	 *
	 * @return array{objects: array<int, DBObject>, total: int, refusal: string|null}
	 */
	public static function Page(DBSearch|DBObjectSearch $oSearch, array $aOrderBy, int $iLimit, int $iOffset, array $aGuarded, ?\Closure $fKeep = null): array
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
	public static function All(DBSearch|DBObjectSearch $oSearch, array $aGuarded): array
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
	 * Whether every word is in the fields the object's form shows, for an object the database matched on a class whose PHP
	 * decides what it hides. An object that hides none of them keeps that match. For one that does, the database is asked
	 * again over the fields it shows, so that case and accents count as they did the first time.
	 *
	 * @param array<int, string> $aCodes   The fields the words were looked for in.
	 * @param array<int, string> $aNeedles The words as that search was given them, escaped or not.
	 */
	public static function ShowsWords(DBObject $oObject, array $aCodes, array $aNeedles): bool
	{
		$aShown = array_values(array_filter($aCodes, static fn (string $sCode): bool => !FormHiding::HiddenOn($oObject, $sCode)));
		if (count($aShown) === count($aCodes)) {
			return true;
		}
		if ($aShown === []) {
			return false;
		}

		$oSearch = new DBObjectSearch(get_class($oObject));
		$oSearch->AllowAllData(); // the caller was already given this object
		$oSearch->SetArchiveMode(true);
		$oSearch->SetShowObsoleteData(true);
		$oSearch->AddCondition('id', (int)$oObject->GetKey(), '=');
		foreach ($aNeedles as $sNeedle) {
			$oSearch->AddCondition_FullTextOnAttributes($aShown, $sNeedle);
		}

		return (new DBObjectSet($oSearch))->Count() > 0;
	}

	/**
	 * Each object asked: those a condition matched on a field they hide are dropped, those that hide a sorted field go
	 * last by id. Without a condition to check, the objects are read a chunk at a time, the walk stops once the page is
	 * known and the total is the database's. Only the objects of the page are kept, and no file is read with them.
	 *
	 * @param array<string, bool>               $aOrderBy
	 * @param array<string, array<int, string>> $aRead    By alias, the fields a condition read.
	 * @param array<int, string>                $aSorted
	 * @param (\Closure(DBObject): bool)|null    $fKeep
	 *
	 * @return array{objects: array<int, DBObject>, total: int, refusal: string|null}
	 */
	private static function objectByObject(DBSearch|DBObjectSearch $oSearch, array $aOrderBy, int $iLimit, int $iOffset, array $aRead, array $aSorted, ?\Closure $fKeep): array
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
		$iMatched = (new DBObjectSet($oWalked))->Count();
		if ($bFiltered && $iMatched > FormHiding::MostChecked()) {
			return self::refused(FormHiding::TooMany($sClass));
		}

		$aShown = [];
		$aLast = [];
		$iWanted = $iOffset + $iLimit;
		foreach (self::rows($oWalked, $aOrderBy + ['id' => true], $iMatched, $bFiltered ? $iMatched : self::CHUNK) as $aRow) {
			$oObject = $aRow[$sAlias] ?? null;
			if (!$oObject instanceof DBObject) {
				continue;
			}
			$iKey = (int)$oObject->GetKey();
			if (array_key_exists($iKey, $aShown) || isset($aLast[$iKey])) {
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
				$aLast[$iKey] = $iKey;
			} else {
				// Its place is known: an object before or after the page is counted, not kept.
				$aShown[$iKey] = count($aShown) >= $iOffset && count($aShown) < $iWanted ? $oObject : null;
			}
			if (!$bFiltered && count($aShown) >= $iWanted) {
				break;
			}
		}
		ksort($aLast);
		$aOrder = array_merge(array_values($aShown), array_values($aLast));
		$iTotal = $bFiltered ? count($aOrder) : $iMatched;

		// One that goes last is known by its id only until the page is.
		$aPlaced = array_slice($aOrder, $iOffset, $iLimit);
		$aAgain = self::byId($sClass, array_filter($aPlaced, 'is_int'));
		$aPage = [];
		foreach ($aPlaced as $mPlaced) {
			$oPlaced = is_int($mPlaced) ? $aAgain[$mPlaced] ?? null : $mPlaced;
			if ($oPlaced instanceof DBObject) {
				$aPage[] = $oPlaced;
			}
		}

		return ['objects' => $aPage, 'total' => $iTotal, 'refusal' => null];
	}

	/**
	 * The rows of a search in order. Their ids are asked first, then the objects, {@see LOADED} at a time and without the
	 * files they hold: iTop 3.2 cannot sort by id a set that loads chosen columns only. The order must end on the id, or two
	 * chunks could repeat one object and miss another.
	 *
	 * @param array<string, bool> $aOrderBy
	 * @param int                 $iChunk   Ids asked by the first query; each next one asks for twice as many.
	 *
	 * @return \Generator<int, array<string, DBObject|null>>
	 */
	private static function rows(DBSearch|DBObjectSearch $oSearch, array $aOrderBy, int $iMatched, int $iChunk): \Generator
	{
		$aClasses = $oSearch->GetSelectedClasses();
		$aNoColumn = array_fill_keys(array_keys($aClasses), []);
		// Told apart from an attribute to load: the id is always selected, and iTop would look it up as an attribute.
		$aNoColumn[$oSearch->GetClassAlias()]['id'] = MetaModel::GetAttributeDef($oSearch->GetClass(), 'friendlyname');

		for ($iFrom = 0; $iFrom < $iMatched; $iFrom += $iChunk, $iChunk *= 2) {
			$oResult = CMDBSource::Query($oSearch->MakeSelectQuery($aOrderBy, [], $aNoColumn, null, $iChunk, $iFrom));
			$aIds = [];
			while ($aRow = $oResult->fetch_assoc()) {
				$aIds[] = array_map(static fn (string $sAlias): int => (int)($aRow[$sAlias.'id'] ?? 0), array_combine(array_keys($aClasses), array_keys($aClasses)));
			}
			$oResult->free();
			foreach (array_chunk($aIds, self::LOADED) as $aSome) {
				$aLoaded = [];
				foreach ($aClasses as $sAlias => $sClass) {
					$aLoaded[$sAlias] = self::byId($sClass, array_column($aSome, $sAlias));
				}
				foreach ($aSome as $aRowIds) {
					yield array_combine(array_keys($aRowIds), array_map(static fn (string $sAlias, int $iId): ?DBObject => $aLoaded[$sAlias][$iId] ?? null, array_keys($aRowIds), $aRowIds));
				}
			}
		}
	}

	/**
	 * Objects a search already gave this account, by id, without the files they hold.
	 *
	 * @param array<int, int> $aIds
	 *
	 * @return array<int, DBObject>
	 */
	private static function byId(string $sClass, array $aIds): array
	{
		$aIds = array_values(array_unique(array_filter($aIds)));
		if ($aIds === []) {
			return [];
		}
		$oSearch = new DBObjectSearch($sClass);
		$oSearch->AllowAllData(); // the rights, silos and archived or obsolete objects were decided by that search
		$oSearch->SetArchiveMode(true);
		$oSearch->SetShowObsoleteData(true);
		$oSearch->AddCondition('id', $aIds, 'IN');
		$oSet = new DBObjectSet($oSearch);
		FormHiding::SkipFiles($oSet, $oSearch);
		$aObjects = [];
		while ($oObject = $oSet->Fetch()) {
			$aObjects[(int)$oObject->GetKey()] = $oObject;
		}

		return $aObjects;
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
