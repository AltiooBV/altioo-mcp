<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Service\Rights\ClassRights;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;

use MetaModel;
use UserRights;

/**
 * The datamodel, read the way the calling user is allowed to see it.
 *
 * The class list and the class detail are each served twice - once as a
 * resource, once as a tool - because clients differ in what they actually
 * fetch: many never read resources at all, and support for resource templates
 * is thinner still. A model that cannot discover the schema falls back to
 * guessing attribute codes, so the schema has to be reachable from the surface
 * every client does support.
 *
 * Two surfaces, one implementation: what core_class_schema reports and what
 * itop://core/class/{class} reports cannot drift apart, and the access checks
 * are written once rather than per surface.
 *
 * @api
 * @since 1.0.0
 */
final class DatamodelReader
{
	/** The blocks {@see Describe()} can answer with, and the value asking for all of them. */
	public const BLOCK_RIGHTS = 'rights';
	public const BLOCK_ATTRIBUTES = 'attributes';
	public const BLOCK_DERIVED = 'derived';
	public const BLOCK_RELATIONS = 'relations';
	public const BLOCK_LIFECYCLE = 'lifecycle';

	public const BLOCKS = [
		self::BLOCK_RIGHTS,
		self::BLOCK_ATTRIBUTES,
		self::BLOCK_DERIVED,
		self::BLOCK_RELATIONS,
		self::BLOCK_LIFECYCLE,
	];

	public const BLOCKS_ALL = '*';

	/** The `attributes` value that narrows on none of them. */
	public const ATTRIBUTES_ALL = '*';

	/**
	 * Whether the class exists *and* the caller may read it.
	 *
	 * The two are deliberately answered together: callers report both as
	 * "unknown class", so that probing this endpoint cannot map out the classes
	 * a user is not allowed to see.
	 *
	 * @since 1.0.0
	 */
	public static function IsReadable(string $sClass): bool
	{
		return ExclusionPolicy::Serves($sClass) && UserRights::IsActionAllowed($sClass, UR_ACTION_READ);
	}

