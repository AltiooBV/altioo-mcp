<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Rights;

use MetaModel;
use Throwable;

/**
 * What the exclusions do to a search (doc/adr/0012): the subclasses and the files filed under an
 * excluded class that a search leaves out, the full-text condition without excluded attributes,
 * the relation queries that lead to an excluded class, the OQL that cannot be checked, and the
 * datamodel's queries that no answer may quote.
 *
 * Every method asks {@see ExclusionPolicy} what is excluded and decides nothing about it. It was
 * the search half of `ExclusionPolicy` in 1.x.
 *
 * @api
 * @since 2.0.0
 */
final class ExclusionSearches
{
	/**
	 * The classes below $sClass that are excluded, with everything under them,
	 * for the searches that return rows of a parent class: a search on Contact
	 * returns every Person, and an excluded Person must not be among them -
	 * nor be counted.
	 *
	 * @return array<int, string>
	 */
	public static function ExcludedBelow(string $sClass): array
	{
		$aState = ExclusionPolicy::state();
		if ($aState['classes'] === []) {
			return [];
		}

		$aBelow = [];
		try {
			foreach ($aState['classes'] as $sExcluded) {
				$sExcluded = ExclusionSettings::canonicalClass(strtolower($sExcluded)) ?? $sExcluded;
				if (strcasecmp($sExcluded, $sClass) === 0 || !MetaModel::IsValidClass($sExcluded)) {
					continue;
				}
				if (!in_array(strtolower($sClass), array_map('strtolower', ExclusionPolicy::lineage($sExcluded)), true)) {
					continue;
				}
				$aBelow[] = $sExcluded;
				foreach (MetaModel::EnumChildClasses($sExcluded, ENUM_CHILD_CLASSES_ALL) as $sChild) {
					$aBelow[] = (string)$sChild;
				}
			}
		} catch (Throwable $e) {
			return [];
		}

		return array_values(array_unique($aBelow));
	}

	/**
	 * iTop's full-text condition, over every attribute it would search but the
	 * ones the operator excluded: a word found only in an excluded attribute
	 * matches nothing, as it would if the attribute did not exist.
	 *
	 * **Exclusions are all this asks.** A value the endpoint masks on output, or a
	 * key's label whose target the account may not read, is still matched unless
	 * the caller leaves it out: a full-text search is a condition, and a condition
	 * on a withheld value reads it one prefix at a time (review 2026-12-09,
	 * R30-RT-2; RT-3 of 2026-11-18). This layer cannot tell which those are, so a
	 * tool passes $fWithheld, and asks it in its own source (doc/adr/0014):
	 * `core_object_find_by_name` passes `ObjectSerializer::IsUnsearchable()`, and so
	 * should a pack's search by name.
	 *
	 * @param (\Closure(\AttributeDefinition, string): bool)|null $fWithheld Attribute and class to whether the
	 *        attribute is left out of the search; null leaves out only what is excluded.
	 *
	 * @since 2.2.0 $fWithheld.
	 * @return array<int, string> The attributes matched against, @since 2.2.0 (void before).
	 */
	public static function AddFullText(\DBObjectSearch $oSearch, string $sNeedle, ?\Closure $fWithheld = null): array
	{
		$sClass = $oSearch->GetClass();
		$aCodes = [];
		foreach (MetaModel::ListAttributeDefs($sClass) as $sAttCode => $oAttDef) {
			if (!$oAttDef->IsScalar() || $oAttDef->IsExternalKey() || !$oAttDef->IsSearchable()
				|| ExclusionPolicy::ExcludesAttribute($sClass, (string)$sAttCode)) {
				continue;
			}
			if ($fWithheld !== null && $fWithheld($oAttDef, $sClass)) {
				continue;
			}
			$aCodes[] = (string)$sAttCode;
		}

		$oSearch->AddCondition_FullTextOnAttributes($aCodes, $sNeedle);

		return $aCodes;
	}

