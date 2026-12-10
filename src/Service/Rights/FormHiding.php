<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Rights;

use AttributeBlob;
use AttributeExternalField;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use DBObject;
use DBObjectSearch;
use DBSearch;
use Expression;
use FunctionExpression;
use MetaModel;
use ReflectionMethod;
use ReflectionObject;
use ReflectionProperty;
use ScalarExpression;
use BinaryExpression;
use Combodo\iTop\Service\Events\EventService;
use Throwable;

/**
 * Where the object's own form hides a field (doc/adr/0004, Amendment 3): a field the details page hides on an object is
 * absent from that object, and a condition, a sort or a group reads it as empty there, so a hidden value never matches.
 *
 * Two things hide a field on one object and not another. The lifecycle's flags, per state, are read from the compiled
 * datamodel on every call, so a field an administrator adds with a hidden flag is covered once installed; a query can say
 * where they hide it, so a condition is rewritten to read the field only in the states that show it
 * ({@see Guard()}). A class whose PHP decides its flags (an override of `GetAttributeFlags()`) cannot be put in a query:
 * {@see DecidedInPhp()} says so, and each object such a condition matched is asked afterwards, up to
 * {@see MostChecked()} of them (Service\Read\ShownSet).
 *
 * Asked by every route that serves a field or matches one, in its own source (doc/adr/0014).
 *
 * @api
 * @since 2.2.0
 */
final class FormHiding
{
	/** The most objects one call asks one by one: `mcp_max_objects_checked`, 5,000 unless the operator sets it. */
	public static function MostChecked(): int
	{
		return Settings::MaxObjectsChecked();
	}

	/** Where `GetAttributeFlags()` is iTop's own: a class that declares it anywhere else decides in PHP. */
	private const ITOP_OWN = ['DBObject', 'CMDBObject', 'cmdbAbstractObject'];

	/** The event iTop's own `GetAttributeFlags()` fires for more flags (EVENT_DB_SET_ATTRIBUTES_FLAGS). */
	private const FLAGS_EVENT = 'EVENT_DB_SET_ATTRIBUTES_FLAGS';

	/** @var array<string, array<string, bool|array<int, string>>> By class and attribute: per concrete class, true (always shown), false (never) or the states that show it. */
	private static array $aShown = [];

	/** @var array<string, bool> */
	private static array $aPhp = [];

	private static int $iAlias = 0;

	/**
	 * Whether the object's form hides the attribute: its flags in its state, as its class's PHP answers them, and for a
	 * field of an external key the key's too, since the field names what the key holds. A question that cannot be
	 * answered hides it.
	 */
	public static function HiddenOn(DBObject $oObject, string $sAttCode): bool
	{
		try {
			foreach (self::governing(get_class($oObject), $sAttCode) as $sCode) {
				$iFlags = (int)($oObject->IsNew() ? $oObject->GetInitialStateAttributeFlags($sCode) : $oObject->GetAttributeFlags($sCode));
				if (($iFlags & OPT_ATT_HIDDEN) === OPT_ATT_HIDDEN) {
					return true;
				}
			}

			return false;
		} catch (Throwable $e) {
			return true;
		}
	}

	/**
	 * Whether the object's form hides the attribute once a write is done: in the state the stimulus moves it to, or in the
	 * one it is in when there is no stimulus. For what a write reports, read before the state has moved.
	 */
	public static function HiddenAfter(DBObject $oObject, string $sAttCode, string $sStimulus = ''): bool
	{
		if ($sStimulus === '') {
			return self::HiddenOn($oObject, $sAttCode);
		}
		try {
			$sClass = get_class($oObject);
			$sTarget = (string)(MetaModel::EnumTransitions($sClass, $oObject->GetState())[$sStimulus]['target_state'] ?? '');
			if ($sTarget === '') {
				return self::HiddenOn($oObject, $sAttCode);
			}
			foreach (self::governing($sClass, $sAttCode) as $sCode) {
				$aReasons = [];
				if (((int)$oObject->GetAttributeFlags($sCode, $aReasons, $sTarget) & OPT_ATT_HIDDEN) === OPT_ATT_HIDDEN) {
					return true;
				}
			}

			return false;
		} catch (Throwable $e) {
			return true;
		}
	}

