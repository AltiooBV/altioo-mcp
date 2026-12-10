<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Access;

use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Exception\MCPPortalException;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectHistory;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectGrades;
use Altioo\iTop\Extension\MCP\Service\Read\StoredValue;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use DBSearch;
use MetaModel;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * What the caller may read of objects, in the mode this request is served in.
 *
 * One tool serves both modes (doc/adr/0006-one-tool-surface-the-portal-is-a-policy.md),
 * and asks this rather than UserRights: the console's answer is UserRights on
 * the class and on the object, and the portal's is that same answer narrowed
 * by the portal's scopes, bricks and forms ({@see PortalAccess}). Nothing a
 * console read refuses is ever served in portal mode.
 *
 * Its write side holds only what a mode adds to the console's checks, which
 * stay in the write tools: on the console every refusal here is null.
 *
 * @api
 * @since 1.2.0
 */
class ObjectAccess
{
	/**
	 * How this request builds its access, when something above set one.
	 *
	 * Set by whoever puts the request in portal mode (`RequestScope::EnterPortal()`),
	 * because choosing the portal's subclass is a decision about the portal, and
	 * this base class sits below it. A factory and not an instance: the portal
	 * cannot always be read, and the refusal belongs to the first tool that asks,
	 * as it did when this class chose for itself. Static for the reason
	 * AccessPolicy::Current() is: one request per process.
	 */
	private static ?\Closure $fCurrent = null;

	/**
	 * The access of this request: the one a caller above set for it (the
	 * portal's, in portal mode), the console's when none did.
	 *
	 * Portal mode with nothing set is refused, not served the console's rules:
	 * a path that remembered the portal without entering it would otherwise
	 * give a portal user the console's reach. It fails closed, as the choice
	 * made here before 2.0 did.
	 *
	 * @throws MCPPortalException When the portal cannot be read, or portal mode was not entered; portal mode then serves nothing.
	 */
	public static function Current(): self
	{
		if (self::$fCurrent !== null) {
			return (self::$fCurrent)();
		}
		if (PortalMode::Current() !== null) {
			throw new MCPPortalException('This request is in portal mode, but its portal access was never set: nothing is served.');
		}

		return new self();
	}

	/**
	 * Sets how this request builds its access.
	 *
	 * @param \Closure(): self $fFactory
	 * @internal Request state, set and cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Remember(\Closure $fFactory): void
	{
		self::$fCurrent = $fFactory;
	}

	/**
	 * For tests, and for a runner that serves more than one request.
	 *
	 * @internal Request state, set and cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Forget(): void
	{
		self::$fCurrent = null;
	}

	/**
	 * The object, if the caller may read it; null otherwise, whether it is
	 * refused or absent, so that a refusal cannot tell that it exists.
	 *
	 * UserRights on the object before it is read, then on the class it
	 * actually is: being allowed to read the parent says nothing about the
	 * leaf, at class level or at object level.
	 */
	public function Readable(string $sClass, int $iId): ?DBObject
	{
		if (!UserRights::IsActionAllowed($sClass, UR_ACTION_READ, new DBObjectSet(ObjectQuery::ById($sClass, $iId)))) {
			return null;
		}

		$oObject = MetaModel::GetObject($sClass, $iId, false);
		if ($oObject === null) {
			return null;
		}

		$sFinalClass = get_class($oObject);
		if (ExclusionPolicy::ExcludesClass($sFinalClass) || ExclusionSearches::IsFiledUnderExcluded($oObject)) {
			return null; // an object of an excluded class, or a file filed under one, is not there (doc/adr/0012)
		}
		if ($sFinalClass !== $sClass
			&& (!UserRights::IsActionAllowed($sFinalClass, UR_ACTION_READ)
				|| !UserRights::IsActionAllowed($sFinalClass, UR_ACTION_READ, new DBObjectSet(ObjectQuery::ById($sFinalClass, $iId))))) {
			return null;
		}

		return $oObject;
	}