	/**
	 * The relation queries a class has for a relation and a direction, less those that lead to an excluded class.
	 *
	 * What iTop calls a relation query is keyed by the class that defines it and the neighbour it leads to
	 * (`Server_hypervisor`), and selects a target class (`SELECT Hypervisor AS o ...`): the key is no class name, so the
	 * check is on what the query selects and on the class that defines it. A query whose target cannot be read is left out
	 * while anything is excluded, rather than served unchecked.
	 *
	 * @return array<string, array<string, mixed>> Query name => what iTop knows of it.
	 */
	public static function RelationQueries(string $sClass, string $sRelation, bool $bDown = true): array
	{
		/** @var array<string, array<string, mixed>> $aQueries */
		$aQueries = MetaModel::EnumRelationQueries($sClass, $sRelation, $bDown);

		return ExclusionPolicy::IsActive() ? self::FilterRelationQueries($aQueries, $bDown) : $aQueries;
	}

	/**
	 * The classes a relation walk from a class can reach in a direction: what each relation query selects, once, in
	 * the order iTop lists them. iTop's own names for the queries (`Server_hypervisor`) say who defines the query and
	 * which neighbour it was written for, which no caller can use; a class the channel excludes is not among them
	 * ({@see RelationQueries()}).
	 *
	 * @return array<int, string>
	 * @since 2.2.0
	 */
	public static function RelationNeighbours(string $sClass, string $sRelation, bool $bDown = true): array
	{
		$sKey = $bDown ? 'sQueryDown' : 'sQueryUp';
		$aClasses = [];
		foreach (self::RelationQueries($sClass, $sRelation, $bDown) as $aInfo) {
			$sTarget = isset($aInfo[$sKey]) && is_string($aInfo[$sKey]) ? self::targetOf($aInfo[$sKey]) : '';
			if ($sTarget !== '' && !ExclusionPolicy::ExcludesClass($sTarget)) {
				$aClasses[$sTarget] = true;
			}
		}

		return array_map('strval', array_keys($aClasses));
	}

	/**
	 * The relation queries that do not lead to an excluded class, from what iTop knows of each.
	 *
	 * Public for the tests, which feed it queries a datamodel may declare in any form: no promise to a tool pack, whatever
	 * the class's own tag says. {@see RelationQueries()} is the method to call.
	 *
	 * @internal
	 *
	 * @param array<string, array<string, mixed>> $aQueries Query name => what iTop knows of it.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function FilterRelationQueries(array $aQueries, bool $bDown = true): array
	{
		$sKey = $bDown ? 'sQueryDown' : 'sQueryUp';
		foreach ($aQueries as $sName => $aInfo) {
			$sTarget = isset($aInfo[$sKey]) && is_string($aInfo[$sKey]) ? self::targetOf($aInfo[$sKey]) : '';
			$sDefinedIn = isset($aInfo['sDefinedInClass']) && is_string($aInfo['sDefinedInClass']) ? $aInfo['sDefinedInClass'] : '';

			if ($sTarget === '' || ExclusionPolicy::ExcludesClass($sTarget) || ($sDefinedIn !== '' && ExclusionPolicy::ExcludesClass($sDefinedIn))) {
				unset($aQueries[$sName]);
			}
		}

		return $aQueries;
	}

	/**
	 * The class a relation query selects, as iTop's own parser reads it: in whatever form the query is written
	 * (`SELECT X AS x`, `SELECT x FROM X AS x`, a join), with its `:this->id` placeholders left unbound. Empty when the query
	 * cannot be parsed or selects no class the datamodel has, which the caller treats as unreadable.
	 */
	private static function targetOf(string $sOql): string
	{
		try {
			$sClass = (string)\DBObjectSearch::FromOQL($sOql)->GetClass();
		} catch (Throwable $e) {
			return '';
		}

		return MetaModel::IsValidClass($sClass) ? $sClass : '';
	}

	/**
	 * Whether the object is a file filed under an object of an excluded class:
	 * an Attachment names its host by class and id, not by a key that
	 * {@see ExclusionPolicy::ExcludesAttribute()} could follow.
	 */
	public static function IsFiledUnderExcluded(\DBObject $oObject): bool
	{
		if (!ExclusionPolicy::IsActive() || !is_a($oObject, 'Attachment')) {
			return false;
		}

		try {
			return ExclusionPolicy::ExcludesClass((string)$oObject->Get('item_class'));
		} catch (Throwable $e) {
			return true;
		}
	}