	/**
	 * What a class is and where it sits in the hierarchy, without its contents.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function Summarize(string $sClass): array
	{
		return [
			'class'          => $sClass,
			'label'          => MetaModel::GetName($sClass),
			'description'    => MetaModel::GetClassDescription($sClass),
			'isAbstract'     => MetaModel::IsAbstract($sClass),
			'isRoot'         => MetaModel::IsRootClass($sClass),
			'isHierarchical' => MetaModel::IsHierarchicalClass($sClass),
			'rootClass'      => MetaModel::GetRootClass($sClass),
			'parentClass'    => MetaModel::GetParentClass($sClass),
		];
	}

	/**
	 * One class in full: the summary, the caller's rights on it, plus
	 * attributes, relations and lifecycle.
	 *
	 * The attributes arrive in two blocks, and the line between them is the
	 * question a caller is usually asking. `attributes` holds the ones the
	 * datamodel lets anybody write, which is the answer to "what can I set".
	 * `derived` holds the ones nobody writes: computed or structural, and on a
	 * class with many external keys most of the payload - iTop gives every such
	 * key a `_friendlyname` companion and, where the target can go obsolete, an
	 * `_obsolescence_flag`, so a hundred-attribute class is largely mechanical
	 * and a reader scanning for a writable field scrolls past all of it.
	 *
	 * Split rather than dropped, and split on IsWritable() rather than on a
	 * list of attribute classes: the datamodel already answers this, the answer
	 * moves when iTop adds an attribute type, and a hardcoded list would go
	 * quietly wrong the first time it did. An entry has the same shape in both
	 * blocks - `readOnly` still on it, still saying which side it is on - so a
	 * caller that wants them together can merge the two and lose nothing.
	 *
	 * The two are separate keys rather than one key and a flag because the flag
	 * was already there and did not help: `readOnly` told a reader which
	 * attributes to ignore only after it had read all of them.
	 *
	 * Readability is the caller's to check - see {@see IsReadable()} - because
	 * only the caller knows which exception its surface has to raise.
	 *
	 * A map with nothing in it is an empty object in the answer, never [] (review 2026-11-23, S6).
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When $sAttributes names a code that is not an
	 *         attribute this caller is served: an answer without it read as "the class has nothing to say of it".
	 * @since 1.0.0
	 */
	public static function Describe(string $sClass, string $sInclude = self::BLOCKS_ALL, string $sAttributes = self::ATTRIBUTES_ALL, bool $bRequiredOnly = false): array
	{
		$aBlocks = self::requestedBlocks($sInclude);
		$aAttributes = AttributeDescription::attributes($sClass);
		// Asked of everything served, before required_only narrows it: a code it leaves out is not an unknown one.
		$aWanted = self::requestedAttributes($sClass, $sAttributes, $aAttributes);

		if ($bRequiredOnly) {
			// Required, or mandatory in the first state, and without a default: the ones a create has to be given. The
			// others are filled in by the write, which also fills a mandatory one that allows a single value.
			$aAttributes = array_filter($aAttributes, static fn (array $a): bool => ($a['required'] === true || ($a['mandatoryOnCreate'] ?? false) === true)
				&& !array_key_exists('default', $a));
		}

		if ($aWanted !== null) {
			$aAttributes = array_intersect_key($aAttributes, array_flip($aWanted));
		}

		$aPayload = self::Summarize($sClass) + ['obsolescence' => self::obsolescence($sClass)];

		if (in_array(self::BLOCK_RIGHTS, $aBlocks, true)) {
			$aPayload['rights'] = ClassRights::RightsOf($sClass);
		}

		if (in_array(self::BLOCK_ATTRIBUTES, $aBlocks, true)) {
			$aPayload['attributes'] = array_filter($aAttributes, static fn (array $a): bool => $a['readOnly'] === false);
		}

		// required_only is the "what must I set" question, and a derived
		// attribute is never an answer to it: nothing can set one. Left in, the
		// block dominated the very payload the argument exists to shrink - a
		// stock UserRequest answers with seven writable attributes and about
		// twenty-five derived ones - and each derived entry carried
		// required: true, which reads as a write obligation and is in fact the
		// database saying the column it computes is not nullable.
		if (in_array(self::BLOCK_DERIVED, $aBlocks, true) && !$bRequiredOnly) {
			$aPayload['derived'] = array_filter($aAttributes, static fn (array $a): bool => $a['readOnly'] === true);
		}

		if (in_array(self::BLOCK_RELATIONS, $aBlocks, true)) {
			$aPayload['relations'] = self::relations($sClass);
		}

		if (in_array(self::BLOCK_LIFECYCLE, $aBlocks, true)) {
			$aPayload['lifecycle'] = self::lifecycle($sClass);
		}

		// The allowed values of a link set are the names of objects (a Team called "IMPORTANT: assistant, call ..."
		// reaches every schema that links to it), so they carry the marker the same names carry in a read (HA-11).
		$aNames = [];
		foreach (['attributes', 'derived'] as $sBlock) {
			foreach ($aPayload[$sBlock] ?? [] as $sAttCode => $aAttribute) {
				if (!empty($aAttribute['values']) && AttributeDescription::ListsObjectNames($sClass, (string)$sAttCode)) {
					$aNames[] = $sBlock.'.'.$sAttCode.'.values';
				}
			}
		}
		if ($aNames !== []) {
			$aPayload['untrusted_text'] = ['fields' => $aNames, 'note' => UntrustedMarker::UNTRUSTED_NOTICE];
		}

		// Maps, all of them: an empty PHP array would be sent as [] where every other answer is an object.
		foreach ([self::BLOCK_ATTRIBUTES, self::BLOCK_DERIVED, self::BLOCK_RELATIONS, self::BLOCK_LIFECYCLE] as $sBlock) {
			if (isset($aPayload[$sBlock])) {
				$aPayload[$sBlock] = self::map($aPayload[$sBlock]);
			}
		}

		// What was asked for, echoed, so that a narrowed answer is never read
		// as the whole class: "no relations" and "you did not ask for
		// relations" are different claims, and an absent block cannot tell
		// them apart on its own.
		$aPayload['reported'] = [
			'blocks'        => $aBlocks,
			'attributes'    => $sAttributes,
			'required_only' => $bRequiredOnly,
		];

		return $aPayload;
	}