	/**
	 * A query narrowed to what the caller may read of it, or null for none of
	 * it. On the console the ORM applies the caller's rights to every query,
	 * so there is nothing to add.
	 *
	 * DBObjectSearch extends DBSearch; Psalm runs with no iTop checkout to say
	 * so (psalm.xml).
	 *
	 * @psalm-suppress InvalidReturnType
	 * @psalm-suppress InvalidReturnStatement
	 */
	public function Bounded(DBObjectSearch $oSearch): ?DBSearch
	{
		return $oSearch;
	}

	/**
	 * Whether the caller is shown an attribute of the object, on top of the
	 * attribute rights every read applies. On the console, every attribute
	 * that is not excluded.
	 *
	 * @return \Closure(string): bool Built once per object, asked once per attribute.
	 */
	public function ShownOf(DBObject $oObject): \Closure
	{
		$sClass = get_class($oObject);

		// Every attribute, but the ones the operator excluded (doc/adr/0012).
		return static fn (string $sAttCode): bool => !ExclusionPolicy::ExcludesAttribute($sClass, $sAttCode);
	}

	/**
	 * The rows of a link set of the object that the caller is shown, each with
	 * the attributes it is shown of it, or null when this mode serves a link set
	 * as the datamodel renders it (the console: every row, every scalar
	 * attribute the attribute rights let through, exactly as
	 * AttributeLinkedSet::GetForJSON() makes them).
	 *
	 * A row is an object of its own class or the link to one, and a mode that
	 * limits what the caller reads of objects limits it in a set too
	 * ({@see Service\Read\LinkedRows}, which asks this for every link set any
	 * tool serialises).
	 *
	 * @param int|null $iMost How many rows the caller will be told of, at most, or null for every one:
	 *                        the rows beyond it are counted and not described.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: int}|null The rows described, and how many the caller is shown in all.
	 */
	public function LinkedRows(DBObject $oObject, string $sAttCode, ?int $iMost = null): ?array
	{
		return null;
	}

	/**
	 * Completes the complete list of links a caller sends with the links this
	 * mode keeps for them, which the caller was never shown and so could not
	 * send. On the console, the children whose own form hides that they are in it.
	 *
	 * Called with the set a write is about to replace the current one with,
	 * before anything is judged or Set(): what the caller is then held to is
	 * what they changed of what they could see.
	 *
	 * @param DBObjectSet $oNewSet As RestUtils::MakeValue() made it; rows are added to it.
	 */
	public function KeepHiddenLinks(DBObject $oObject, string $sAttCode, DBObjectSet $oNewSet): void
	{
		$oAttDef = MetaModel::GetAttributeDef(get_class($oObject), $sAttCode);
		$oSet = $oObject->Get($sAttCode);
		if (!$oAttDef->IsLinkSet() || !$oSet instanceof \ormLinkSet) {
			return;
		}
		$oSet->Rewind();
		while ($oLink = $oSet->Fetch()) {
			if (!StoredValue::IsListed($oAttDef, $oLink)) {
				$oNewSet->AddObject($oLink);
			}
		}
		$oSet->Rewind();
	}

	/**
	 * The columns of each row of a link set that this mode's rows have, by the key of the stored link, with no entry for a
	 * link the caller is not shown; null when the attribute rights and the form alone decide, as on the console.
	 * A list sent back keeps what is stored in the others ({@see Service\Write\UnservedColumns}).
	 *
	 * @return array<int, array<int, string>>|null
	 *
	 * @since 2.2.0
	 */
	public function ServedRowColumns(DBObject $oObject, string $sAttCode): ?array
	{
		return null;
	}

	/**
	 * What of a write's `changes` the caller is shown. A write reports every
	 * attribute it touches, the ones iTop fills in as well as the ones named,
	 * and on the console the attribute rights already decided what each shows.
	 * On the console, all of them.
	 *
	 * @param array<string, mixed> $aChanges  As WriteOutcome::Changes() reports them.
	 * @param array<int, string>   $aSupplied The attribute codes the caller sent.
	 *
	 * @return array<string, mixed>
	 */
	public function Disclosed(DBObject $oObject, array $aChanges, array $aSupplied): array
	{
		return $aChanges;
	}

	/** Whether the caller may read what was recorded happening to objects. */
	public function ShowsHistory(): bool
	{
		return true;
	}

