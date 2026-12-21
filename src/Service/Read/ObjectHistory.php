<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Audit\ReadSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use AttributeCaseLog;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use DBSearch;
use MetaModel;
use UserRights;

/**
 * What iTop recorded happening to an object, read as this caller may read it.
 *
 * iTop keeps no creation or update stamp on an object: DBObject declares
 * neither, so the only record that a ticket was opened on Tuesday by whom is
 * the change log. CMDBChangeOp carries objclass and objkey with an index on
 * the pair, and pulls date, userinfo and user_id through its change key as
 * external fields - so who and when are columns on the row and no join has to
 * be written by hand.
 *
 * Two things make this a helper rather than an OQL query a model writes.
 *
 * The first is that the log does not normalise itself. oldvalue and newvalue
 * live on CMDBChangeOpSetAttributeScalar; text, long text, HTML, case logs,
 * blobs and link sets each record differently or record only that they
 * changed. A model querying the parent class gets rows with no values, and one
 * querying the scalar subclass silently misses every case-log entry - which on
 * a ticket is most of what anyone wants to see. Every row is reported here,
 * with the values where the subclass has them and the operation named where it
 * does not, so "nothing else changed" and "this surface cannot show what
 * changed" stay different answers.
 *
 * The second is rights. objkey is an integer column and the rows say nothing
 * about the silo the object sits in, so reaching them directly is a way round
 * both. The gate is the object, which is how the console gates it -
 * ActivityPanelHelper reads these rows for whatever object is on screen and
 * asks UserRights nothing about CMDBChangeOp - and on top of that, a row
 * naming an attribute this caller may not read is dropped. That last part is
 * stricter than the UI on purpose: the console renders a page to a person who
 * is already looking at the object, while this hands values to a model.
 *
 * A field the object's form hides now keeps its past changes here, as the
 * activity panel shows them. A case log it hides does not: the panel leaves
 * its entries out, and their text is the object's own, which a read does not
 * serve (doc/adr/0004, Amendment 8).
 *
 * Today's rights, never the rights in force when the row was written. A
 * revocation that left the old value readable would be a revocation in name
 * only.
 *
 * @api
 * @since 1.0.0
 */
final class ObjectHistory
{
	/** The log itself, which a profile grants or does not. */
	public const HISTORY_CLASS = 'CMDBChangeOp';

	/** The subclass that carries attcode, and the one to query when asked about a single attribute. */
	private const ATTRIBUTE_CLASS = 'CMDBChangeOpSetAttribute';

	/**
	 * The one operation whose value is not in the change log.
	 *
	 * It declares lastentry - an integer - and nothing else of its own, so the
	 * text of a work note is not recorded here at all. It is on the object.
	 */
	private const CASELOG_CLASS = 'CMDBChangeOpSetAttributeCaseLog';

	public const DEFAULT_LIMIT = 50;

	public const MAX_LIMIT = 500;

	/**
	 * How many objects one page may ask attribution for.
	 *
	 * Attribution is two indexed single-row reads per object - the creation
	 * row, and the newest row of any kind. Each is cheap; the number of them
	 * is what has to be bounded, so a page that asks for it is refused rather
	 * than served slowly. A caller that wants attribution for more objects
	 * pages through them.
	 */
	public const MAX_AUDIT_PAGE = 25;

	/**
	 * How much of a recorded value is reported.
	 *
	 * oldvalue and newvalue are plain strings holding whatever the attribute
	 * held, and a long text attribute puts its whole previous body in one. The
	 * ceiling is ObjectSerializer's, for the same reason it has one.
	 */
	public const MAX_VALUE_CHARS = ValueCeilings::MAX_TEXT_CHARS;

	/**
	 * How the console orders the same rows, and why.
	 *
	 * Not by date. iTop writes several CMDBChangeOp rows for one change, all
	 * carrying that change's timestamp, so a date sort leaves their order to
	 * the database - and the ActivityPanel says so where it does the same
	 * query: ordering by the id is "way much simpler and less DB CPU
	 * consuming" and it is the only one that separates rows written together.
	 */
	private const NEWEST_FIRST = ['id' => false];

	private const OLDEST_FIRST = ['id' => true];