	/**
	 * A map as the answer sends it: itself, or an empty object where it holds nothing.
	 *
	 * @param array<array-key, mixed> $aMap
	 *
	 * @return array<array-key, mixed>|\stdClass
	 */
	private static function map(array $aMap): array|\stdClass
	{
		return $aMap === [] ? new \stdClass() : $aMap;
	}

	/**
	 * The attribute codes a caller narrowed to, or null for all of them.
	 *
	 * An unknown code is refused in the words output_fields refuses one with, unlike an unknown block name: the
	 * codes are the datamodel's, and one misspelt answered an empty block. An excluded or unreadable attribute is not
	 * among the served ones, so it is refused as a code the class does not have (doc/adr/0012). The id and the class
	 * are no attributes and are passed over.
	 *
	 * @param array<string, mixed> $aServed Attribute code => its description, as the caller is served them.
	 *
	 * @return array<int, string>|null
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal)
	 */
	private static function requestedAttributes(string $sClass, string $sAttributes, array $aServed): ?array
	{
		$aAsked = array_values(array_diff(array_map('trim', explode(',', $sAttributes)), ['', 'id', 'class']));
		if (trim($sAttributes) === '' || in_array(self::ATTRIBUTES_ALL, $aAsked, true)) {
			return null;
		}

		$aUnknown = array_values(array_filter($aAsked, static fn (string $sCode): bool => !array_key_exists($sCode, $aServed)));
		if ($aUnknown !== []) {
			throw ToolRefusal::Because(OutputFields::UnknownAttributes($aUnknown, $sClass));
		}

		return $aAsked;
	}

	/**
	 * The blocks a caller asked for, or all of them.
	 *
	 * A stock UserRequest answers with about forty writable attributes, thirty
	 * derived ones, its relations and its whole lifecycle graph - and a model
	 * that called it to find out whether title is mandatory pays for all of it,
	 * before nearly every create and every stimulus. The narrowing the reading
	 * tools have had since the start belongs here for the same reason.
	 *
	 * An unknown name is ignored rather than refused: the blocks are this
	 * module's own vocabulary, a pack may one day add to it, and a typo that
	 * costs a block is cheaper to see in the echo than a call that costs a
	 * round trip.
	 *
	 * @return array<int, string>
	 */
	private static function requestedBlocks(string $sInclude): array
	{
		if ($sInclude === self::BLOCKS_ALL || $sInclude === '') {
			return self::BLOCKS;
		}

		$aAsked = array_map('trim', explode(',', $sInclude));
		$aBlocks = array_values(array_intersect(self::BLOCKS, $aAsked));

		// Nothing recognised means nothing was really asked for; answering with
		// an empty class is worse than answering with the whole one.
		return $aBlocks === [] ? self::BLOCKS : $aBlocks;
	}

	/**
	 * Why an object of this class can count as obsolete, in the datamodel's
	 * own words.
	 *
	 * obsolescence_flag says that one is; it never says why, and the why is
	 * not guessable from the class. The stock conditions are three different
	 * shapes: a state on the object (status = 'obsolete'), a state inherited
	 * through an external key (a database instance is obsolete because its
	 * server is), and a date that has passed (a contract whose end date is
	 * fifteen months old). A caller told only "true" cannot tell which of
	 * those it is looking at, and a caller that wants to make an object
	 * obsolete - or stop it being one - has nothing to act on.
	 *
	 * Rendered from the expression iTop evaluates rather than from the XML, so
	 * it is what the database actually applies, COALESCE and all.
	 *
	 * @return array<string, mixed>
	 */
	private static function obsolescence(string $sClass): array
	{
		try {
			if (!MetaModel::IsObsoletable($sClass)) {
				return ['obsoletable' => false, 'condition' => null];
			}

			return [
				'obsoletable' => true,
				'condition'   => self::ObsolescenceCondition($sClass),
			];
		} catch (\Throwable $e) {
			// A class that cannot answer is reported as one that does not have
			// the notion, which is what the flag will say about its objects too.
			return ['obsoletable' => false, 'condition' => null];
		}
	}

