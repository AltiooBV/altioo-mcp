<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Rights;

use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\InitialState;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;

use AttributeExternalField;
use AttributeExternalKey;
use AttributeLinkedSet;
use AttributeLinkedSetIndirect;
use MetaModel;
use Throwable;
use utils;

/**
 * What an operator has taken out of this channel (doc/adr/0012).
 *
 * `mcp_excluded_classes` and `mcp_excluded_attributes`, for everyone and in both
 * modes. An excluded class or attribute is **absent**: every site that asks
 * answers as it would for a name the datamodel does not have, because "excluded"
 * as a different answer would say which classes and attributes exist and are
 * worth hiding.
 *
 * This narrows the channel, not the account. Nothing here is an access control:
 * the same account reads the same data in the console.
 *
 * It answers the question - is this class, this attribute excluded, and is the caller exempt - and
 * reads its settings through ExclusionSettings. What the answer does to a search is
 * ExclusionSearches.
 *
 * @api
 * @since 1.3.0
 */
final class ExclusionPolicy
{
	/** @var array{key: string, classes: array<string, string>, attributes: array<string, array<string, string>>, problem: ?string, active: bool, exempt: bool, datamodel: ?string}|null */
	private static ?array $aCache = null;

	/** @var array<string, bool> Answers of {@see ExcludesAttribute()} and {@see ExcludesClass()}, for the settings in $aCache. */
	private static array $aMemo = [];

	/**
	 * Whether this call runs as an account the operator exempted (doc/adr/0013): it holds one of
	 * `mcp_exclusion_exempt_profiles`, and the call is not in portal mode. Nothing else decides it - not a
	 * token's scope, not the name the client declared, not an OAuth client - since each of those is the
	 * caller's to choose. False whenever the settings are malformed.
	 */
	public static function IsExempt(): bool
	{
		return self::state()['exempt'];
	}

	/** Whether the settings hold something that cannot be honoured: the endpoint then serves nothing. */
	public static function IsMalformed(): bool
	{
		return self::state()['problem'] !== null;
	}

	/** Why the settings cannot be honoured, or null. For the log; never for a caller. */
	public static function Problem(): ?string
	{
		return self::state()['problem'];
	}

	/** Whether anything is excluded. */
	public static function IsActive(): bool
	{
		$aState = self::state();

		return $aState['classes'] !== [] || $aState['attributes'] !== [];
	}

	/**
	 * Whether this channel serves the class at all: the datamodel has it and it
	 * is not excluded. What every class gate asks, so that an excluded class
	 * and an unknown one take the same path and give the same answer.
	 */
	public static function Serves(string $sClass): bool
	{
		return MetaModel::IsValidClass($sClass) && !self::ExcludesClass($sClass);
	}

	/**
	 * Whether the class, or one it descends from, is excluded.
	 */
	public static function ExcludesClass(string $sClass): bool
	{
		$aState = self::state();
		if ($aState['classes'] === []) {
			return false;
		}

		return self::$aMemo['c|'.$sClass] ??= (static function () use ($sClass, $aState): bool {
			foreach (self::lineage($sClass) as $sName) {
				if (isset($aState['classes'][strtolower($sName)])) {
					return true;
				}
			}

			return false;
		})();
	}

	/**
	 * Whether the attribute is excluded on this class: listed on it or on a
	 * class it descends from, or derived from something that is - an external
	 * field resolving to an excluded attribute or through an excluded key, a key
	 * or a link set pointing at an excluded class **or at a class that has an excluded
	 * subclass** (doc/adr/0012, Amendment 3), and the friendly name of a class whose
	 * name is made of one of these.
	 */
	public static function ExcludesAttribute(string $sClass, string $sAttCode): bool
	{
		if (!self::IsActive()) {
			return false;
		}

		// A row of fifty objects asks once per attribute each.
		$sKey = 'a|'.$sClass.'|'.$sAttCode;

		return self::$aMemo[$sKey] ??= self::excludes($sClass, $sAttCode, 0);
	}

	/**
	 * The attribute codes of the class that are excluded, for the sites that
	 * list attributes rather than ask about one.
	 *
	 * @return array<int, string>
	 */
	public static function ExcludedAttributes(string $sClass): array
	{
		if (!self::IsActive()) {
			return [];
		}

		$aCodes = [];
		try {
			/** @psalm-suppress InvalidCast */
			foreach (array_keys(MetaModel::ListAttributeDefs($sClass)) as $sAttCode) {
				if (self::ExcludesAttribute($sClass, (string)$sAttCode)) {
					$aCodes[] = (string)$sAttCode;
				}
			}
		} catch (Throwable $e) {
			return [];
		}

		return $aCodes;
	}

