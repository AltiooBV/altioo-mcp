<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Access;

use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Read\NameSuggestion;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use AttributeExternalKey;
use BinaryExpression;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use FieldExpression;
use MetaModel;
use ScalarExpression;
use Throwable;
use UserRights;

/**
 * The objects iTop offers for an external key of one object (doc/adr/0027): the datamodel's own value set, bound to the
 * object, cut to what this request's access lets the caller read, and what the write tools say of it when they refuse a key.
 *
 * Three questions, and the first is a check, so it is taught to the contract tests by name (doc/adr/0014, second rule):
 * {@see Refusal()} is what `core_object_allowed_values` asks in its own source before it answers and what
 * {@see ChoicesFor()} asks before a refusal lists anything, so a list in a refusal can never be longer than the tool's.
 * `AllowedValuesContractTest` pins its body.
 *
 * - {@see Refusal()}: may this account ask for the objects of this key at all - the class, the attribute, the class the
 *   key points at, what the operator excluded among everything the datamodel's filter names (ADR 0012), and nothing
 *   else of the filter (ADR 0023, Amendment 1).
 * - {@see Choices()}: the rows. iTop's value set may allow all data, which skips the account's rights, so each row is
 *   read again as a direct read of it would be; in portal mode the filter is intersected with the portal's scope, with
 *   AllowAllData when the scope allows it, as the portal's own picker does ({@see ObjectAccess::Bounded()}).
 * - {@see ChoicesFor()}: a sentence for a refusal, empty whenever the tool would not answer.
 *
 * iTop's `GetAllowedValuesAsObjectSet()` ignores the text of the console's autocomplete, which it applies to the names
 * afterwards; this does the same.
 *
 * @api
 * @since 2.2.0
 */
final class AllowedValues
{
	/** The most candidates examined, whatever the page size: a row the access hides is skipped and not counted. */
	public const SCAN_CAP = 1000;

	/** How many a refusal lists before it names the tool for the rest. */
	public const IN_A_REFUSAL = 10;

	/** How many refusals of one request carry a list: a bulk call refuses a row at a time, and a hundred lists would bury the answer. */
	public const REFUSALS_LISTED = 3;

	private static int $iListed = 0;

	/** For tests, and for a runner that serves more than one request. */
	public static function Forget(): void
	{
		self::$iListed = 0;
	}

	/** The refusal for an attribute that is absent: the same words for a code the class lacks, an excluded one and one that cannot be listed. */
	public static function UnknownAttribute(string $sClass, string $sAttribute): string
	{
		return "Unknown attribute '{$sAttribute}' on class '{$sClass}'.";
	}

	/**
	 * Why this account may not be told the objects of $sAttribute on $sClass, or null when it may. Nothing about an
	 * object: what the key accepts for one is {@see Choices()}'s.
	 *
	 * @param string $sContains The text the caller wants the names narrowed by, '' for none.
	 */
	public static function Refusal(string $sClass, string $sAttribute, string $sContains = ''): ?string
	{
		if (!ExclusionPolicy::Serves($sClass)) {
			return ClassRefusal::Unreadable($sClass);
		}
		if (ChangeLogReservation::IsReserved($sClass)) {
			return ChangeLogReservation::Refusal($sClass);
		}
		if (!UserRights::IsActionAllowed($sClass, UR_ACTION_READ)) {
			return ClassRefusal::Unreadable($sClass); // exists, but not for this account to read
		}

		// An excluded attribute, or one this account may not read, is as unknown as a code the class lacks (ADR 0012).
		$sUnknown = self::UnknownAttribute($sClass, $sAttribute);
		if (!MetaModel::IsValidAttCode($sClass, $sAttribute)
			|| ExclusionPolicy::ExcludesAttribute($sClass, $sAttribute)
			|| UserRights::IsActionAllowedOnAttribute($sClass, $sAttribute, UR_ACTION_READ) === UR_ALLOWED_NO) {
			return $sUnknown.NameSuggestion::ForAttribute($sClass, $sAttribute);
		}
		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttribute);
		if (!$oAttDef instanceof AttributeExternalKey) {
			return "'{$sAttribute}' is not an external key, so it has no objects to choose from. core_class_schema lists the values of an enum, and a plain value is just written.";
		}