	/**
	 * The attributes a read of the object may report, or null for every one
	 * the attribute rights let through. On the console, null.
	 *
	 * @return array<int, string>|null
	 */
	public function VisibleFields(DBObject $oObject): ?array
	{
		return null;
	}

	/**
	 * Who created the object and who last changed it, from the change log,
	 * or null when this caller is not given it.
	 *
	 * @return array<string, mixed>|null
	 */
	public function Attribution(DBObject $oObject): ?array
	{
		return ObjectHistory::AttributionFor($oObject);
	}

	/**
	 * The write gates on the object, with 'depends' resolved where the
	 * object settles it ({@see ObjectGrades::RightsOn()}).
	 *
	 * @param DBObjectSet|null $oInstanceSet Reused across gates of one object.
	 *
	 * @return array<string, string>
	 */
	public function RightsOn(DBObject $oObject, ?DBObjectSet &$oInstanceSet): array
	{
		return ObjectGrades::RightsOn($oObject, get_class($oObject), null, $oInstanceSet);
	}

	/**
	 * The stimuli the object's current state accepts, and whether the caller
	 * may apply each ({@see ObjectGrades::StimuliOn()}); null for a class
	 * with no lifecycle.
	 *
	 * @param array<string, string> $aRights      {@see RightsOn()} for this object.
	 * @param DBObjectSet|null      $oInstanceSet Reused across gates of one object.
	 *
	 * @return array<string, mixed>|null
	 */
	public function StimuliOn(DBObject $oObject, array $aRights, ?DBObjectSet &$oInstanceSet): ?array
	{
		return ObjectGrades::StimuliOn($oObject, get_class($oObject), $aRights, $oInstanceSet);
	}

	/**
	 * What a read adds in this mode to the object's own fields. Nothing on the
	 * console, where an attachment is an object of its own.
	 *
	 * @return array<string, mixed>
	 */
	public function Extras(DBObject $oObject): array
	{
		return [];
	}

	/**
	 * The object a creation starts from, when the mode decides it; null when
	 * the caller's class decides, as on the console, where a create action
	 * means nothing.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When an action or a starting object is given on the console.
	 */
	public function Prepared(string $sAction, int $iFromId): ?DBObject
	{
		if ($sAction !== '' || $iFromId !== 0) {
			throw ToolRefusal::Because('action and from_id are a portal\'s create action, and this connection is not served in portal mode: pass class and fields.');
		}

		return null;
	}

	/**
	 * Whether this mode hides an object UserRights lets the caller read. A
	 * hidden object is answered as one that does not exist.
	 */
	public function Hides(string $sClass, int $iId): bool
	{
		return ExclusionPolicy::ExcludesClass($sClass);
	}

	/**
	 * The attributes the form of a write makes mandatory on the object as it stands: those of the lifecycle's first
	 * state for a new object, of its state otherwise (doc/adr/0004, Amendment 1). The state itself, what is not
	 * writable, what the form hides, what a data source owns and what the operator excluded (doc/adr/0012) are not
	 * among them, so no refusal made from this list names them.
	 *
	 * @param array<int, string>|null $aAmong Only these, or every attribute of the class for null.
	 *
	 * @return array<int, string>
	 *
	 * @since 2.2.0
	 */
	public function MandatoryOn(DBObject $oObject, ?array $aAmong = null): array
	{
		$sClass = get_class($oObject);
		$sStateAttCode = MetaModel::HasLifecycle($sClass) ? (string)MetaModel::GetStateAttributeCode($sClass) : '';
		$aMandatory = [];
		/** @var array<int, int|string> $aCodes */
		$aCodes = $aAmong ?? array_keys(MetaModel::ListAttributeDefs($sClass));
		foreach ($aCodes as $mCode) {
			$sAttCode = (string)$mCode;
			if ($sAttCode === $sStateAttCode || !MetaModel::IsValidAttCode($sClass, $sAttCode)
				|| ExclusionPolicy::ExcludesAttribute($sClass, $sAttCode)
				|| !MetaModel::GetAttributeDef($sClass, $sAttCode)->IsWritable()) {
				continue;
			}
			$iFlags = (int)($oObject->IsNew() ? $oObject->GetInitialStateAttributeFlags($sAttCode) : $oObject->GetAttributeFlags($sAttCode));
			if (($iFlags & OPT_ATT_MANDATORY) !== 0 && ($iFlags & (OPT_ATT_HIDDEN | OPT_ATT_SLAVE)) === 0) {
				$aMandatory[] = $sAttCode;
			}
		}

		return $aMandatory;
	}