	/**
	 * When the object was created and when it was last touched, with the user
	 * behind each.
	 *
	 * iTop stamps neither on the object, so both are read from the log: the
	 * CMDBChangeOpCreate row for the first, and the newest row of any kind for
	 * the second. Two single-row reads on the (objclass, objkey) index.
	 *
	 * Either half is null when the log has no row for it, which is a real
	 * state rather than an error - an object loaded before change tracking
	 * covered it, or created by a data load, has no creation row, and an
	 * object never modified has no operation newer than its creation.
	 *
	 * Gated by the object and by nothing else, which is how the console gates
	 * it: ActivityPanelHelper reads these rows for whatever object is on
	 * screen and asks UserRights nothing about CMDBChangeOp. A class grant
	 * checked here would make this stricter than the UI it mirrors - an
	 * instance where the ticket is visible and its "last updated by" is not.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function AttributionFor(DBObject $oObject): array
	{
		return [
			'created'      => self::firstRow($oObject, 'CMDBChangeOpCreate', self::OLDEST_FIRST),
			'last_updated' => self::firstRow($oObject, self::HISTORY_CLASS, self::NEWEST_FIRST),
		];
	}

	/**
	 * The oldest or newest recorded operation on one object, as who and when.
	 *
	 * @param array<string, bool> $aOrder self::OLDEST_FIRST or self::NEWEST_FIRST.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function firstRow(DBObject $oObject, string $sOpClass, array $aOrder): ?array
	{
		if (!MetaModel::IsValidClass($sOpClass)) {
			return null;
		}

		$oSearch = new DBObjectSearch($sOpClass);
		$oSearch->AddCondition('objclass', get_class($oObject), '=');
		$oSearch->AddCondition('objkey', (int)$oObject->GetKey(), '=');

		$oSet = new DBObjectSet($oSearch, $aOrder, [], null, 1, 0);
		$oOp = $oSet->Fetch();
		if ($oOp === null) {
			return null;
		}

		return [
			'when'    => $oOp->Get('date'),
			'who'     => $oOp->Get('userinfo'),
			'user_id' => $oOp->Get('user_id'),
		];
	}

	/**
	 * The recorded operations on one object, newest first.
	 *
	 * $oObject is the object as the caller was already allowed to read it -
	 * the object gate belongs to the tool, which is where the refusal has to
	 * be phrased. What is applied here is the attribute gate: a row naming an
	 * attribute this caller may not read is dropped whole, because which
	 * attribute changed and when is itself something the grant did not give.
	 *
	 * objclass is matched against the object's own class rather than the one
	 * the caller asked about. iTop writes get_class($this) into it, so a leaf
	 * object's rows are filed under the leaf and a query by the parent's name
	 * matches none of them.
	 *
	 * @param string $sAttCode Restrict to one attribute, or '' for every operation.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function For(DBObject $oObject, string $sAttCode = '', int $iLimit = self::DEFAULT_LIMIT, int $iOffset = 0): array
	{
		return self::read($oObject, $sAttCode, $iLimit, $iOffset, null, null);
	}

	/**
	 * {@see For()}, under a portal's rules as well: the portal decides which
	 * rows of the change log the user may read, and which attributes of the
	 * object they are shown. Every gate For() applies still applies; these
	 * only narrow it, so a row is served when both allow it. core_object_history
	 * passes the portal's bounds here, and so does a pack element served in
	 * portal mode (ADR 0017).
	 *
	 * @param \Closure(DBObjectSearch): ?DBSearch $fBound The query narrowed to what the user may read of it, null for none.
	 * @param \Closure(string): bool        $fShows Whether the user is shown that attribute of $oObject. The rows about one it hides are left out of
	 *                                      the query, so `total` counts what is returned and no more.
	 * @param (\Closure(string, int): ?string)|null $fNameOf The name of the object of a class that an id of a changed key points at, or null when the user is not
	 *                                      shown it: the entries of a key then carry `from_name` and `to_name` beside the ids, as the portal shows a name.
	 * @param (\Closure(string, int): ?string)|null $fShowsObject The class of the object the user is shown at that class and id, or null when it is not shown. The entry of a link
	 *                                      set's change names the object linked or unlinked only then, as the class it is, and an attachment's id likewise; without it the entry says
	 *                                      what happened and not to which object.
	 * @param (\Closure(): bool)|null $fShowsAttachments Whether the user is shown this object's attachments. The entry of one added or removed carries its file name only then.
	 * @param (\Closure(array<int, int>): array<int, array{tool: string, comment: string|null}>)|null $fOwnCalls The MCP calls of this account's own that wrote each of these changes, by change id: the tool, and the reason
	 *                                      the call gave. An entry carries `tool` and `comment` only where this answers for its change. The caller decides what is "own" and checks it in its own source (ADR 0014); without it
	 *                                      no entry names a tool or a reason, which are another person's words to anyone but their author.
	 *
	 * @return array<string, mixed>
	 */
	public static function Within(DBObject $oObject, \Closure $fBound, \Closure $fShows, string $sAttCode = '', int $iLimit = self::DEFAULT_LIMIT, int $iOffset = 0, ?\Closure $fNameOf = null, ?\Closure $fShowsObject = null, ?\Closure $fShowsAttachments = null, ?\Closure $fOwnCalls = null): array
	{
		return self::read($oObject, $sAttCode, $iLimit, $iOffset, $fBound, $fShows, $fNameOf, $fShowsObject, $fShowsAttachments, $fOwnCalls);
	}