	/**
	 * Why creating a class is not possible through this channel: a field iTop
	 * requires is excluded, or one the lifecycle's first state makes mandatory
	 * (doc/adr/0004, Amendment 1), so no create could ever pass. Said without
	 * naming the field, and null when nothing stands in the way. Decided by the
	 * datamodel and the setting alone, never by what an object holds. A mandatory key whose accepted values follow what
	 * is excluded counts as an excluded field ({@see RefusalToSetKey()}).
	 */
	public static function RefusalToCreate(string $sClass): ?string
	{
		if (!self::IsActive()) {
			return null;
		}

		try {
			foreach (MetaModel::ListAttributeDefs($sClass) as $sAttCode => $oAttDef) {
				if ($oAttDef->IsWritable()
					&& ($oAttDef->IsNullAllowed() === false || InitialState::MakesMandatory($sClass, (string)$sAttCode))
					// A link set's default is an empty set, which is no value either.
					&& ($oAttDef->IsLinkSet() || in_array($oAttDef->GetDefaultValue(), ['', 0, '0', null], true))
					&& (self::ExcludesAttribute($sClass, (string)$sAttCode) || self::keyFollowsExcluded($sClass, (string)$sAttCode))) {
					return sprintf(
						"Creating %s is not possible through this channel: a field iTop requires is excluded, or follows something excluded, by '%s' or '%s'.%s",
						$sClass,
						ExclusionSettings::SETTING_CLASSES,
						ExclusionSettings::SETTING_ATTRIBUTES,
						self::consoleHint('Create it in the iTop console.')
					);
				}
			}
		} catch (Throwable $e) {
			return null;
		}

		return null;
	}

	/**
	 * Why a transition is not possible through this channel: the state it leads to, or the transition itself, makes an
	 * excluded attribute mandatory, and an answer that asked whether the attribute holds a value would tell that it
	 * exists and whether it does (doc/adr/0004, Amendment 2). Said without naming it, and null when nothing stands in the
	 * way. Decided by the datamodel and the setting alone, never by what an object holds. A mandatory key whose accepted values follow what
	 * is excluded counts as an excluded field ({@see RefusalToSetKey()}). Worded for the mode: a portal user is not sent
	 * to a console.
	 *
	 * $sOriginState is the state the transition leaves: with it, the flags the transition sets on itself, beside those
	 * of its target state, are read as well, as the console's form reads them (MetaModel::GetTransitionAttributes()).
	 * Without it only the target state's are (review 2026-11-27, session B's note, a transition's own flags).
	 *
	 * @since 2.2.0
	 */
	public static function RefusalToTransition(string $sClass, string $sStimulus, string $sTargetState, string $sOriginState = ''): ?string
	{
		if (!self::IsActive()) {
			return null;
		}

		// Nothing is caught: a lifecycle that cannot be read must not pass as one that asks for nothing excluded.
		$aStates = MetaModel::EnumStates($sClass);
		$aFlagged = $aStates[$sTargetState]['attribute_list'] ?? [];
		if ($sOriginState !== '') {
			foreach (((array)(MetaModel::EnumTransitions($sClass, $sOriginState)[$sStimulus] ?? []))['attribute_list'] ?? [] as $sAttCode => $iFlags) {
				$aFlagged[$sAttCode] = (int)($aFlagged[$sAttCode] ?? 0) | (int)$iFlags;
			}
		}
		foreach ($aFlagged as $sAttCode => $iFlags) {
			if (((int)$iFlags & OPT_ATT_MANDATORY) !== 0
				&& (self::ExcludesAttribute($sClass, (string)$sAttCode) || self::keyFollowsExcluded($sClass, (string)$sAttCode))) {
				return sprintf(
					"Stimulus '%s' cannot be applied through this channel, because the state it leads to requires a field excluded, or following something excluded, by '%s' or '%s'%s",
					$sStimulus,
					ExclusionSettings::SETTING_CLASSES,
					ExclusionSettings::SETTING_ATTRIBUTES,
					PortalMode::Current() === null ? ': apply it in the iTop console.' : '.'
				);
			}
		}

		return null;
	}