		// What the key points at, and what the datamodel's own filter reads: held as a direct read of each is.
		$sTarget = (string)$oAttDef->GetTargetClass();
		if (!ExclusionPolicy::Serves($sTarget)) {
			return $sUnknown;
		}
		$sFilterOql = (string)$oAttDef->GetValuesDef()->GetFilterExpression();
		try {
			$aNamed = ExclusionSearches::ClassesNamed($sFilterOql);
		} catch (\LogicException $e) {
			return "The objects '{$sAttribute}' accepts cannot be listed here.";
		}
		if (ExclusionSearches::OqlRefusal($sFilterOql) !== null) {
			return $sUnknown;
		}
		foreach ($aNamed as $sNamed) {
			if (ExclusionPolicy::ExcludesClass($sNamed)) {
				return $sUnknown;
			}
		}
		// A field of the object that the filter binds (`:this->team_id`) and the operator excluded leaves nothing to compute from.
		if (preg_match_all('/:this->([A-Za-z0-9_]+)/', $sFilterOql, $aBound) > 0) {
			foreach ($aBound[1] as $sBound) {
				if (!MetaModel::IsValidAttCode($sClass, $sBound) || ExclusionPolicy::ExcludesAttribute($sClass, $sBound)) {
					return $sUnknown;
				}
			}
		}
		// The list is the one the console's autocomplete or the portal's form shows (ADR 0023, Amendment 1): the objects
		// the key points at are read as a search reads them. A class the administrator's filter only joins is not
		// asked: it is not a query the caller wrote.
		if (ChangeLogReservation::IsReserved($sTarget)
			|| !UserRights::IsActionAllowed($sTarget, UR_ACTION_READ)
			|| !UserRights::IsActionAllowed($sTarget, UR_ACTION_BULK_READ)) {
			return ClassRefusal::Unreadable($sTarget);
		}

		// A name made of what the operator excluded is not served (ADR 0012, Amendment 3), so neither is a search by it.
		if (trim($sContains) !== '' && !self::IsNamed($sTarget)) {
			return 'The objects of this key are not named here, so they cannot be searched by name.';
		}