	/**
	 * @param (\Closure(DBObjectSearch): ?DBSearch)|null $fBound
	 * @param (\Closure(string): bool)|null        $fShows
	 * @param (\Closure(string, int): ?string)|null $fNameOf
	 * @param (\Closure(string, int): ?string)|null $fShowsObject
	 * @param (\Closure(): bool)|null $fShowsAttachments
	 * @param (\Closure(array<int, int>): array<int, array{tool: string, comment: string|null}>)|null $fOwnCalls
	 *
	 * @return array<string, mixed>
	 */
	private static function read(DBObject $oObject, string $sAttCode, int $iLimit, int $iOffset, ?\Closure $fBound, ?\Closure $fShows, ?\Closure $fNameOf = null, ?\Closure $fShowsObject = null, ?\Closure $fShowsAttachments = null, ?\Closure $fOwnCalls = null): array
	{
		$sClass = get_class($oObject);
		$iKey = (int)$oObject->GetKey();

		// What is read is the object's history, so it is the object that is
		// noted: its change rows carry old and new values of its attributes.
		ReadSummary::Note($sClass, $iKey);

		$sQueried = $sAttCode === '' ? self::HISTORY_CLASS : self::ATTRIBUTE_CLASS;
		$oSearch = new DBObjectSearch($sQueried);
		$oSearch->AddCondition('objclass', $sClass, '=');
		$oSearch->AddCondition('objkey', $iKey, '=');
		if ($sAttCode !== '') {
			$oSearch->AddCondition('attcode', $sAttCode, '=');
		}

		// The rows about an excluded attribute are not in the query, so neither they nor the total
		// show them (doc/adr/0012). A row names its attribute only on the subclass that records one.
		$aArgs = [];
		$aExcluded = ExclusionPolicy::ExcludedAttributes($sClass);
		// The attributes a portal's form hides are left out the same way, so `total` counts the entries that are
		// returned and no more: it counted the rows it then dropped, and paging showed how many times staff had
		// touched a field the user is not shown (review 2026-11-18, RT-12).
		if ($fShows !== null) {
			foreach (MetaModel::ListAttributeDefs($sClass) as $sCode => $oAttDef) {
				if (!$fShows((string)$sCode)) {
					$aExcluded[] = (string)$sCode;
				}
			}
		}
		// A case log the object's form hides, in both modes (doc/adr/0004, Amendment 8).
		foreach (MetaModel::ListAttributeDefs($sClass) as $sCode => $oAttDef) {
			if ($oAttDef instanceof AttributeCaseLog && FormHiding::HiddenOn($oObject, (string)$sCode)) {
				$aExcluded[] = (string)$sCode;
			}
		}
		$aExcluded = array_values(array_unique($aExcluded));
		if ($aExcluded !== []) {
			$oSearch = \DBObjectSearch::FromOQL(sprintf(
				'SELECT %1$s AS o WHERE o.objclass = :class AND o.objkey = :key%2$s AND o.id NOT IN (SELECT %3$s AS a WHERE a.objclass = :class AND a.objkey = :key AND a.attcode IN (%4$s))',
				$sQueried,
				$sAttCode !== '' ? ' AND o.attcode = :att' : '',
				self::ATTRIBUTE_CLASS,
				implode(', ', array_map(static fn (string $s): string => "'".str_replace("'", '', $s)."'", $aExcluded))
			));
			$aArgs = ['class' => $sClass, 'key' => $iKey] + ($sAttCode !== '' ? ['att' => $sAttCode] : []);
		}

		$oBounded = $fBound === null ? $oSearch : $fBound($oSearch);
		$oSet = $oBounded === null ? null : new DBObjectSet($oBounded, self::NEWEST_FIRST, $aArgs, null, $iLimit, $iOffset);
		$iTotal = $oSet === null ? 0 : $oSet->Count();

		$aEntries = [];
		$oInstanceSet = null;
		$aCaseLogs = [];
		$aOrigins = [];
		while ($oSet !== null && ($oOp = $oSet->Fetch())) {
			$aEntry = self::describe($oOp);
			$sOn = $aEntry['attribute'];
			if ($sOn !== null && (($fShows !== null && !$fShows($sOn))
				|| !ObjectSerializer::MayReadAttribute($oObject, $sClass, $sOn, $oInstanceSet, false))) {
				continue;
			}

			$aEntry = self::withoutCustomFieldsValues($aEntry, $sClass);
			$aEntry = self::masked($aEntry, $sClass);
			$aEntry = self::asStored($aEntry, $sClass);
			$aEntry = self::withCaseLogEntry($aEntry, $oObject, $sClass, $aCaseLogs);
			$aEntry = self::withNames($aEntry, $sClass, $fNameOf);
			$aEntry = self::withDetails($aEntry, $oOp, $fShowsObject, $fShowsAttachments);
			$aEntry = self::withChange($aEntry, $oOp, $aOrigins);

			$aEntries[] = $aEntry;
		}
		$aEntries = self::withOwnCalls($aEntries, $fOwnCalls);

		return [
			'class'     => $sClass,
			'id'        => $iKey,
			'att_code'  => $sAttCode,
			'limit'     => $iLimit,
			'offset'    => $iOffset,
			// What the query matched. 'entries' can be shorter: a row naming an
			// attribute this caller may not read is dropped after counting, the
			// same way ObjectSerializer drops an unreadable attribute from a read.
			'total'     => $iTotal,
			// As the searches say it: a further page exists when the rows this query matched run past this one.
			'has_more'    => $iOffset + $iLimit < $iTotal,
			'next_offset' => $iOffset + $iLimit < $iTotal ? $iOffset + $iLimit : null,
			'entries'   => $aEntries,
		];
	}