	/**
	 * Whether the attribute is hidden from whoever asks with this object in hand: its form hides it, and the stimulus's
	 * form, if one is named, does not ask for it (must-change or must-prompt, which show the value held). Never decided by
	 * the value, so the answer tells nothing of it.
	 *
	 * @param bool $bOffered Whether it is enough that the form may ask for a value, without showing the one held: it also
	 *                       asks for what the transition makes mandatory, while that is empty.
	 */
	public static function HiddenFromForm(DBObject $oObject, string $sAttCode, string $sStimulus = '', bool $bOffered = false): bool
	{
		if (!self::HiddenOn($oObject, $sAttCode)) {
			return false;
		}
		if ($sStimulus === '') {
			return true;
		}
		try {
			$sClass = get_class($oObject);
			$sState = (string)$oObject->GetState();
			if (!isset(MetaModel::EnumTransitions($sClass, $sState)[$sStimulus])) {
				return true;
			}
			$aAsked = MetaModel::GetTransitionAttributes($sClass, $sStimulus, $sState);
			$aCodes = self::governing($sClass, $sAttCode);
			$iAsks = OPT_ATT_MUSTCHANGE | OPT_ATT_MUSTPROMPT | ($bOffered ? OPT_ATT_MANDATORY : 0);

			// A field of a key is shown with the key.
			return ((int)($aAsked[end($aCodes)] ?? 0) & $iAsks) === 0;
		} catch (Throwable $e) {
			return true;
		}
	}

	/**
	 * Whether the class, or a concrete class below it, decides its flags in PHP, which no query can express: it has a
	 * `GetAttributeFlags()` of its own, or a listener that iTop's own one asks for more flags. Either may come from a
	 * parent class, as `Oauth2Client`'s listener does for every client below it.
	 */
	public static function DecidedInPhp(string $sClass): bool
	{
		if (!isset(self::$aPhp[$sClass])) {
			try {
				$bPhp = array_filter(self::concrete($sClass), self::leafDecidesInPhp(...)) !== [];
			} catch (Throwable $e) {
				$bPhp = true;
			}
			self::$aPhp[$sClass] = $bPhp;
		}

		return self::$aPhp[$sClass];
	}

	private static function leafDecidesInPhp(string $sLeaf): bool
	{
		$aDeclaring = [(new ReflectionMethod($sLeaf, 'GetAttributeFlags'))->getDeclaringClass()->getName()];
		if (array_diff($aDeclaring, self::ITOP_OWN) !== []) {
			return true;
		}
		// Registered for the class or a parent of it, from outside.
		if (EventService::GetListeners(self::FLAGS_EVENT, MetaModel::EnumParentClasses($sLeaf, ENUM_PARENT_CLASSES_ALL, false)) !== []) {
			return true;
		}
		// Registered by the class or a parent of it: each object holds its own list, which iTop gives no method to read.
		$oListeners = new ReflectionProperty(DBObject::class, 'aEventListeners');
		$oListeners->setAccessible(true);
		$aListeners = (array)$oListeners->getValue(MetaModel::NewObject($sLeaf));

		return ($aListeners[self::FLAGS_EVENT] ?? []) !== [];
	}