		return null;
	}

	/** Whether the objects of a class are given a name here: not when it is made of what the operator excluded. */
	public static function IsNamed(string $sTarget): bool
	{
		return !ExclusionPolicy::ExcludesAttribute($sTarget, 'friendlyname');
	}

	/**
	 * @param DBObject $oObject   The object the list is for, in memory; `this` of the datamodel's filter.
	 * @param string   $sContains '' for no narrowing.
	 * @param bool     $bNamed    {@see IsNamed()}.
	 *
	 * @return array{0: array<int, array{id: int, friendlyname?: string}>, 1: bool} The rows, and whether more were left out.
	 * @throws Throwable When iTop cannot build or run the datamodel's query for this object.
	 */
	public static function Choices(ObjectAccess $oAccess, DBObject $oObject, string $sAttCode, string $sContains, int $iLimit, bool $bNamed): array
	{
		$sTarget = (string)MetaModel::GetAttributeDef(get_class($oObject), $sAttCode)->GetTargetClass();
		$bPortal = PortalMode::Current() !== null;

		$aArgs = ['this' => $oObject];
		$oFilter = MetaModel::GetAllowedValuesAsObjectSet(get_class($oObject), $sAttCode, $aArgs)->GetFilter();
		if ($bNamed && trim($sContains) !== '') {
			$oName = new DBObjectSearch($oFilter->GetClass());
			$oName->AddConditionExpression(new BinaryExpression(
				new FieldExpression('friendlyname', $oName->GetClassAlias()),
				'LIKE',
				new ScalarExpression('%'.trim($sContains).'%')
			));
			$oFilter = $oFilter->Intersect($oName);
		}
		$oFilter = ExclusionSearches::Narrowed($oFilter, $oFilter->GetClass());
		if ($bPortal) {
			// The portal's own computation: the value set within the portal's scope (none, when the scope holds nothing of it).
			if (!$oFilter instanceof DBObjectSearch) {
				return [[], false];
			}
			$oFilter = $oAccess->Bounded($oFilter);
			if ($oFilter === null) {
				return [[], false];
			}
		}
		$oSet = new DBObjectSet($oFilter, ['friendlyname' => true], $aArgs, null, self::SCAN_CAP + 1);

		$aRows = [];
		$iScanned = 0;
		while ($oRow = $oSet->Fetch()) {
			if (++$iScanned > self::SCAN_CAP) {
				return [$aRows, true];
			}
			// In portal mode the scope is what was asked above; on the console the value set may have allowed all data.
			$oReadable = $bPortal ? $oRow : $oAccess->Readable($sTarget, (int)$oRow->GetKey());
			if ($oReadable === null) {
				continue;
			}
			if (count($aRows) === $iLimit) {
				return [$aRows, true];
			}
			$aRows[] = $bNamed
				? ['id' => (int)$oReadable->GetKey(), 'friendlyname' => $oReadable->GetName()]
				: ['id' => (int)$oReadable->GetKey()];
		}

		return [$aRows, false];
	}

	/**
	 * What a refusal of a write says about the key fields it refused: the first few objects each accepts, as
	 * `id (name)`, and the tool for the rest. Empty for a field the tool would not answer for (an attribute that is no
	 * key, absent, excluded, unreadable, outside the portal's form, a name made of what was excluded), so a refusal
	 * reads the same whatever that field points at.
	 *
	 * @param DBObject           $oObject   The object as the write left it, in memory.
	 * @param array<int, string> $aAttCodes The attributes the refusal is about.
	 * @param string             $sStimulus The transition being applied, '' otherwise.
	 */
	public static function ChoicesFor(ObjectAccess $oAccess, DBObject $oObject, array $aAttCodes, string $sStimulus = ''): string
	{
		$sClass = get_class($oObject);
		$aSentences = [];
		$bListing = self::$iListed < self::REFUSALS_LISTED;
		foreach (array_slice(array_values(array_unique($aAttCodes)), 0, 3) as $sAttCode) {
			try {
				if (self::Refusal($sClass, $sAttCode) !== null) {
					continue;
				}
				if (PortalMode::Current() !== null && $oAccess->RefusalToSet($oObject, [$sAttCode => null], $sStimulus) !== null) {
					continue;
				}
				if (!$bListing) {
					$aSentences[] = "'{$sAttCode}' takes one of the objects its datamodel limits it to.";
					continue;
				}
				[$aRows, $bMore] = self::Choices($oAccess, $oObject, $sAttCode, '', self::IN_A_REFUSAL, true);
			} catch (Throwable $e) {
				continue; // a refusal is not made worse by a list that could not be had
			}
			if ($aRows === []) {
				$aSentences[] = "'{$sAttCode}' accepts no object for this one.";
				continue;
			}
			$aSentences[] = "'{$sAttCode}' accepts".($bMore ? ', among others,' : '').': '
				.implode(', ', array_map(static fn (array $aRow): string => isset($aRow['friendlyname']) ? $aRow['id'].' ('.self::oneLine($aRow['friendlyname']).')' : (string)$aRow['id'], $aRows)).'.';
		}
		if ($aSentences === []) {
			return '';
		}
		if ($bListing) {
			self::$iListed++;
		}

		return ' '.implode(' ', $aSentences).' core_object_allowed_values lists them all and narrows by name.';
	}

	/**
	 * The external keys of the object that hold nothing and need something: iTop refuses null for them, or the form
	 * makes them mandatory. What a refusal about a missing value is asked to list the choices of.
	 *
	 * @return array<int, string>
	 */
	public static function EmptyKeys(ObjectAccess $oAccess, DBObject $oObject): array
	{
		$aKeys = [];
		foreach (MetaModel::ListAttributeDefs(get_class($oObject)) as $sAttCode => $oAttDef) {
			if (!$oAttDef instanceof AttributeExternalKey || !$oAttDef->IsWritable() || $oObject->HasAValue((string)$sAttCode)) {
				continue;
			}
			if (!$oAttDef->IsNullAllowed() || in_array((string)$sAttCode, $oAccess->MandatoryOn($oObject, [(string)$sAttCode]), true)) {
				$aKeys[] = (string)$sAttCode;
			}
		}

		return $aKeys;
	}

	/** A name on one line, bounded: it is text people wrote and lands in a sentence. */
	private static function oneLine(string $sName): string
	{
		$sName = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $sName));

		return mb_strlen($sName) > 60 ? mb_substr($sName, 0, 57).'...' : $sName;
	}
}