	/**
	 * The change this row belongs to and how it was made (review 2026-11-23, C16).
	 *
	 * `change_id` is the key of the CMDBChange that groups the rows written together, and `origin` iTop's own word for how
	 * it was made (interactive, webservice-rest, email-processing, ...), read once per change on the page. Neither is
	 * said in portal mode, as `user_id` is not: a portal user has no use for either, and a change's key is a counter of
	 * everything done on the instance. `_change` carries the key to {@see withOwnCalls()}, which removes it.
	 *
	 * @param array<string, mixed>   $aEntry
	 * @param array<int, string|null> $aOrigins Origin by change key, read once per change; by reference.
	 *
	 * @return array<string, mixed>
	 */
	private static function withChange(array $aEntry, DBObject $oOp, array &$aOrigins): array
	{
		$iChange = MetaModel::IsValidAttCode(get_class($oOp), 'change') ? (int)$oOp->Get('change') : 0;
		$aEntry['_change'] = $iChange;
		if (PortalMode::Current() !== null) {
			$aEntry['change_id'] = null;
			$aEntry['origin'] = null;

			return $aEntry;
		}

		if ($iChange > 0 && !array_key_exists($iChange, $aOrigins)) {
			try {
				$oChange = MetaModel::GetObject('CMDBChange', $iChange, false, true);
				$sOrigin = $oChange === null ? '' : (string)$oChange->Get('origin');
				$aOrigins[$iChange] = $sOrigin === '' ? null : $sOrigin;
			} catch (\Throwable $e) {
				ErrorReport::Log('Could not read the origin of change '.$iChange.' for the history: '.get_class($e));
				$aOrigins[$iChange] = null;
			}
		}
		$aEntry['change_id'] = $iChange > 0 ? $iChange : null;
		$aEntry['origin'] = $aOrigins[$iChange] ?? null;

		return $aEntry;
	}