	/**
	 * Why an external key cannot be set through this channel: the query that decides which values it accepts reads
	 * something the operator excluded (doc/adr/0012, Amendment 6), so that accepting or refusing a value would tell
	 * something about data this channel never serves. Whatever the value: one sentence for a member, a non-member and an id
	 * that does not exist, naming the key and the settings and never what is excluded. Null for anything else, a key that is
	 * itself excluded included, which stays absent.
	 *
	 * Decided by the datamodel and the setting alone, from the parsed query ({@see ExclusionSearches::FilterReadsExcluded()}):
	 * it is given no object and no value, and a tool asks it before it looks at either. An exempt account (doc/adr/0013)
	 * has nothing excluded, so it is never refused. Worded for the mode: a portal user is not sent to a console.
	 *
	 * @since 2.2.0
	 */
	public static function RefusalToSetKey(string $sClass, string $sAttCode): ?string
	{
		if (!self::IsActive() || !self::keyFollowsExcluded($sClass, $sAttCode)) {
			return null;
		}

		return sprintf(
			"'%s' cannot be set through this channel, because the values it accepts follow something excluded by '%s' or '%s'%s",
			$sAttCode,
			ExclusionSettings::SETTING_CLASSES,
			ExclusionSettings::SETTING_ATTRIBUTES,
			PortalMode::Current() === null ? ': set it in the iTop console.' : '.'
		);
	}

	/**
	 * The first of the attributes a call sends that {@see RefusalToSetKey()} refuses, or null.
	 *
	 * @param array<int|string, mixed> $aAttCodes The codes the caller sent.
	 *
	 * @since 2.2.0
	 */
	public static function RefusalToSetKeys(string $sClass, array $aAttCodes): ?string
	{
		if (!self::IsActive()) {
			return null;
		}
		foreach ($aAttCodes as $mAttCode) {
			$sRefusal = is_string($mAttCode) ? self::RefusalToSetKey($sClass, $mAttCode) : null;
			if ($sRefusal !== null) {
				return $sRefusal;
			}
		}

		return null;
	}

	/**
	 * Whether the key's allowed values follow excluded data: an external key that is itself served and has a query of its
	 * own that reads something excluded, or that cannot be read.
	 */
	private static function keyFollowsExcluded(string $sClass, string $sAttCode): bool
	{
		if (!MetaModel::IsValidAttCode($sClass, $sAttCode) || self::ExcludesAttribute($sClass, $sAttCode)) {
			return false;
		}
		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
		if (!$oAttDef instanceof AttributeExternalKey) {
			return false;
		}
		$oValues = $oAttDef->GetValuesDef();
		$sFilter = $oValues !== null && method_exists($oValues, 'GetFilterExpression') ? trim((string)$oValues->GetFilterExpression()) : '';

		return $sFilter !== '' && ExclusionSearches::FilterReadsExcluded($sFilter, $sClass);
	}

	/** The sentence that sends a console user on, and nothing for a portal user, who has no console. */
	private static function consoleHint(string $sSentence): string
	{
		return PortalMode::Current() === null ? ' '.$sSentence : '';
	}

	/**
	 * Validation messages minus those that name an excluded attribute, by its
	 * code or its label on the class.
	 *
	 * @param array<int|string, string> $aIssues
	 *
	 * @return array<int, string>
	 */
	public static function WithoutExcluded(string $sClass, array $aIssues): array
	{
		$aCodes = self::ExcludedAttributes($sClass);
		if ($aCodes === []) {
			return array_values($aIssues);
		}

		$aNames = [];
		foreach ($aCodes as $sCode) {
			$aNames[] = $sCode;
			try {
				$aNames[] = (string)MetaModel::GetLabel($sClass, $sCode);
			} catch (Throwable $e) {
				// The code is still matched.
			}
		}
		$aNames = array_filter($aNames, static fn (string $s): bool => $s !== '');

		return array_values(array_filter($aIssues, static function (string $sIssue) use ($aNames): bool {
			foreach ($aNames as $sName) {
				if (stripos($sIssue, $sName) !== false) {
					return false;
				}
			}

			return true;
		}));
	}

	/**
	 * Forgets what was read, for a suite that changes the configuration between cases.
	 *
	 * Public for the tests: no promise to a tool pack, whatever the class's own tag says. A request reads its settings
	 * once, so nothing outside a test has a reason to call it.
	 *
	 * @internal
	 */
	public static function Forget(): void
	{
		self::$aCache = null;
		self::$aMemo = [];
	}