	/** Whether some state of some object of the class hides the attribute. */
	public static function MayBeHiddenByState(string $sClass, string $sAttCode): bool
	{
		foreach (self::shownStates($sClass, $sAttCode) as $mShown) {
			if ($mShown !== true) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The condition, in OQL, that holds exactly where the lifecycle shows the attribute on an object of $sClass named
	 * $sAlias; with $bShown false, exactly where it hides it. Null when it always holds.
	 */
	public static function StateCondition(string $sClass, string $sAlias, string $sAttCode, bool $bShown = true): ?string
	{
		$aShown = self::shownStates($sClass, $sAttCode);
		$bAll = true;
		foreach ($aShown as $mShown) {
			if ($mShown !== $bShown) {
				$bAll = false;
				break;
			}
		}
		if ($bAll && ($bShown || $aShown !== [])) {
			return null;
		}

		$bPolymorphic = MetaModel::IsValidAttCode($sClass, 'finalclass');
		$sOn = '`'.$sAlias.'`';
		$aWhole = [];
		$aParts = [];
		foreach ($aShown as $sLeaf => $mShown) {
			if ($mShown === $bShown) {
				$aWhole[] = $sLeaf;
				continue;
			}
			if (!is_array($mShown)) {
				continue; // the opposite everywhere: no object of it holds
			}
			$sState = (string)MetaModel::GetStateAttributeCode($sLeaf);
			$sIn = ($bShown ? 'IN' : 'NOT IN').' ('.implode(', ', array_map(self::quoted(...), $mShown)).')';
			if (MetaModel::IsValidAttCode($sClass, $sState)
				&& MetaModel::GetAttributeOrigin($sClass, $sState) === MetaModel::GetAttributeOrigin($sLeaf, $sState)) {
				$aParts[] = '('.($bPolymorphic ? "{$sOn}.`finalclass` = ".self::quoted($sLeaf).' AND ' : '')."{$sOn}.`{$sState}` {$sIn})";
			} else {
				$sInner = 'mcp_form_'.(++self::$iAlias);
				$aParts[] = "{$sOn}.`id` IN (SELECT `{$sLeaf}` AS `{$sInner}` WHERE `{$sInner}`.`{$sState}` {$sIn})";
			}
		}
		if ($aWhole !== []) {
			array_unshift($aParts, $bPolymorphic
				? "{$sOn}.`finalclass` IN (".implode(', ', array_map(self::quoted(...), $aWhole)).')'
				: "{$sOn}.`id` > 0");
		}

		return $aParts === [] ? "{$sOn}.`id` < 0" : '('.implode(' OR ', $aParts).')';
	}

	/**
	 * Rewrites a search so that no condition reads a field where the lifecycle hides it: each such field in a condition
	 * reads there as a field of its type that holds nothing ({@see EmptyValue()}), a full-text match ignores it, a join over
	 * such a key does not join, and the same in every union branch and sub-query.
	 *
	 * @return array{php: array<string, array<int, string>>, nested: bool, too_many?: string} The attributes, by alias, that
	 *         a condition reads on a class whose PHP decides what it hides, for the caller to ask of each object (none for a
	 *         union, whose branches are asked here); `nested` when a sub-query reads one on a class it does not select, where
	 *         no object can be asked; `too_many`, the class of a sub-query, or of a union's branches, that matched more than
	 *         {@see MostChecked()} such objects.
	 */
	public static function Guard(DBSearch|DBObjectSearch $oSearch): array
	{
		$aFound = ['php' => [], 'nested' => false];
		if (method_exists($oSearch, 'GetSearches')) { // a union
			$iLeft = self::MostChecked();
			foreach ($oSearch->GetSearches() as $oBranch) {
				$aBranch = self::Guard($oBranch);
				$aFound['nested'] = $aFound['nested'] || $aBranch['nested'];
				if (isset($aBranch['too_many'])) {
					$aFound['too_many'] = $aBranch['too_many'];
				}
				if ($aBranch['php'] !== [] && !$aFound['nested'] && !isset($aFound['too_many']) && !self::holdBranch($oBranch, $aBranch['php'], $iLeft)) {
					$aFound['too_many'] = (string)$oBranch->GetClass();
				}
			}

			return $aFound;
		}
		if (!is_a($oSearch, 'DBObjectSearch')) {
			return $aFound;
		}

		$aAliases = $oSearch->GetJoinedClasses();
		$aAliases[''] = $oSearch->GetClassAlias(); // a field built with no alias is the selected class's
		$oCondition = self::rewrite($oSearch->GetCriteria(), $aAliases, $aFound);
		$oSearch->ResetCondition();
		$oSearch->AddConditionExpression($oCondition);
		self::guardJoins($oSearch, $oSearch, $aFound);

		return $aFound;
	}

	/**
	 * Guards only what the caller adds to a query the portal or the datamodel wrote: that query's own conditions and joins
	 * are kept as they are, and those `$fAdd` puts on the search read as empty a field the lifecycle hides. What a class's
	 * PHP hides is still to be asked of each object ({@see DecidedInPhp()}).
	 *
	 * @param \Closure(DBSearch|DBObjectSearch): void $fAdd Adds the caller's conditions to the search it is given.
	 */
	public static function GuardAdded(DBSearch|DBObjectSearch $oSearch, \Closure $fAdd): void
	{
		if (method_exists($oSearch, 'GetSearches')) { // a union
			foreach ($oSearch->GetSearches() as $oBranch) {
				self::GuardAdded($oBranch, $fAdd);
			}

			return;
		}
		$oOwn = $oSearch->GetCriteria();
		$oSearch->ResetCondition();
		$fAdd($oSearch);

		$aAliases = $oSearch->GetJoinedClasses();
		$aAliases[''] = $oSearch->GetClassAlias();
		$aFound = ['php' => [], 'nested' => false];
		$oAdded = self::rewrite($oSearch->GetCriteria(), $aAliases, $aFound);
		$oSearch->ResetCondition();
		$oSearch->AddConditionExpression($oOwn);
		$oSearch->AddConditionExpression($oAdded);
	}

	/**
	 * Has a set that is walked object by object leave out the files its rows hold (a person's photo): asking flags needs
	 * none, and a thousand rows would bring a thousand of them. iTop reads one from the database when it is asked for.
	 * Before the first fetch.
	 */
	public static function SkipFiles(\DBObjectSet $oSet, DBSearch|DBObjectSearch $oSearch): void
	{
		$bFiles = false;
		$aLoad = [];
		foreach ($oSearch->GetSelectedClasses() as $sAlias => $sClass) {
			$aLoad[$sAlias] = [];
			foreach (MetaModel::ListAttributeDefs($sClass) as $sAttCode => $oAttDef) {
				if ($oAttDef instanceof AttributeBlob) {
					$bFiles = true;
				} else {
					$aLoad[$sAlias][] = (string)$sAttCode;
				}
			}
		}
		if ($bFiles) {
			$oSet->OptimizeColumnLoad($aLoad);
		}
	}

	/** Said when a class whose PHP decides what it hides matched more objects than one call checks. */
	public static function TooMany(string $sClass): string
	{
		return "This search matches more than ".self::MostChecked()." objects of '{$sClass}', whose fields are hidden object by object, "
			.'and only that many can be checked in one call (mcp_max_objects_checked). Narrow it with a filter.';
	}

	/** Said when a sub-query reads a field of a class whose PHP decides what it hides. */
	public static function NestedRefusal(): string
	{
		return 'A sub-query here filters on a class whose fields are hidden object by object, which a sub-query cannot check. '
			.'Join the class instead, or filter on it in a search of its own.';
	}

	/** For tests, and for a runner that serves more than one request. */
	public static function Forget(): void
	{
		self::$aShown = [];
		self::$aPhp = [];
		self::$iAlias = 0;
	}

	/** @param array{php: array<string, array<int, string>>, nested: bool} $aFound */
	private static function guardJoins(DBObjectSearch $oRoot, DBObjectSearch $oSearch, array &$aFound): void
	{
		foreach ($oSearch->GetCriteria_PointingTo() as $sKey => $aByOperator) {
			self::guardKey($oRoot, $oSearch, (string)$sKey, $aFound);
			foreach ($aByOperator as $aJoined) {
				foreach ($aJoined as $oJoined) {
					if ($oJoined instanceof DBObjectSearch) {
						self::guardJoins($oRoot, $oJoined, $aFound);
					}
				}
			}
		}
		foreach ($oSearch->GetCriteria_ReferencedBy() as $aByKey) {
			foreach ($aByKey as $sKey => $aByOperator) {
				foreach ($aByOperator as $aJoined) {
					foreach ($aJoined as $oJoined) {
						if ($oJoined instanceof DBObjectSearch) {
							self::guardKey($oRoot, $oJoined, (string)$sKey, $aFound);
							self::guardJoins($oRoot, $oJoined, $aFound);
						}
					}
				}
			}
		}
	}

	/**
	 * A join reads the key it joins on: it does not join where the key is hidden. Said on the search the whole query
	 * starts from, which names every joined alias: iTop reads no condition added to a joined search afterwards.
	 *
	 * @param array{php: array<string, array<int, string>>, nested: bool} $aFound
	 */
	private static function guardKey(DBObjectSearch $oRoot, DBObjectSearch $oSearch, string $sKey, array &$aFound): void
	{
		$sClass = $oSearch->GetClass();
		$sAlias = $oSearch->GetClassAlias();
		if (self::DecidedInPhp($sClass)) {
			$aFound['php'][$sAlias][] = $sKey;
		}
		$sCondition = self::StateCondition($sClass, $sAlias, $sKey);
		if ($sCondition !== null) {
			$oRoot->AddConditionExpression(Expression::FromOQL($sCondition));
		}
	}

	/**
	 * A union's branch that reads fields of a class whose PHP decides what it hides: its rows are asked here and the branch
	 * is narrowed to the objects that pass. The caller cannot ask them: a union returns its rows under the first branch's
	 * aliases, without the classes a branch joins, and no longer says which branch matched.
	 *
	 * @param array<string, array<int, string>> $aRead By alias, the fields the branch's conditions read.
	 * @param int                               $iLeft How many rows this call may still ask, over all branches.
	 *
	 * @return bool False when the branch matched more than that.
	 */
	private static function holdBranch(DBObjectSearch $oBranch, array $aRead, int &$iLeft): bool
	{
		$sAlias = $oBranch->GetClassAlias();
		$oWalked = $oBranch->DeepClone();
		$oWalked->SetSelectedClasses(array_values(array_unique(array_merge([$sAlias], array_map('strval', array_keys($aRead))))));
		$oSet = new \DBObjectSet($oWalked);
		self::SkipFiles($oSet, $oWalked);
		$iLeft -= $oSet->Count();
		if ($iLeft < 0) {
			return false;
		}

		$aIds = [];
		while ($aRow = $oSet->FetchAssoc()) {
			if (!($aRow[$sAlias] ?? null) instanceof DBObject) {
				continue;
			}
			foreach ($aRead as $sRead => $aCodes) {
				$oObject = $aRow[$sRead] ?? null;
				foreach ($oObject instanceof DBObject ? array_unique($aCodes) : [] as $sAttCode) {
					if (self::HiddenOn($oObject, $sAttCode)) {
						continue 3;
					}
				}
			}
			$aIds[(int)$aRow[$sAlias]->GetKey()] = true;
		}
		$oBranch->AddConditionExpression(new BinaryExpression(new \FieldExpression('id', $sAlias), 'IN', self::ids(array_keys($aIds))));

		return true;
	}

	/** @param array<int, int> $aIds */
	private static function ids(array $aIds): \ListExpression
	{
		return new \ListExpression(array_map(static fn (int $iId): ScalarExpression => new ScalarExpression($iId), $aIds === [] ? [-1] : $aIds));
	}

	/**
	 * A sub-query, guarded like the query. Where it reads a field of a class whose PHP decides what it hides, its objects
	 * are asked one by one and it is replaced by the ids of those that show every field it read, as no query can ask
	 * them; where that field is on another class of the sub-query, the call is refused (`nested`).
	 *
	 * @param array{php: array<string, array<int, string>>, nested: bool, too_many?: string} $aFound
	 */
	private static function nested(object $oExpression, array &$aFound): object
	{
		$oInner = $oExpression->GetNestedQuery();
		$aInner = self::Guard($oInner);
		if (isset($aInner['too_many'])) {
			$aFound['too_many'] = $aInner['too_many'];
		}
		if ($aInner['nested']) {
			$aFound['nested'] = true;
		}
		if ($aInner['php'] === []) {
			return $oExpression;
		}
		$sAlias = $oInner->GetClassAlias();
		if (array_keys($aInner['php']) !== [$sAlias]) {
			$aFound['nested'] = true;

			return $oExpression;
		}
		$oSet = new \DBObjectSet($oInner);
		self::SkipFiles($oSet, $oInner);
		if ($oSet->Count() > self::MostChecked()) {
			$aFound['too_many'] = $oInner->GetClass();

			return $oExpression;
		}
		$aRead = array_values(array_unique($aInner['php'][$sAlias]));
		$aIds = [];
		while ($oObject = $oSet->Fetch()) {
			foreach ($aRead as $sAttCode) {
				if (self::HiddenOn($oObject, $sAttCode)) {
					continue 2;
				}
			}
			$aIds[] = (int)$oObject->GetKey();
		}

		return self::ids($aIds);
	}

	/**
	 * @param array<string, string>                                        $aAliases
	 * @param array{php: array<string, array<int, string>>, nested: bool} $aFound
	 */
	private static function rewrite(object $oExpression, array $aAliases, array &$aFound): object
	{
		if (is_a($oExpression, 'NestedQueryExpression')) {
			return self::nested($oExpression, $aFound);
		}
		if (is_a($oExpression, 'MatchExpression')) {
			// Its left side must stay a field: the whole match holds only where the field is shown.
			$oField = $oExpression->GetLeftExpr();
			$sCondition = self::conditionFor($oField, $aAliases, $aFound);

			return $sCondition === null ? $oExpression : new BinaryExpression($oExpression, 'AND', Expression::FromOQL($sCondition));
		}
		if (is_a($oExpression, 'FieldExpression')) {
			$sCondition = self::conditionFor($oExpression, $aAliases, $aFound);

			return $sCondition === null
				? $oExpression
				: new FunctionExpression('IF', [Expression::FromOQL($sCondition), $oExpression, new ScalarExpression(self::EmptyValue($aAliases[(string)$oExpression->GetParent() ?: $aAliases['']], (string)$oExpression->GetName()))]);
		}

		// Any other node: the same node with each expression it holds rewritten.
		$oCopy = clone $oExpression;
		foreach ((new ReflectionObject($oCopy))->getProperties() as $oProperty) {
			$oProperty->setAccessible(true);
			$mValue = $oProperty->getValue($oCopy);
			if (is_a($mValue, 'Expression')) {
				$oProperty->setValue($oCopy, self::rewrite($mValue, $aAliases, $aFound));
			} elseif (is_array($mValue)) {
				$oProperty->setValue($oCopy, array_map(static fn (mixed $mItem): mixed => is_a($mItem, 'Expression') ? self::rewrite($mItem, $aAliases, $aFound) : $mItem, $mValue));
			}
		}

		return $oCopy;
	}

	/**
	 * @param array<string, string>                                        $aAliases
	 * @param array{php: array<string, array<int, string>>, nested: bool} $aFound
	 */
	private static function conditionFor(object $oField, array $aAliases, array &$aFound): ?string
	{
		$sAlias = (string)$oField->GetParent();
		if ($sAlias === '') {
			$sAlias = $aAliases[''];
		}
		$sClass = $aAliases[$sAlias] ?? null;
		$sAttCode = (string)$oField->GetName();
		if ($sClass === null || !MetaModel::IsValidAttCode($sClass, $sAttCode)) {
			return null; // id, or a name no class here has: nothing to hide
		}
		if (self::DecidedInPhp($sClass)) {
			$aFound['php'][$sAlias][] = $sAttCode;
		}

		return self::StateCondition($sClass, $sAlias, $sAttCode);
	}

	/**
	 * What a hidden field reads as: what iTop stores for that type when there is nothing, 0 for a key, '' for a text, NULL for
	 * a date or a list of values, so that "no agent" (`agent_id = 0`) finds a request whose form hides its agent (R32-3). The same for every object that
	 * hides the field, so it tells nothing of what is stored. NULL for a field read through a key, which is what iTop
	 * reads when the key is empty, and for a type whose empty value is an object.
	 */
	public static function EmptyValue(string $sClass, string $sAttCode): int|string|null
	{
		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
		if ($oAttDef instanceof AttributeExternalField) {
			return null;
		}
		$mEmpty = $oAttDef->GetNullValue();
		if (!is_int($mEmpty) && !is_string($mEmpty)) {
			return null;
		}
		// An enum's empty value is '' in PHP and NULL in its column, so the column's is asked; the first is the field itself.
		/** @var int|string|false|null $mStored */
		$mStored = current($oAttDef->GetSQLValues($mEmpty));

		return is_int($mStored) || is_string($mStored) ? $mStored : null;
	}

	/** @return array<string, bool|array<int, string>> */
	private static function shownStates(string $sClass, string $sAttCode): array
	{
		$sKey = $sClass.'|'.$sAttCode;
		if (isset(self::$aShown[$sKey])) {
			return self::$aShown[$sKey];
		}
		$aShown = [];
		foreach (self::concrete($sClass) as $sLeaf) {
			if (!MetaModel::IsValidAttCode($sLeaf, $sAttCode) || !MetaModel::HasLifecycle($sLeaf)) {
				$aShown[$sLeaf] = true;
				continue;
			}
			$aCodes = self::governing($sLeaf, $sAttCode);
			$aStates = [];
			$aAll = array_map('strval', array_keys((array)MetaModel::EnumStates($sLeaf)));
			foreach ($aAll as $sState) {
				$bHidden = false;
				foreach ($aCodes as $sCode) {
					if (((int)MetaModel::GetAttributeFlags($sLeaf, (string)$sState, $sCode) & OPT_ATT_HIDDEN) === OPT_ATT_HIDDEN) {
						$bHidden = true;
						break;
					}
				}
				if (!$bHidden) {
					$aStates[] = $sState;
				}
			}
			$aShown[$sLeaf] = count($aStates) === count($aAll) ? true : ($aStates === [] ? false : $aStates);
		}

		return self::$aShown[$sKey] = $aShown;
	}

	/** @return array<int, string> The attribute and, for a field of an external key, the key. */
	private static function governing(string $sClass, string $sAttCode): array
	{
		$aCodes = [$sAttCode];
		if (MetaModel::IsValidAttCode($sClass, $sAttCode)) {
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			if ($oAttDef instanceof AttributeExternalField) {
				$aCodes[] = (string)$oAttDef->GetKeyAttCode();
			}
		}

		return $aCodes;
	}

	/** @return array<int, string> The class and every class below it that has objects of its own. */
	private static function concrete(string $sClass): array
	{
		return array_values(array_filter(
			MetaModel::EnumChildClasses($sClass, ENUM_CHILD_CLASSES_ALL),
			static fn (string $sLeaf): bool => !MetaModel::IsAbstract($sLeaf)
		));
	}

	private static function quoted(string $sValue): string
	{
		return "'".addslashes($sValue)."'";
	}
}