	/**
	 * The tool and the reason of the MCP call that wrote a change, on the entries of changes this account's own calls
	 * wrote, and on no other (review 2026-11-23, C16).
	 *
	 * Both are another person's words to everyone but their author: a tool says what an assistant did in a colleague's name, and
	 * a reason is free text. So the caller answers, in its own source (ADR 0014), for which changes are this account's own,
	 * and an entry of any other change carries neither key. The internal `_change` is removed here whatever happens.
	 *
	 * @param array<int, array<string, mixed>> $aEntries
	 * @param (\Closure(array<int, int>): array<int, array{tool: string, comment: string|null}>)|null $fOwnCalls
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function withOwnCalls(array $aEntries, ?\Closure $fOwnCalls): array
	{
		$aOwn = [];
		if ($fOwnCalls !== null && $aEntries !== []) {
			$aWanted = array_values(array_unique(array_filter(array_column($aEntries, '_change'), static fn ($i): bool => (int)$i > 0)));
			try {
				$aOwn = $aWanted === [] ? [] : $fOwnCalls(array_map('intval', $aWanted));
			} catch (\Throwable $e) {
				ErrorReport::Log('Could not read the own calls of the changes of a history page: '.get_class($e));
			}
		}

		foreach ($aEntries as $i => $aEntry) {
			$iChange = (int)($aEntry['_change'] ?? 0);
			unset($aEntries[$i]['_change']);
			if ($iChange > 0 && isset($aOwn[$iChange])) {
				$aEntries[$i]['tool'] = $aOwn[$iChange]['tool'];
				$sComment = (string)($aOwn[$iChange]['comment'] ?? '');
				if ($sComment !== '') {
					$aEntries[$i]['comment'] = mb_strlen($sComment) > self::MAX_VALUE_CHARS ? mb_substr($sComment, 0, self::MAX_VALUE_CHARS).'…' : $sComment;
				}
			}
		}

		return array_values($aEntries);
	}

	/**
	 * The name of what a changed key pointed at, where the caller gave a way to say it: the portal shows `Agent: Jane Doe`, not
	 * `agent_id: 58` (review 2026-11-18, RT-12). Beside the ids, which stay; null where the user is not shown the object.
	 *
	 * @param array<string, mixed>                   $aEntry
	 * @param (\Closure(string, int): ?string)|null $fNameOf
	 *
	 * @return array<string, mixed>
	 */
	private static function withNames(array $aEntry, string $sClass, ?\Closure $fNameOf): array
	{
		$sAttCode = (string)($aEntry['attribute'] ?? '');
		if ($fNameOf === null || $sAttCode === '' || !MetaModel::IsValidAttCode($sClass, $sAttCode)) {
			return $aEntry;
		}

		try {
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			if (!$oAttDef->IsExternalKey()) {
				return $aEntry;
			}
			$sTarget = $oAttDef->GetTargetClass();
			foreach (['from', 'to'] as $sSide) {
				$sId = $aEntry[$sSide] ?? null;
				$aEntry[$sSide.'_name'] = is_string($sId) && ctype_digit($sId) && (int)$sId > 0 ? $fNameOf($sTarget, (int)$sId) : null;
			}
		} catch (\Throwable $e) {
			ErrorReport::Log('Could not name a changed key of '.$sClass.'::'.$sAttCode.' for the history: '.get_class($e));
		}

		return $aEntry;
	}