	private static function excludes(string $sClass, string $sAttCode, int $iDepth): bool
	{
		$aState = self::state();
		if ($aState['classes'] === [] && $aState['attributes'] === []) {
			return false;
		}
		if ($iDepth > 8) {
			return true; // a loop in the datamodel is not a licence to serve it
		}

		$sCode = strtolower($sAttCode);
		foreach (self::lineage($sClass) as $sName) {
			if (isset($aState['attributes'][strtolower($sName)][$sCode])) {
				return true;
			}
		}

		// The name an object is called by: derived, as it is made of attributes that may be excluded.
		if ($sCode === 'friendlyname') {
			return self::nameReachesExcluded($sClass, $iDepth);
		}

		// Listed on a subclass: a query on this class reaches the subclass's rows, and an attribute the two
		// share is the same column, so it is excluded here too. Otherwise a filter, a sort or a search
		// on UserRequest.caller_id is one on Ticket.caller_id, which would not be.
		foreach ($aState['attributes'] as $sListed => $aCodes) {
			if (isset($aCodes[$sCode])
				&& in_array(strtolower($sClass), array_map('strtolower', self::lineage(ExclusionSettings::canonicalClass((string)$sListed) ?? (string)$sListed)), true)) {
				return true;
			}
		}

		try {
			if (!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
				return false;
			}
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);

			if ($oAttDef instanceof AttributeExternalField) {
				return self::excludes($sClass, $oAttDef->GetKeyAttCode(), $iDepth + 1)
					|| self::holdsExcluded($oAttDef->GetTargetClass())
					|| self::excludes($oAttDef->GetTargetClass(), $oAttDef->GetExtAttCode(), $iDepth + 1);
			}
			if ($oAttDef instanceof AttributeExternalKey) {
				return self::holdsExcluded($oAttDef->GetTargetClass());
			}
			if ($oAttDef instanceof AttributeLinkedSet) {
				$sLinked = $oAttDef->GetLinkedClass();
				if (self::holdsExcluded($sLinked)) {
					return true;
				}
				/** @psalm-suppress TypeDoesNotContainType */
				if ($oAttDef instanceof AttributeLinkedSetIndirect) {
					$oToRemote = MetaModel::GetAttributeDef($sLinked, $oAttDef->GetExtKeyToRemote());

					return $oToRemote instanceof AttributeExternalKey && self::holdsExcluded($oToRemote->GetTargetClass());
				}

				return false;
			}
		} catch (Throwable $e) {
			// A datamodel that cannot be walked is not one to serve.
			return true;
		}

