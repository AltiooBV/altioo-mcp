<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Read\AttributeDescription;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\ShownSet;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;

use DBObjectSearch;
use DBSearch;
use MetaModel;
use Throwable;
use UserRights;

/**
 * Whether an external key, or the items of a link set, may point where the caller aimed them: said plainly, before the ORM
 * turns a mistake into an exception this module may not repeat.
 *
 * @internal
 * @since 2.0.0
 */
final class ExternalKeyPolicy
{
	/**
	 * Why an external key cannot point where the caller aimed it, said plainly.
	 *
	 * The case: org_id = 999999 on an instance with no such organisation. iTop
	 * refuses it from inside RestUtils::MakeValue(), and what comes back here
	 * is a CoreException whose message routinely carries SQL, table names and
	 * the context array folded in - so this module answers it opaquely, with a
	 * log reference, as it does for every ORM failure it cannot vouch for.
	 *
	 * That was the wrong answer to this particular question, twice over. The
	 * reason is knowable and harmless - no object of that class has that id -
	 * and the advice was a dead end: the reference points into iTop's log, and
	 * nothing in this server reads it. An agent was told to quote an
	 * identifier at a system it has no path to, for a mistake it could have
	 * corrected itself.
	 *
	 * Asked before the value reaches the ORM, so the refusal replaces the
	 * opaque one rather than decorating it. Missing and unreadable answer the
	 * same sentence: telling them apart would let a caller enumerate the
	 * objects it may not see, which is the oracle SECURITY.md closes
	 * everywhere else.
	 *
	 * A string is the other half, and it was the half that stayed a dead end.
	 * FindObjectFromKey() runs a non-numeric string as OQL
	 * (applicationextension.inc.php), so `org_id: "abc"` is not a malformed id
	 * - it is a malformed query, and what came back was the opaque refusal
	 * above with no way for the caller to learn which. The three accepted
	 * forms are an id, an OQL query selecting the target class, and a criteria
	 * object; a string that is none of them is named as such here, before the
	 * ORM turns it into an exception this module may not repeat.
	 *
	 * A query and a criteria object are searches the caller wrote, so they are held to what every search is: the
	 * classes the account may read (doc/adr/0023), what the operator excluded (doc/adr/0012), what is masked, and what
	 * an object's form hides (doc/adr/0004, Amendment 5). iTop's own lookup knows none of that, so it is not run: the
	 * one object found here is handed back in $iFound, and the caller converts that id instead of the value.
	 *
	 * @param mixed    $value  As the caller sent it.
	 * @param int|null $iFound Set to the id a query or a criteria object found; null for any other value.
	 *
	 * @return string|null The refusal, or null when there is nothing to object to.
	 * @since 2.0.0
	 */
	public static function RefusalFor(string $sClass, string $sAttCode, mixed $value, ?int &$iFound = null): ?string
	{
		$iFound = null;
		if ($value instanceof \stdClass) {
			$value = get_object_vars($value);
		}
		$sExcluded = self::RefusalForExcludedKeys($sClass, $sAttCode, $value);
		if ($sExcluded !== null) {
			return $sExcluded;
		}

		$bNumeric = is_int($value) || (is_string($value) && ctype_digit($value));

		if (!$bNumeric && !is_string($value) && !is_array($value)) {
			return null;
		}

		try {
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			if ($oAttDef->IsLinkSet() && is_array($value)) {
				return self::refusalInRows($oAttDef->GetLinkedClass(), $sAttCode, $value);
			}
			if (!$oAttDef->IsExternalKey()) {
				return null;
			}

			$sTarget = $oAttDef->GetTargetClass();

			// An OQL string or a criteria object is searched under the account's
			// rights, which in portal mode are wider than the portal's scope:
			// whether it found one, none or several would tell the caller about
			// objects the portal does not show, a letter at a time. So an id is
			// all the portal accepts, and an id it does not show is answered
			// alike whether or not the object exists.
			if (PortalMode::Current() !== null) {
				if (!$bNumeric) {
					return sprintf("Give '%s' the id of a %s, taken from a list the portal shows.", $sAttCode, $sTarget);
				}

				return ((int) $value === 0 && $oAttDef->IsNullAllowed()) || ObjectAccess::Current()->Readable($sTarget, (int) $value) !== null
					? null
					: sprintf("'%s' points at a %s the portal does not show you.", $sAttCode, $sTarget);
			}

			if (is_array($value)) {
				return self::refusalForCriteria($sTarget, $sAttCode, $value, $iFound);
			}
			if (!$bNumeric) {
				return self::RefusalForExternalKeyQuery($sTarget, $sAttCode, (string) $value, $iFound);
			}

			if ((int) $value === 0 && $oAttDef->IsNullAllowed()) {
				// 0 is how iTop spells "no target" on a key that allows one.
				return null;
			}

			$oFound = MetaModel::GetObject($sTarget, (int) $value, false);
			if ($oFound !== null && !ExclusionPolicy::ExcludesClass(get_class($oFound)) && !ExclusionSearches::IsFiledUnderExcluded($oFound)) {
				return null;
			}

			return sprintf(
				"No %s has id %s, or it is not one you may read. Search %s for the object you want and pass its id: "
				."core_object_find_by_name finds it by name, core_object_search_by_class by attribute.",
				$sTarget,
				(string) $value,
				$sTarget
			);
		} catch (Throwable $e) {
			// In portal mode the ORM's say is what this keeps from running.
			if (PortalMode::Current() !== null) {
				ErrorReport::Log("Could not check '{$sAttCode}' against the portal: ".$e->getMessage());

				return sprintf("'%s' could not be checked against what the portal shows, so it was not accepted.", $sAttCode);
			}

			// Nor may the ORM run a search that could not be checked.
			if (!$bNumeric) {
				ErrorReport::Log("Could not check the search given for '{$sAttCode}': ".$e->getMessage());

				return sprintf("The value of '%s' could not be checked, so it was not accepted. Give the id of the object instead.", $sAttCode);
			}

			// A question about the datamodel must not become the refusal. The
			// ORM still gets its say, which is where this started.
			return null;
		}
	}