	/**
	 * A secret does not come back through the change log either.
	 *
	 * A read masks an attribute whose type iTop marks secret - the password and
	 * encrypted types implement iAttributeNoGroupBy, and ObjectSerializer
	 * returns the mask before any conversion. The change log is a second copy
	 * of the same values and was not masked: AttributeDefinition records
	 * oldvalue and newvalue generically, and AttributePassword does not
	 * override GetChangeRecordAdditionalData(), so changing an OAuth client's
	 * secret writes the old one and the new one into a CMDBChangeOpSetAttribute
	 * row. This tool then read them back for anyone allowed the attribute.
	 *
	 * Rights were checked and sensitivity was not, which is the gap: those are
	 * different questions, and iTop answers the second by type rather than by
	 * profile. SECURITY.md is explicit that a secret in a tracked attribute is
	 * a secret in five more places; this is one of the five.
	 *
	 * The row is kept, so the history still says the attribute changed, when,
	 * and by whom - which is the part an auditor needs and the part that
	 * discloses nothing.
	 *
	 * @param array<string, mixed> $aEntry
	 *
	 * @return array<string, mixed>
	 */
	private static function masked(array $aEntry, string $sClass): array
	{
		$sAttCode = (string)($aEntry['attribute'] ?? '');
		if ($sAttCode === '') {
			return $aEntry;
		}

		try {
			if (!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
				// An attribute the datamodel no longer declares: nothing can
				// say whether it was a secret, so it is treated as one.
				$aEntry['from'] = $aEntry['from'] === null ? null : ObjectSerializer::MASK;
				$aEntry['to'] = $aEntry['to'] === null ? null : ObjectSerializer::MASK;

				return $aEntry;
			}

			if (!ObjectSerializer::IsSensitive(MetaModel::GetAttributeDef($sClass, $sAttCode), $sClass)) {
				return $aEntry;
			}
		} catch (\Throwable $e) {
			ErrorReport::Log('Could not grade '.$sClass.'::'.$sAttCode.' for the history: '.$e->getMessage());
		}

		$aEntry['from'] = $aEntry['from'] === null ? null : ObjectSerializer::MASK;
		$aEntry['to'] = $aEntry['to'] === null ? null : ObjectSerializer::MASK;

		return $aEntry;
	}

	/**
	 * A change of a custom-fields attribute says that it happened, and never what it held.
	 *
	 * Whatever class of operation recorded it, the log keeps the values of such an attribute whole: iTop's own writes the
	 * previous ones as JSON in `prevdata`, fields hidden from this user included, and a handler may record old and new text of
	 * its own. A read of the attribute is served through the handler's form, built for the object as it is now and for this
	 * user; a value the log recorded earlier cannot be put through that form, because the form decides by the object's current
	 * state and a field it shows today may not have been shown then. So the entry keeps its attribute, its date and its author, and
	 * `from` and `to` are null, as for any change whose values the log does not hold (doc/adr/0029).
	 *
	 * An attribute that is no longer in the datamodel is not asked: {@see masked()} treats it as a secret.
	 *
	 * @param array<string, mixed> $aEntry
	 *
	 * @return array<string, mixed>
	 */
	private static function withoutCustomFieldsValues(array $aEntry, string $sClass): array
	{
		$sAttCode = (string)($aEntry['attribute'] ?? '');
		if ($sAttCode === '' || !MetaModel::IsValidAttCode($sClass, $sAttCode)) {
			return $aEntry;
		}

		if (CustomFieldsView::Is(MetaModel::GetAttributeDef($sClass, $sAttCode))) {
			$aEntry['from'] = null;
			$aEntry['to'] = null;
		}

		return $aEntry;
	}

	/**
	 * `from` and `to` as a read of the attribute gives them ({@see StoredValue::OfRecorded()}): a stopwatch's deadline
	 * came out as the Unix timestamp the log holds, while the object read gave a date.
	 *
	 * @param array<string, mixed> $aEntry
	 *
	 * @return array<string, mixed>
	 */
	private static function asStored(array $aEntry, string $sClass): array
	{
		$sAttCode = (string)($aEntry['attribute'] ?? '');
		if ($sAttCode === '' || !MetaModel::IsValidAttCode($sClass, $sAttCode)) {
			return $aEntry;
		}

		$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
		foreach (['from', 'to'] as $sSide) {
			if ($aEntry[$sSide] !== ObjectSerializer::MASK) {
				$aEntry[$sSide] = StoredValue::OfRecorded($oAttDef, $aEntry[$sSide]);
			}
		}

		return $aEntry;
	}