	/**
	 * The search without the rows of an excluded subclass.
	 *
	 * @psalm-suppress InvalidReturnType
	 * @psalm-suppress InvalidReturnStatement
	 */
	public static function Narrowed(\DBSearch|\DBObjectSearch $oSearch, string $sClass): \DBSearch|\DBObjectSearch
	{
		// A search over attachments leaves out those filed under an excluded class.
		if (ExclusionPolicy::IsActive() && class_exists('MetaModel') && MetaModel::IsValidClass('Attachment')
			&& in_array('attachment', array_map('strtolower', ExclusionPolicy::lineage($sClass)), true)) {
			$aHosts = [];
			foreach (ExclusionPolicy::state()['classes'] as $sExcluded) {
				$sExcluded = ExclusionSettings::canonicalClass(strtolower($sExcluded)) ?? $sExcluded;
				$aHosts[] = $sExcluded;
				foreach (MetaModel::EnumChildClasses($sExcluded, ENUM_CHILD_CLASSES_ALL) as $sChild) {
					$aHosts[] = (string)$sChild;
				}
			}
			if ($aHosts !== []) {
				$oSearch = $oSearch->Intersect(\DBObjectSearch::FromOQL(sprintf(
					'SELECT %s WHERE item_class NOT IN (%s)',
					$sClass,
					implode(', ', array_map(static fn (string $s): string => "'".$s."'", array_unique($aHosts)))
				)));
			}
		}

		$aBelow = self::ExcludedBelow($sClass);
		if ($aBelow === []) {
			return $oSearch;
		}

		$oOut = \DBObjectSearch::FromOQL(sprintf(
			'SELECT %s WHERE finalclass NOT IN (%s)',
			$sClass,
			implode(', ', array_map(static fn (string $s): string => "'".$s."'", $aBelow))
		));

		return $oSearch->Intersect($oOut);
	}

	/**
	 * Why a query is refused although every class and field it names is served:
	 * it names a class that has an excluded subclass anywhere but as the one it
	 * selects, and there the rows of the subclass cannot be told apart from the
	 * rest - a join or a sub-query on Contact would match an excluded Person.
	 * Said without naming the class: it would say there is something under it.
	 *
	 * Decided from the query as iTop parses it, not from its text (review 2026-11-18, HA-3): the
	 * text counted mentions of the class and refused at two, so one mention as a joined class or in
	 * a sub-query passed - `SELECT Organization AS o JOIN Contact AS c ON c.org_id = o.id WHERE
	 * c.email LIKE 'agatha%'` answered, with `Person` excluded, whether an excluded person's email
	 * began so. The selected class is the one thing narrowed to leave the subclass out
	 * ({@see Narrowed()}); every other mention of a class in the query - a join, a sub-query, any
	 * branch of a union - is refused when the class has an excluded subclass. A query that cannot
	 * be parsed here is refused.
	 */
	public static function OqlRefusal(string $sOql): ?string
	{
		if (!ExclusionPolicy::IsActive()) {
			return null;
		}

		$aTainted = [];
		try {
			foreach (ExclusionPolicy::state()['classes'] as $sExcluded) {
				$sExcluded = ExclusionSettings::canonicalClass(strtolower($sExcluded)) ?? $sExcluded;
				if (MetaModel::IsValidClass($sExcluded)) {
					foreach (ExclusionPolicy::lineage($sExcluded) as $sParent) {
						if (strcasecmp($sParent, $sExcluded) !== 0) {
							$aTainted[strtolower($sParent)] = true;
						}
					}
				}
			}

			if ($aTainted === []) {
				return null;
			}

			if (!class_exists('OqlInterpreter')) {
				require_once(APPROOT.'core/oql/check_oql.php');
			}
			$oQuery = (new \OqlInterpreter($sOql))->ParseQuery();

			// Each class a query mentions where it is not the selected one, in the whole parsed tree.
			foreach (self::mentionedBesidesTheSelected($oQuery) as $sClass) {
				if (isset($aTainted[strtolower($sClass)])) {
					return self::UNPROVEN_QUERY;
				}
			}
		} catch (Throwable $e) {
			return self::UNPROVEN_QUERY;
		}

		return null;
	}