	/**
	 * The same rule for a link set's items, which RestUtils::MakeValue() turns into objects through the same search, at
	 * any depth. An item's own external keys take an id and nothing else, in both modes: a query or a criteria object
	 * there ran unchecked and told, on a dry run, whether it matched (R35-11). In portal mode it is an id the portal
	 * shows, as its pickers would have offered; on the console iTop looks the id up under the account's rights. A code the
	 * link class lacks is left to the ORM, which stops at it before searching for anything after it.
	 *
	 * @param array<mixed> $aItems As the caller sent them.
	 */
	private static function refusalInRows(string $sLinkClass, string $sAttCode, array $aItems): ?string
	{
		$bPortal = PortalMode::Current() !== null;
		foreach ($aItems as $aItem) {
			if ($aItem instanceof \stdClass) {
				$aItem = get_object_vars($aItem);
			}
			if (!is_array($aItem)) {
				continue;
			}
			foreach ($aItem as $mItemAttCode => $mValue) {
				$sItemAttCode = (string)$mItemAttCode;
				if (!MetaModel::IsValidAttCode($sLinkClass, $sItemAttCode)) {
					continue;
				}
				$oItemDef = MetaModel::GetAttributeDef($sLinkClass, $sItemAttCode);
				if ($oItemDef->IsLinkSet() && is_array($mValue)) {
					$sNested = self::RefusalForExcludedKeys($sLinkClass, $sItemAttCode, $mValue)
						?? self::refusalInRows($oItemDef->GetLinkedClass(), $sAttCode, $mValue);
					if ($sNested !== null) {
						return $sNested;
					}
					continue;
				}
				if (!$oItemDef->IsExternalKey()) {
					continue;
				}
				$sTarget = $oItemDef->GetTargetClass();
				if (!is_int($mValue) && !(is_string($mValue) && ctype_digit($mValue))) {
					return $bPortal
						? sprintf("Give the items of '%s' the id of a %s, taken from a list the portal shows.", $sAttCode, $sTarget)
						: sprintf(
							"In the items of '%s', '%s' takes the id of a %s, not a query or a criteria object. "
							."core_object_find_by_name finds an object by name, core_object_search_by_class by attribute.",
							$sAttCode,
							$sItemAttCode,
							$sTarget
						);
				}
				if ($bPortal && (int) $mValue !== 0 && ObjectAccess::Current()->Readable($sTarget, (int) $mValue) === null) {
					return sprintf("'%s' links a %s the portal does not show you.", $sAttCode, $sTarget);
				}
			}
		}

		return null;
	}