	/**
	 * The text of a case-log entry, which the change log does not hold.
	 *
	 * CMDBChangeOpSetAttributeCaseLog declares one field of its own -
	 * lastentry, an integer - and no oldvalue or newvalue, so a row about a
	 * work note said who wrote one and when and nothing about what it said.
	 * That is not this module reading the wrong column: iTop never writes the
	 * text there. It lives in the object's own case log, which is why the
	 * console renders those entries from the object rather than from the
	 * history.
	 *
	 * So it is read from the object, which the caller has already been
	 * gated on: this runs after MayReadAttribute() has allowed the attribute,
	 * and the entry is part of that same attribute's value. One read of the
	 * case log per attribute, kept for the rest of the page.
	 *
	 * Matched on the date and the user rather than on lastentry. The index is
	 * an offset into a log that later entries push along, and an entry edited
	 * or removed leaves it pointing at somebody else's words - a wrong
	 * attribution being much worse here than a missing one, since this is the
	 * tab an auditor reads. No match answers null, as before.
	 *
	 * @param array<string, mixed>                       $aEntry
	 * @param array<string, array<int, array<string, mixed>>> $aCaseLogs Read once per attribute, by reference.
	 *
	 * @return array<string, mixed>
	 */
	private static function withCaseLogEntry(array $aEntry, DBObject $oObject, string $sClass, array &$aCaseLogs): array
	{
		if ($aEntry['operation'] !== self::CASELOG_CLASS || $aEntry['to'] !== null) {
			return $aEntry;
		}

		$sAttCode = (string)$aEntry['attribute'];
		if ($sAttCode === '') {
			return $aEntry;
		}

		try {
			if (!array_key_exists($sAttCode, $aCaseLogs)) {
				$oLog = $oObject->Get($sAttCode);
				$aCaseLogs[$sAttCode] = is_object($oLog) && method_exists($oLog, 'GetAsArray')
					? $oLog->GetAsArray()
					: [];
			}

			foreach ($aCaseLogs[$sAttCode] as $aLogEntry) {
				if (($aLogEntry['date'] ?? null) !== $aEntry['when']) {
					continue;
				}

				$mUser = $aLogEntry['user_id'] ?? null;
				if ($mUser !== null && $aEntry['user_id'] !== null && (int)$mUser !== (int)$aEntry['user_id']) {
					continue;
				}

				$sMessage = (string)($aLogEntry['message'] ?? '');
				$aEntry['to'] = mb_strlen($sMessage) > self::MAX_VALUE_CHARS
					? mb_substr($sMessage, 0, self::MAX_VALUE_CHARS).'…'
					: $sMessage;

				return $aEntry;
			}
		} catch (\Throwable $e) {
			// The row is worth reporting without its text; the history is not
			// worth losing over one entry that will not render.
			ErrorReport::Log('Could not read a case log entry for '.$sClass.'::'.$sAttCode.': '.$e->getMessage());
		}

		return $aEntry;
	}