	/**
	 * Of the attributes a transition makes mandatory (its target state's and the ones it flags itself), those this mode asks the caller to have filled
	 * before it applies the stimulus (doc/adr/0004, Amendment 2). On the console, every one given. Asked of the object
	 * before the caller's values are set, as a form is built from the object as it stands.
	 *
	 * @param array<int, string> $aAmong
	 *
	 * @return array<int, string>
	 *
	 * @since 2.2.0
	 */
	public function MandatoryForStimulus(DBObject $oObject, string $sStimulus, array $aAmong): array
	{
		return $aAmong;
	}

	/**
	 * The case logs this mode makes the caller write a new entry in before it applies a stimulus: on the console none, on
	 * the portal those its transition form flags must-change and lets the user write (a stock reopen asks for a comment).
	 * Asked of the form and not of the object: a new entry is what is asked, whatever the log already holds.
	 *
	 * @return array<int, string>
	 *
	 * @since 2.2.0
	 */
	public function MustChangeForStimulus(DBObject $oObject, string $sStimulus): array
	{
		return [];
	}

	/** Why this mode refuses a change to the object UserRights allows, or null. */
	public function RefusalToChange(DBObject $oObject): ?string
	{
		return null;
	}

	/**
	 * Whether files are read and added as objects of the class Attachment,
	 * through UserRights. True on the console. In portal mode a file is never
	 * reached that way: the portal checks the object it is attached to, and
	 * so does {@see ShownAttachment()}
	 * (doc/adr/0011-portal-mode-reads-and-adds-attachments.md).
	 */
	public function AttachmentsAreObjects(): bool
	{
		return true;
	}

	/**
	 * Whether this caller is shown the attachments of $oObject, which is whether the history of $oObject may name the
	 * files added to it or removed from it. On the console the class Attachment is the account's to read through
	 * UserRights (and is not one the operator excluded); in portal mode the portal's forms decide
	 * (doc/adr/0011-portal-mode-reads-and-adds-attachments.md).
	 *
	 * @since 2.2.0
	 */
	public function ShowsAttachmentsOf(DBObject $oObject): bool
	{
		return \MetaModel::IsValidClass('Attachment') && ExclusionPolicy::Serves('Attachment') && \UserRights::IsActionAllowed('Attachment', UR_ACTION_READ);
	}

	/**
	 * The Attachment the mode shows this caller, or null for one it does not -
	 * unknown, out of reach, or somebody's unsent draft, all alike. Meaningful
	 * only where {@see AttachmentsAreObjects()} is false.
	 */
	public function ShownAttachment(int $iId): ?DBObject
	{
		return null;
	}

	/**
	 * Why this mode refuses adding a file to the object, or null. The console's
	 * checks stay in the tool; on the console nothing is added here.
	 */
	public function RefusalToAttach(DBObject $oObject): ?string
	{
		return null;
	}

	/** Why this mode refuses a stimulus UserRights allows on the object now, or null. */
	public function RefusalToApply(DBObject $oObject, string $sStimulus): ?string
	{
		return null;
	}

	/**
	 * Why this mode refuses fields the console's form would let the caller
	 * set, or null.
	 *
	 * @param array<string, mixed> $aFields
	 * @param string               $sStimulus The transition being applied, '' for an edit.
	 */
	public function RefusalToSet(DBObject $oObject, array $aFields, string $sStimulus = ''): ?string
	{
		return null;
	}

	/**
	 * The values, once set, that point at objects this mode does not let the
	 * caller read: attribute code => why.
	 *
	 * @param array<int, string> $aAttCodes
	 *
	 * @return array<string, string>
	 */
	public function RefusalsForReach(DBObject $oObject, array $aAttCodes): array
	{
		return [];
	}
}