	/**
	 * The items of a link set naming an attribute the operator excluded
	 * (doc/adr/0012): set, it would be an oracle for the value or a way to
	 * write it. Refused as an unknown attribute.
	 */
	private static function RefusalForExcludedKeys(string $sClass, string $sAttCode, mixed $value): ?string
	{
		if (!is_array($value) || !ExclusionPolicy::IsActive()) {
			return null;
		}

		try {
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			if (!$oAttDef->IsLinkSet()) {
				return null;
			}
			$sOn = $oAttDef->GetLinkedClass();

			foreach ($value as $mRow) {
				foreach (array_keys($mRow instanceof \stdClass ? get_object_vars($mRow) : (is_array($mRow) ? $mRow : [])) as $sKey) {
					// An unknown name is refused in the same words as an excluded one: the two must not be told apart.
					if (is_string($sKey) && (!MetaModel::IsValidAttCode($sOn, $sKey) || ExclusionPolicy::ExcludesAttribute($sOn, $sKey))) {
						return "Unknown attribute '{$sKey}' on class '{$sOn}'.";
					}
				}
			}
		} catch (Throwable $e) {
			return null;
		}

		return null;
	}

	/**
	 * The string form of an external key, which iTop reads as OQL.
	 *
	 * Three things can be wrong with it and all three are the caller's to fix,
	 * so all three are said rather than referred to a log: it is not OQL at
	 * all, it selects a class that is not the one this key points at, or it
	 * matches no object - or several, where the key needs exactly one.
	 *
	 * The search is run here and its one object handed back, so that iTop never runs the caller's string itself.
	 *
	 * The caller's own string is quoted back; iTop's exception never is. That
	 * is the line RejectedValue() draws, and it is drawn for the reason given
	 * there - a MySQLException on this path carries the SQL it issued.
	 */
	private static function RefusalForExternalKeyQuery(string $sTarget, string $sAttCode, string $sValue, ?int &$iFound): ?string
	{
		$sHow = self::how($sTarget, $sAttCode);

		// Held to what this channel serves, as a query is anywhere else (doc/adr/0012), and BEFORE iTop parses it
		// against the real datamodel: that parse says "unknown filter code" for a name that does not exist and
		// accepts one the operator excluded, so asking it first told the two apart (review 2026-11-18, HA-5). The
		// checker answers for both in the same words - text that is no OQL at all included, which then also
		// gets the explanation of what a key takes.
		try {
			ObjectQuery::CheckQuery($sValue);
		} catch (\Mcp\Server\Exception\ToolCallException $e) {
			return $e->getMessage().' '.$sHow;
		}
		$sUnproved = ExclusionSearches::OqlRefusal($sValue);
		if ($sUnproved !== null) {
			return $sUnproved.' '.$sHow;
		}

		// A join or a sub-query on a class the account may not read is refused as selecting it is (ADR 0023): the
		// query would answer whether a row of that class matches. CheckQuery has made sure each class exists.
		foreach (ExclusionSearches::ClassesNamed($sValue) as $sNamed) {
			if (ChangeLogReservation::IsReserved($sNamed)
				|| !UserRights::IsActionAllowed($sNamed, UR_ACTION_READ)
				|| !UserRights::IsActionAllowed($sNamed, UR_ACTION_BULK_READ)) {
				return ClassRefusal::Unreadable($sNamed).' '.$sHow;
			}
		}

		try {
			$oSearch = DBObjectSearch::FromOQL($sValue);
		} catch (Throwable $e) {
			return sprintf('%s is not an id and not valid OQL. %s', json_encode($sValue), $sHow);
		}

		$sSelected = (string) $oSearch->GetClass();
		if ($sSelected !== '' && strcasecmp($sSelected, $sTarget) !== 0 && !is_a($sSelected, $sTarget, true)) {
			return sprintf(
				"That query selects %s, but '%s' points at %s. %s",
				$sSelected,
				$sAttCode,
				$sTarget,
				$sHow
			);
		}

		return self::theOne($oSearch, $sSelected, $sTarget, 'query', $sHow, $iFound);
	}