	/**
	 * What the change log records beyond old and new value, where a class of operation has it: the object a link set's
	 * change linked or unlinked, and the file an attachment operation names (review 2026-11-23, C16).
	 *
	 * Both go through the same question the object does: the caller says whether it is shown the object (or the attachments
	 * of this one), and an entry that is not shown it says what happened and not to which. A row of a link set
	 * says `link: {type, class, id}`, a row of an attachment `attachment: {filename, id}` (the id only while the attachment
	 * exists: iTop resets it when the file is deleted). Neither is asked of a caller that gave no way to say.
	 *
	 * @param array<string, mixed>                    $aEntry
	 * @param (\Closure(string, int): ?string)|null $fShowsObject
	 * @param (\Closure(): bool)|null            $fShowsAttachments
	 *
	 * @return array<string, mixed>
	 */
	private static function withDetails(array $aEntry, DBObject $oOp, ?\Closure $fShowsObject, ?\Closure $fShowsAttachments): array
	{
		$sOpClass = get_class($oOp);

		try {
			if (is_a($sOpClass, 'CMDBChangeOpSetAttributeLinks', true) && MetaModel::IsValidAttCode($sOpClass, 'item_id')) {
				// A row that tunes a link's own attributes has no direction: it says the link changed.
				$aLink = ['type' => MetaModel::IsValidAttCode($sOpClass, 'type') ? (string)$oOp->Get('type') : 'changed'];
				$sItem = (string)$oOp->Get('item_class');
				$iItem = (int)$oOp->Get('item_id');
				$sShown = $fShowsObject !== null && $sItem !== '' && $iItem > 0 ? $fShowsObject($sItem, $iItem) : null;
				if ($sShown !== null) {
					$aLink['class'] = $sShown;
					$aLink['id'] = $iItem;
				}
				$aEntry['link'] = $aLink;
			} elseif ((is_a($sOpClass, 'CMDBChangeOpAttachmentAdded', true) || is_a($sOpClass, 'CMDBChangeOpAttachmentRemoved', true))
				&& $fShowsAttachments !== null && $fShowsAttachments()) {
				$aAttachment = ['filename' => (string)self::valueOf($oOp, $sOpClass, 'filename')];
				$iAttachment = MetaModel::IsValidAttCode($sOpClass, 'attachment_id') ? (int)$oOp->Get('attachment_id') : 0;
				if ($iAttachment > 0 && $fShowsObject !== null && $fShowsObject('Attachment', $iAttachment) !== null) {
					$aAttachment['id'] = $iAttachment;
				}
				$aEntry['attachment'] = $aAttachment;
			}
		} catch (\Throwable $e) {
			ErrorReport::Log('Could not read the details of a '.$sOpClass.' row for the history: '.get_class($e));
		}

		return $aEntry;
	}

	/**
	 * One recorded operation, flattened.
	 *
	 * The operation is named from its own class in every case, so a row this
	 * code has no special knowledge of still reports what it was. Values are
	 * read only where the subclass declares them, which is asked of the
	 * datamodel rather than from a list written here - the list of subclasses
	 * is iTop's to extend, and a pack that adds one should not turn into a row
	 * reported as an empty change.
	 *
	 * @return array<string, mixed>
	 */
	private static function describe(DBObject $oOp): array
	{
		$sOpClass = get_class($oOp);

		return [
			'when'      => $oOp->Get('date'),
			'who'       => $oOp->Get('userinfo'),
			// The raw iTop account id says nothing a portal user may use, and `who` names the person.
			'user_id'   => PortalMode::Current() !== null ? null : $oOp->Get('user_id'),
			'operation' => $sOpClass,
			'attribute' => self::valueOf($oOp, $sOpClass, 'attcode'),
			// A text, long text or HTML field records the text it had before and no new value: the previous text is
			// `from`, and `to` is null because the change log never held it (review 2026-11-23, C16).
			'from'      => self::valueOf($oOp, $sOpClass, 'oldvalue') ?? self::previousText($oOp, $sOpClass),
			'to'        => self::valueOf($oOp, $sOpClass, 'newvalue'),
		];
	}

	/**
	 * The text a text, long text or HTML field held before the change. Not a blob's `prevdata`, which is a file.
	 */
	private static function previousText(DBObject $oOp, string $sOpClass): ?string
	{
		if (!is_a($sOpClass, 'CMDBChangeOpSetAttributeText', true) && !is_a($sOpClass, 'CMDBChangeOpSetAttributeLongText', true)) {
			return null;
		}

		return self::valueOf($oOp, $sOpClass, 'prevdata');
	}

	/**
	 * One field of an operation, where its subclass has one.
	 *
	 * Asking IsValidAttCode() rather than catching: reading an attribute a
	 * class does not declare is a coding error everywhere else in iTop, and
	 * turning it into a caught exception here would hide a renamed field
	 * behind a row that simply reports nothing.
	 */
	private static function valueOf(DBObject $oOp, string $sOpClass, string $sAttCode): ?string
	{
		if (!MetaModel::IsValidAttCode($sOpClass, $sAttCode)) {
			return null;
		}

		$sValue = $oOp->Get($sAttCode);
		if ($sValue === null || $sValue === '') {
			return $sValue === null ? null : '';
		}

		$sValue = (string)$sValue;

		return mb_strlen($sValue) > self::MAX_VALUE_CHARS
			? mb_substr($sValue, 0, self::MAX_VALUE_CHARS).'…'
			: $sValue;
	}
}