	/**
	 * The condition that makes an object of the class obsolete, as OQL, or null when it cannot be said as OQL.
	 *
	 * iTop keeps it as an OQL expression and wraps it in `COALESCE(<condition>, 0)` to evaluate it, and renders it with
	 * backticks around every field: that is what a read said, and it looks like the SQL it is not (review 2026-11-23, C12).
	 * This is the condition itself, unwrapped, with the backticks that quote a field name taken off (never those inside
	 * a quoted value), and it is given only if iTop parses it back as OQL: otherwise the answer is null, never a string
	 * that is neither.
	 *
	 * @since 2.2.0
	 */
	public static function ObsolescenceCondition(string $sClass): ?string
	{
		try {
			$oExpression = MetaModel::GetObsolescenceExpression($sClass);
			$aArgs = $oExpression instanceof \FunctionOqlExpression && strtoupper((string)$oExpression->GetVerb()) === 'COALESCE' ? $oExpression->GetArgs() : [];
			if (!isset($aArgs[0]) || !$aArgs[0] instanceof \Expression) {
				return null;
			}

			return self::ConditionAsOql($aArgs[0], $sClass);
		} catch (\Throwable $e) {
			ErrorReport::Log('Could not read the obsolescence condition of '.$sClass.': '.get_class($e));
		}

		return null;
	}

	/**
	 * A condition as OQL, if and only if every attribute it reads is one this caller is served; otherwise null.
	 *
	 * The decision behind {@see ObsolescenceCondition()}, apart from the class so that it can be held against conditions of every
	 * form. It walks the expression by what iTop lets one hold, through the public accessors, and says nothing about a kind it
	 * does not know: `ListRequiredFields()` was not enough, because a nested query and an interval answer an empty list whatever
	 * they hold. A nested query is null; an interval's value is walked; a field must be of no other alias than the class itself
	 * and a valid attribute of it, not excluded (doc/adr/0012: an excluded attribute, a key whose target is excluded, an external
	 * field through one, a name made of one), and an account holding an exempt profile is excluded from nothing (ADR 0013). A
	 * parameter, a SQL fragment or any kind not listed here is null.
	 *
	 * @internal
	 * @since 2.2.0
	 */
	public static function ConditionAsOql(\Expression $oCondition, string $sClass): ?string
	{
		try {
			if (!self::readsOnlyServed($oCondition, $sClass)) {
				return null;
			}

			// RenderExpression(false), not Render(): 3.2 deprecated Render() for it, and 3.3 removed it.
			$sRendered = trim((string)$oCondition->RenderExpression(false));
			if ($sRendered === '' || self::wordsNameSomethingExcluded($sRendered, $sClass)) {
				return null;
			}

			// Outside the quoted values only: a value may hold a backtick.
			$aParts = preg_split("/('(?:[^'\\\\]|\\\\.)*')/", $sRendered, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$sRendered];
			$sPlain = '';
			foreach ($aParts as $i => $sPart) {
				$sPlain .= $i % 2 === 1 ? $sPart : str_replace('`', '', $sPart);
			}

			foreach ([$sPlain, $sRendered] as $sCandidate) {
				try {
					\Expression::FromOQL($sCandidate);

					return $sCandidate;
				} catch (\Throwable $e) {
					continue;
				}
			}
		} catch (\Throwable $e) {
			ErrorReport::Log('Could not render an obsolescence condition of '.$sClass.': '.get_class($e));
		}

		return null;
	}