	/**
	 * Every class a query names, from the query as iTop parses it: the class it returns, each joined class, the class of every
	 * sub-query at any depth and every branch of a union. The one walk both the exclusions ({@see OqlRefusal()}) and the read
	 * check of ADR 0023 stand on, so that a join or a sub-query is asked about like a selected class.
	 *
	 * Plumbing only: it decides nothing. A tool asks UserRights of each class in its own source (ADR 0014).
	 *
	 * @return array<int, string>
	 * @throws \LogicException when the query cannot be parsed; the caller has parsed it already, so it fails closed.
	 * @since 2.1.0
	 */
	public static function ClassesNamed(string $sOql): array
	{
		try {
			if (!class_exists('OqlInterpreter')) {
				require_once(APPROOT.'core/oql/check_oql.php');
			}

			return array_values(array_unique(self::allClassesOf((new \OqlInterpreter($sOql))->ParseQuery())));
		} catch (Throwable $e) {
			throw new \LogicException('A query this channel cannot read the classes of.', 0, $e);
		}
	}

	/**
	 * Whether a query the datamodel declares names something the operator excluded, so that no answer quotes it
	 * (doc/adr/0012): a class, an attribute of a class it is about, or one of the object `:this` stands for.
	 *
	 * Every word of the text is asked about, quoted values included (`finalclass IN ('Server')` names a class), against
	 * each class the query selects, joins or sub-queries and against $sThisClass. That can withhold a query that was safe
	 * to say, where one of its classes excludes a word it uses of another; it errs towards not saying. True as well when
	 * it cannot be told: a query that does not parse, or a parameter other than `:this->attribute`, which reads an object
	 * whose class the query does not give. Decided by the query, the datamodel and the setting, never by an object's
	 * values.
	 *
	 * @internal
	 * @since 2.2.0
	 */
	public static function QueryNamesExcluded(string $sOql, string $sThisClass): bool
	{
		if (!ExclusionPolicy::IsActive()) {
			return false;
		}

		try {
			if (self::readsAnUnsaidClass($sOql)) {
				return true;
			}
			$aClasses = array_unique(array_merge([$sThisClass], self::ClassesNamed($sOql)));

			preg_match_all('/\w+/', $sOql, $aWords);
			foreach (array_unique($aWords[0]) as $sWord) {
				if (ExclusionPolicy::ExcludesClass($sWord)) {
					return true;
				}
				foreach ($aClasses as $sClass) {
					if (ExclusionPolicy::ExcludesAttribute($sClass, $sWord)) {
						return true;
					}
				}
			}
		} catch (Throwable $e) {
			return true;
		}

		return false;
	}