	/**
	 * The criteria form of an external key: attribute => value, each to be equal, as core_object_search_by_class filters.
	 * A key among them is held to this same policy, so a nested query is checked too.
	 *
	 * @param array<array-key, mixed> $aCriteria As the caller sent it.
	 */
	private static function refusalForCriteria(string $sTarget, string $sAttCode, array $aCriteria, ?int &$iFound): ?string
	{
		$sHow = self::how($sTarget, $sAttCode);
		if (array_is_list($aCriteria)) {
			return "'{$sAttCode}' takes one object, not a list. ".$sHow;
		}

		$sClass = $sTarget;
		if (isset($aCriteria['finalclass'])) {
			$sClass = is_string($aCriteria['finalclass']) ? $aCriteria['finalclass'] : '';
			if (!ExclusionPolicy::Serves($sClass) || !MetaModel::IsParentClass($sTarget, $sClass)) {
				return ClassRefusal::Unreadable($sClass).' '.$sHow;
			}
		}
		unset($aCriteria['finalclass']);
		if (ExclusionPolicy::ExcludesClass($sClass) || ChangeLogReservation::IsReserved($sClass)
			|| !UserRights::IsActionAllowed($sClass, UR_ACTION_READ)
			|| !UserRights::IsActionAllowed($sClass, UR_ACTION_BULK_READ)) {
			return ClassRefusal::Unreadable($sClass).' '.$sHow;
		}

		$oSearch = new DBObjectSearch($sClass);
		foreach ($aCriteria as $mCode => $mValue) {
			$sCode = (string)$mCode;
			if (!MetaModel::IsValidAttCode($sClass, $sCode)
				|| ExclusionPolicy::ExcludesAttribute($sClass, $sCode)
				|| ObjectSerializer::IsUnsearchable(MetaModel::GetAttributeDef($sClass, $sCode), $sClass)) {
				return "Unknown attribute '{$sCode}' on class '{$sClass}'.";
			}
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sCode);
			if ($oAttDef->IsExternalKey()) {
				$iNested = null;
				$sNested = self::RefusalFor($sClass, $sCode, $mValue, $iNested);
				if ($sNested !== null) {
					return $sNested;
				}
				$mValue = $iNested ?? $mValue;
			}
			if (is_array($mValue) || is_object($mValue)) {
				return "Attribute '{$sCode}' on class '{$sClass}' takes one value to match. ".$sHow;
			}
			$sRefusal = AttributeDescription::FilterRefusal($oAttDef, $sCode, $mValue) ?? FilterDate::Refusal($oAttDef, $sCode, $mValue);
			if ($sRefusal !== null) {
				return $sRefusal;
			}
			try {
				$oSearch->AddCondition($sCode, FilterDate::ForFilter($oAttDef, AttributeDescription::ForFilter($oAttDef, $mValue)), '=');
			} catch (\CoreException) {
				return "Attribute '{$sCode}' on class '{$sClass}' cannot be used to find an object. ".$sHow;
			}
		}

		return self::theOne($oSearch, $sClass, $sTarget, 'criteria object', $sHow, $iFound);
	}

	/**
	 * Runs the caller's search as every other one is run, and gives the object it matches when there is exactly one. A
	 * field an object's form hides reads as empty there (doc/adr/0004, Amendments 3 and 5).
	 */
	private static function theOne(DBSearch|DBObjectSearch $oSearch, string $sClass, string $sTarget, string $sWhat, string $sHow, ?int &$iFound): ?string
	{
		$oSearch = ExclusionSearches::Narrowed($oSearch, $sClass);
		$aPage = ShownSet::Page($oSearch, [], 1, 0, FormHiding::Guard($oSearch));
		if ($aPage['refusal'] !== null) {
			return $aPage['refusal'];
		}
		if ($aPage['total'] === 1 && isset($aPage['objects'][0])) {
			$iFound = (int)$aPage['objects'][0]->GetKey();

			return null;
		}

		return $aPage['total'] === 0
			? sprintf("That %s matches no %s you may read. %s", $sWhat, $sTarget, $sHow)
			: sprintf("That %s matches %d objects and an external key needs exactly one. %s", $sWhat, $aPage['total'], $sHow);
	}

	private static function how(string $sTarget, string $sAttCode): string
	{
		return sprintf(
			"Give '%s' the id of a %s, an OQL query selecting exactly one (\"SELECT %s WHERE ...\"), or a criteria object. "
			."core_object_find_by_name finds an object by name, core_object_search_by_class by attribute.",
			$sAttCode,
			$sTarget,
			$sTarget
		);
	}
}