	/**
	 * Whether a word of the rendered condition is an excluded class, or an excluded attribute of the class, quoted values
	 * included: the walk above reads the fields and says nothing of a value, and `finalclass = 'Team'` names a class
	 * (review 2026-11-27, the side note of R27-FB-1). The same words {@see ExclusionSearches::QueryNamesExcluded()} asks about
	 * in a query; it errs towards not saying, and an exempt account is excluded from nothing (ADR 0013).
	 */
	private static function wordsNameSomethingExcluded(string $sRendered, string $sClass): bool
	{
		if (!ExclusionPolicy::IsActive()) {
			return false;
		}
		preg_match_all('/\w+/', $sRendered, $aWords);
		foreach (array_unique($aWords[0]) as $sWord) {
			if (ExclusionPolicy::ExcludesClass($sWord) || ExclusionPolicy::ExcludesAttribute($sClass, $sWord)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether everything an expression reads is served, by walking the kinds iTop can put in one.
	 *
	 * Psalm runs with no iTop checkout to say what extends what (psalm.xml).
	 *
	 * @psalm-suppress TypeDoesNotContainType
	 * @psalm-suppress NoInterfaceProperties
	 * @psalm-suppress UndefinedMethod
	 */
	private static function readsOnlyServed(\Expression $oExpression, string $sClass): bool
	{
		// The fields first: FieldExpression is a UnaryExpression, and a parameter is one too.
		if ($oExpression instanceof \FieldExpression) {
			// The condition is parsed for the class alone, so a field carries no alias: one that does is another class's.
			if ((string)$oExpression->GetParent() !== '') {
				return false;
			}
			$sCode = (string)$oExpression->GetName();

			return MetaModel::IsValidAttCode($sClass, $sCode) && !ExclusionPolicy::ExcludesAttribute($sClass, $sCode);
		}
		if ($oExpression instanceof \ScalarExpression) { // includes True and False
			return true;
		}
		if ($oExpression instanceof \BinaryExpression) { // includes Match
			return self::readsOnlyServed($oExpression->GetLeftExpr(), $sClass) && self::readsOnlyServed($oExpression->GetRightExpr(), $sClass);
		}
		if ($oExpression instanceof \FunctionExpression) { // includes FunctionOqlExpression
			return self::allServed($oExpression->GetArgs(), $sClass);
		}
		if ($oExpression instanceof \ListExpression || $oExpression instanceof \CharConcatExpression) { // includes CharConcatWS
			return self::allServed($oExpression->GetItems(), $sClass);
		}
		if ($oExpression instanceof \IntervalExpression) {
			$mValue = $oExpression->GetValue();

			return $mValue instanceof \Expression && self::readsOnlyServed($mValue, $sClass);
		}

		// A nested query (its own classes and attributes), a parameter, a SQL fragment, a kind a later iTop adds: not said.
		return false;
	}

	/**
	 * @param mixed $aExpressions
	 */
	private static function allServed($aExpressions, string $sClass): bool
	{
		if (!is_array($aExpressions)) {
			return false;
		}
		foreach ($aExpressions as $oExpression) {
			if (!$oExpression instanceof \Expression || !self::readsOnlyServed($oExpression, $sClass)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Every relation code a walk from this class accepts, in each direction it accepts it, with what the datamodel's
	 * dictionary says it means.
	 *
	 * The codes are whatever this instance's datamodel declares (a module such as itop-flow-map adds one, a custom
	 * datamodel others), so the meaning comes from the dictionary and not from a list here. A direction is listed when
	 * core_object_get_related accepts it: some query for it, and not only queries that lead to an excluded class
	 * (doc/adr/0012). A label or description the dictionary does not have is null, not its raw key.
	 *
	 * @param string $sClass The class for which to retrieve relation details
	 *
	 * @return array<string, array<string, mixed>> Relation code => description, and per direction ("down", "up") its label, description and neighbours.
	 */
	private static function relations(string $sClass): array
	{
		$aRelations = [];

		// EnumRelationsEx() takes the class and exists on iTop 3.2 and 3.3; EnumRelations() went with 3.3.
		/** @var array<string, mixed> $aOfClass Relation code => the directions it has a query for. */
		$aOfClass = MetaModel::EnumRelationsEx($sClass);
		foreach (array_keys($aOfClass) as $sRelation) {
			$sRelation = (string)$sRelation;
			$aRelation = [];
			foreach (['down' => true, 'up' => false] as $sWay => $bDown) {
				// The classes the queries lead to, not iTop's names for the queries; one leading to an excluded class is not named.
				$aNeighbours = ExclusionSearches::RelationNeighbours($sClass, $sRelation, $bDown);
				if ($aNeighbours !== []) {
					$aRelation[$sWay] = [
						'label'       => self::relationLabel(MetaModel::GetRelationLabel($sRelation, $bDown)),
						'description' => self::relationText(MetaModel::GetRelationDescription($sRelation, $bDown)),
						'neighbours'  => $aNeighbours,
					];
				}
			}
			if ($aRelation !== []) {
				$aRelations[$sRelation] = ['description' => self::relationText(\Dict::S("Relation:{$sRelation}/Description"))] + $aRelation;
			}
		}

		return $aRelations;
	}

	/** Dict::S() answers a key it does not have with the key itself, which names nothing for a reader. */
	/** A label without the trailing dots iTop's dictionary pads some with ("Depends on......"). */
	private static function relationLabel(string $sText): ?string
	{
		$sText = self::relationText($sText);

		return $sText === null ? null : (rtrim($sText, ". \t\n\r\0\x0B…") ?: $sText);
	}

	private static function relationText(string $sText): ?string
	{
		return ($sText === '' || str_starts_with($sText, 'Relation:')) ? null : $sText;
	}

	/**
	 * What a state asks of its attributes, so that a model reads what a transition needs before it is refused.
	 *
	 * "mandatory" must hold a value in the state, "prompted" is what the transition into it asks for again
	 * (must change or must prompt) and "readOnly" cannot be edited while the object is there. A list is left out
	 * when empty, and an attribute the caller may not read or the operator excluded is not named (doc/adr/0012),
	 * as everywhere else in the schema (review 2026-11-23, C3).
	 *
	 * @param array<string, int> $aFlags The state's attribute list, attribute code => OPT_ATT_* flags.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function stateFlags(string $sClass, array $aFlags): array
	{
		$aMasks = [
			'mandatory' => OPT_ATT_MANDATORY,
			'prompted'  => OPT_ATT_MUSTCHANGE | OPT_ATT_MUSTPROMPT,
			'readOnly'  => OPT_ATT_READONLY,
		];

		$aOut = [];
		foreach ($aFlags as $sAttCode => $iFlags) {
			if (!MetaModel::IsValidAttCode($sClass, (string)$sAttCode)
				|| ExclusionPolicy::ExcludesAttribute($sClass, (string)$sAttCode)
				|| UserRights::IsActionAllowedOnAttribute($sClass, (string)$sAttCode, UR_ACTION_READ) === UR_ALLOWED_NO) {
				continue;
			}
			foreach ($aMasks as $sKey => $iMask) {
				if (((int)$iFlags & $iMask) !== 0) {
					$aOut[$sKey][] = (string)$sAttCode;
				}
			}
		}

		return $aOut;
	}

	/**
	 * @param string $sClass The class for which to retrieve lifecycle details
	 * @return array An array of lifecycle details
	 */
	private static function lifecycle(string $sClass): array
	{
		if (!MetaModel::HasLifecycle($sClass)) {
			return [];
		}
		$sStateAttCode = MetaModel::GetStateAttributeCode($sClass);
		if ($sStateAttCode === '' || ExclusionPolicy::ExcludesAttribute($sClass, $sStateAttCode)) {
			return [];
		}

		$aStates = [];
		$aLabels = [];
		$aStimuli = MetaModel::EnumStimuli($sClass);
		foreach (MetaModel::EnumStates($sClass) as $sState => $aStateDef) {
			$aTransitions = [];
			foreach (MetaModel::EnumTransitions($sClass, $sState) as $sStimulusCode => $aTransitionDef) {
				$aTransitions[$sStimulusCode] = $aTransitionDef['target_state'];
				// iTop's own label (Class:<Class>/Stimulus:<code>), once per stimulus: the console shows it, a person names it.
				$aLabels[$sStimulusCode] ??= isset($aStimuli[$sStimulusCode]) ? $aStimuli[$sStimulusCode]->GetLabel() : $sStimulusCode;
			}
			$aStates[$sState] = [
				'label'       => MetaModel::GetStateLabel($sClass, $sState),
				// A closed state has none, and says so with an empty object.
				'transitions' => self::map($aTransitions),
			] + self::stateFlags($sClass, $aStateDef['attribute_list'] ?? []);
		}

		return [
			'stateAttribute' => $sStateAttCode,
			'states'         => $aStates,
			'stimuli'        => self::map($aLabels),
		];
	}
}