	/** Whether the query has a parameter that is not one attribute of `:this`: `:current_contact_id`, `:this->a->b`. */
	private static function readsAnUnsaidClass(string $sOql): bool
	{
		preg_match_all('/:([\w>-]+)/', $sOql, $aParameters);
		foreach ($aParameters[1] as $sParameter) {
			if (preg_match('/^this->\w+$/', $sParameter) !== 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the query that decides which values an external key accepts reads something the operator excluded
	 * (doc/adr/0012, Amendment 6): it selects or joins an excluded class, or one that has an excluded subclass; it reads an
	 * excluded attribute in a join or a condition; or it reads `:this->attribute`, through one more key if it says so, where
	 * that attribute is excluded on $sThisClass, the class of the object the key is on. The values the key accepts then
	 * follow data this channel never serves, so no value is told from another.
	 *
	 * Decided from the query as iTop parses it, not from its words: a name that is only a value (`name = 'Team'`) reads
	 * nothing. True as well when it cannot be told, which is the other direction from {@see QueryNamesExcluded()}: a query
	 * that does not parse, an alias it does not declare, an argument that is not `:this`, a class the datamodel lacks. It
	 * is decided by the query, the datamodel and the setting, never by an object or a value.
	 *
	 * @internal
	 * @since 2.2.0
	 */
	public static function FilterReadsExcluded(string $sOql, string $sThisClass): bool
	{
		if (!ExclusionPolicy::IsActive()) {
			return false;
		}

		try {
			if (!class_exists('OqlInterpreter')) {
				require_once(APPROOT.'core/oql/check_oql.php');
			}

			return self::queryReadsExcluded((new \OqlInterpreter($sOql))->ParseQuery(), $sThisClass, []);
		} catch (Throwable $e) {
			return true;
		}
	}

	/**
	 * @param array<string, string> $aOuter The aliases of the queries around this one, which a sub-query may read.
	 *
	 * @psalm-suppress TypeDoesNotContainType
	 * @psalm-suppress RedundantCondition
	 * @psalm-suppress RedundantCast
	 */
	private static function queryReadsExcluded(\OqlQuery $oQuery, string $sThisClass, array $aOuter): bool
	{
		if ($oQuery instanceof \OqlUnionQuery) {
			foreach ($oQuery->GetQueries() as $oBranch) {
				if (self::queryReadsExcluded($oBranch, $sThisClass, $aOuter)) {
					return true;
				}
			}

			return false;
		}
		if (!$oQuery instanceof \OqlObjectQuery) {
			throw new \LogicException('A query of a kind this channel does not know.');
		}

		$sMain = (string)$oQuery->GetClassAlias();
		$aAliases = $aOuter;
		$aAliases[$sMain] = (string)$oQuery->GetClassDetails()->GetValue();
		$aJoins = (array)$oQuery->GetJoins();
		foreach ($aJoins as $oJoin) {
			$aAliases[(string)$oJoin->GetClassAlias()] = (string)$oJoin->GetClass();
		}

		foreach ($aAliases as $sClass) {
			if (!MetaModel::IsValidClass($sClass)) {
				throw new \LogicException('A class the datamodel does not have.');
			}
			// A class with an excluded subclass returns that subclass's rows: it is as much a read of what is excluded.
			if (ExclusionPolicy::ExcludesClass($sClass) || self::ExcludedBelow($sClass) !== []) {
				return true;
			}
		}

		foreach ($aJoins as $oJoin) {
			foreach ([$oJoin->GetLeftField(), $oJoin->GetRightField()] as $oField) {
				if (self::fieldIsExcluded($oField, $aAliases, $sMain)) {
					return true;
				}
			}
		}

		$oCondition = $oQuery->GetCondition();
		if (!$oCondition instanceof \Expression) {
			return false;
		}

		$bExcluded = false;
		$aNested = [];
		$oCondition->Browse(static function ($oExpression) use (&$bExcluded, &$aNested, $aAliases, $sMain, $sThisClass): void {
			if ($oExpression instanceof \FieldOqlExpression) {
				$bExcluded = $bExcluded || self::fieldIsExcluded($oExpression, $aAliases, $sMain);
			} elseif ($oExpression instanceof \VariableOqlExpression) {
				$bExcluded = $bExcluded || self::argumentIsExcluded((string)$oExpression->GetName(), $sThisClass);
			} elseif ($oExpression instanceof \NestedQueryOqlExpression) {
				$aNested[] = $oExpression->GetOQLObjectQuery();
			}
		});
		if ($bExcluded) {
			return true;
		}
		foreach ($aNested as $oNested) {
			if (self::queryReadsExcluded($oNested, $sThisClass, $aAliases)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, string> $aAliases
	 *
	 * @psalm-suppress RedundantCast
	 */
	private static function fieldIsExcluded(\FieldOqlExpression $oField, array $aAliases, string $sMain): bool
	{
		$sParent = (string)$oField->GetParent();
		$sAlias = $sParent === '' ? $sMain : $sParent;
		if (!isset($aAliases[$sAlias])) {
			throw new \LogicException('An alias the query does not declare.');
		}

		return ExclusionPolicy::ExcludesAttribute($aAliases[$sAlias], (string)$oField->GetName());
	}

	/** `:this->a` and `:this->a->b`, read on the class of the object the key is on; a plain argument reads no object. */
	private static function argumentIsExcluded(string $sName, string $sThisClass): bool
	{
		$aPath = explode('->', $sName);
		if (count($aPath) === 1) {
			return false;
		}
		if ($aPath[0] !== 'this') {
			throw new \LogicException('An object this channel cannot tell the class of.');
		}

		$sClass = $sThisClass;
		$iLast = count($aPath) - 1;
		for ($i = 1; $i <= $iLast; $i++) {
			if (ExclusionPolicy::ExcludesAttribute($sClass, $aPath[$i])) {
				return true;
			}
			if ($i < $iLast) {
				$oAttDef = MetaModel::GetAttributeDef($sClass, $aPath[$i]);
				if (!$oAttDef instanceof \AttributeExternalKey) {
					throw new \LogicException('A path through something that is not a key.');
				}
				$sClass = $oAttDef->GetTargetClass();
			}
		}

		return false;
	}

	private const UNPROVEN_QUERY ='This query cannot be checked against what this channel serves, so it is refused. Select from one class and filter on its attributes.';

	/**
	 * The classes of a parsed query other than the one it returns: joined classes, the classes of every
	 * sub-query, and every class of a union (whose rows are not narrowed branch by branch).
	 *
	 * Psalm runs with no iTop checkout (psalm.xml), so it cannot tell what the parser's classes extend.
	 *
	 * @return array<int, string>
	 * @psalm-suppress TypeDoesNotContainType
	 * @psalm-suppress RedundantCondition
	 * @psalm-suppress RedundantCast
	 */
	private static function mentionedBesidesTheSelected(\OqlQuery $oQuery): array
	{
		if ($oQuery instanceof \OqlUnionQuery) {
			$aClasses = [];
			foreach ($oQuery->GetQueries() as $oBranch) {
				$aClasses = array_merge($aClasses, self::allClassesOf($oBranch));
			}

			return $aClasses;
		}

		if (!$oQuery instanceof \OqlObjectQuery) {
			throw new \LogicException('A query of a kind this channel does not know.');
		}

		return self::classesOf($oQuery, true);
	}

	/**
	 * @return array<int, string>
	 * @psalm-suppress TypeDoesNotContainType
	 * @psalm-suppress RedundantCondition
	 * @psalm-suppress RedundantCast
	 */
	private static function allClassesOf(\OqlQuery $oQuery): array
	{
		if ($oQuery instanceof \OqlUnionQuery) {
			$aClasses = [];
			foreach ($oQuery->GetQueries() as $oBranch) {
				$aClasses = array_merge($aClasses, self::allClassesOf($oBranch));
			}

			return $aClasses;
		}
		if (!$oQuery instanceof \OqlObjectQuery) {
			throw new \LogicException('A query of a kind this channel does not know.');
		}

		return self::classesOf($oQuery, false);
	}

	/**
	 * @param bool $bLeaveSelected The query is the outermost one: the class it returns is narrowed, so it is not listed.
	 *
	 * @return array<int, string>
	 * @psalm-suppress TypeDoesNotContainType
	 * @psalm-suppress RedundantCondition
	 * @psalm-suppress RedundantCast
	 */
	private static function classesOf(\OqlObjectQuery $oQuery, bool $bLeaveSelected): array
	{
		$aSelected = [];
		foreach ((array)$oQuery->GetSelectedClasses() as $oSelected) {
			$aSelected[] = (string)$oSelected->GetValue();
		}

		$aMentions = [(string)$oQuery->GetClassAlias() => (string)$oQuery->GetClassDetails()->GetValue()];
		foreach ((array)$oQuery->GetJoins() as $oJoin) {
			$aMentions[(string)$oJoin->GetClassAlias()] = (string)$oJoin->GetClass();
		}

		$aClasses = [];
		foreach ($aMentions as $sAlias => $sClass) {
			if ($bLeaveSelected && in_array((string)$sAlias, $aSelected, true)) {
				continue;
			}
			$aClasses[] = $sClass;
		}

		$oCondition = $oQuery->GetCondition();
		if ($oCondition instanceof \Expression) {
			$aNested = [];
			$oCondition->Browse(static function ($oExpression) use (&$aNested): void {
				if ($oExpression instanceof \NestedQueryOqlExpression) {
					$aNested[] = $oExpression->GetOQLObjectQuery();
				}
			});
			foreach ($aNested as $oNested) {
				$aClasses = array_merge($aClasses, self::allClassesOf($oNested));
			}
		}

		return $aClasses;
	}
}