		return false;
	}

	/**
	 * Whether a query on the class can return a row of an excluded class: the class is excluded, or
	 * one it is the parent of is (doc/adr/0012, Amendment 3).
	 *
	 * A key typed on `Contact` holds the id of a `Person`, and a link set to `Contact` the rows of
	 * one, so what such a key or set shows is the excluded object whatever class it declares. The
	 * whole attribute is excluded rather than narrowed row by row, as an attribute listed on a
	 * class is on its parents.
	 */
	private static function holdsExcluded(string $sClass): bool
	{
		$aState = self::state();
		if ($aState['classes'] === []) {
			return false;
		}

		return self::$aMemo['h|'.$sClass] ??= (static function () use ($sClass, $aState): bool {
			if (self::ExcludesClass($sClass)) {
				return true;
			}
			try {
				foreach ($aState['classes'] as $sListed) {
					$sListed = ExclusionSettings::canonicalClass(strtolower($sListed)) ?? $sListed;
					if (MetaModel::IsValidClass($sListed)
						&& in_array(strtolower($sClass), array_map('strtolower', self::lineage($sListed)), true)) {
						return true;
					}
				}
			} catch (Throwable $e) {
				return true; // a datamodel that cannot be walked is not one to serve
			}

			return false;
		})();
	}

	/**
	 * Whether what the class is called by reaches an excluded attribute, so that it is not served: its
	 * short or its complementary friendly name is made of one (an external field through an excluded key,
	 * as the link between a contact and a ticket is named by the contact), on the class or on a served
	 * class below it, whose rows a query on this one returns and names by their own.
	 *
	 * Derived, so that it never makes the settings malformed: only an attribute the operator listed is
	 * checked against the friendly name when they are read, and that stays so.
	 */
	private static function nameReachesExcluded(string $sClass, int $iDepth): bool
	{
		if ($iDepth > 8) {
			return true;
		}

		return self::$aMemo['f|'.$sClass] ??= (static function () use ($sClass, $iDepth): bool {
			try {
				$aOn = [$sClass];
				foreach (MetaModel::EnumChildClasses($sClass, ENUM_CHILD_CLASSES_ALL) as $sChild) {
					$aOn[] = (string)$sChild;
				}
				foreach ($aOn as $sOn) {
					if ($sOn !== $sClass && self::ExcludesClass($sOn)) {
						continue; // its rows are not in the answer, so neither is their name
					}
					foreach (ExclusionSettings::NameAttributes($sOn) as $sCode) {
						if (self::excludes($sOn, $sCode, $iDepth + 1)) {
							return true;
						}
					}
				}
			} catch (Throwable $e) {
				return true;
			}

			return false;
		})();
	}

	/**
	 * The class and every class above it, by the datamodel.
	 *
	 * @return array<int, string>
	 */
	public static function lineage(string $sClass): array
	{
		$aLineage = [$sClass];
		try {
			if (class_exists('MetaModel') && MetaModel::IsValidClass($sClass)) {
				foreach (MetaModel::EnumParentClasses($sClass, ENUM_PARENT_CLASSES_ALL) as $sParent) {
					$aLineage[] = (string)$sParent;
				}
			}
		} catch (Throwable $e) {
			// Just the name, then.
		}

		return $aLineage;
	}

	/**
	 * @return array{key: string, classes: array<string, string>, attributes: array<string, array<string, string>>, problem: ?string, active: bool, exempt: bool, datamodel: ?string}
	 */
	public static function state(): array
	{
		$oConfig = utils::GetConfig();
		$mClasses = $oConfig->GetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_CLASSES, []);
		$mAttributes = $oConfig->GetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_ATTRIBUTES, []);
		$mExempt = $oConfig->GetModuleSetting(MCPModule::MODULE_NAME, ExclusionSettings::SETTING_EXEMPT_PROFILES, []);
		// Who is asking is part of the answer: the real user (the account that authenticated, not the one it
		// acts as), and whether this is portal mode, which is never exempt.
		$sKey = md5(serialize([$mClasses, $mAttributes, $mExempt, self::asking()]));

		if (self::$aCache !== null && self::$aCache['key'] === $sKey) {
			return self::$aCache;
		}
		self::$aMemo = [];

		$aParsed = ExclusionSettings::Parse($mClasses, $mAttributes);
		$sProblem = $aParsed['problem'] ?? ExclusionSettings::datamodelProblem($aParsed['classes'], $aParsed['attributes']);

		// A profile that does not exist, or a setting that is no list, is a problem for everyone and not an
		// exemption for anyone: a typo must never exempt everybody.
		$aExempt = ExclusionSettings::ParseExempt($mExempt);
		$sProblem ??= $aExempt['problem'] ?? ExclusionSettings::exemptProfilesProblem($aExempt['profiles']);

		if ($sProblem !== null) {
			ErrorReport::Log("Itop configuration parameter for exclusions: {$sProblem}. Nothing is served to anyone until it is corrected.");

			return self::$aCache = ['classes' => [], 'attributes' => [], 'problem' => $sProblem, 'key' => $sKey, 'active' => false, 'exempt' => false, 'datamodel' => null];
		}

		$bExempt = $aExempt['profiles'] !== [] && ExclusionSettings::holdsOneOf($aExempt['profiles']);
		if ($bExempt) {
			// The whole exemption: what is excluded is served, every class and every attribute.
			$aParsed = ['classes' => [], 'attributes' => [], 'problem' => null];
		}

		return self::$aCache = $aParsed + [
			'key'       => $sKey,
			'active'    => $aParsed['classes'] !== [] || $aParsed['attributes'] !== [],
			'exempt'    => $bExempt,
			'datamodel' => null,
		];
	}

	/** Who is asking, as the cache key sees it: the real user's key, and the portal when there is one. */
	private static function asking(): string
	{
		try {
			$sPortal = class_exists(PortalMode::class) ? (string)PortalMode::Current() : '';
			// As the audit row and the change log name the actor: the real user under impersonation, the user otherwise.
			$iUser = class_exists('CMDBChange') ? (int)\CMDBChange::GetCurrentUserId() : 0;
		} catch (Throwable $e) {
			return 'unknown';
		}

		return $iUser.'|'.$sPortal;
	}

}
