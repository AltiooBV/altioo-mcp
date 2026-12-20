<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Audit\ReadSummary;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectHistory as HistoryReader;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Read\OutputFields;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Mcp\Schema\ToolAnnotations;
use AttributeCaseLog;
use CMDBChange;
use DBObjectSearch;
use DBObjectSet;
use DBSearch;
use MetaModel;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * What happened to one object, and who did it.
 *
 * The state a read reports is the current one; why it got there is in the
 * change log and nowhere else, because iTop stamps no creation or update
 * attribution on the object itself. "Why did this ticket change status" and
 * "what did the agent do yesterday" are the questions this answers, and
 * without it they are answerable in the console and not through the surface
 * the agent works on.
 *
 * Its own toolset, and deliberately not 'objects'. The log crosses silos by
 * construction - objkey is an integer and the profile grant is class-wide - so
 * an operator narrowing what this endpoint serves should be able to withhold
 * the history without withholding object reads. {@see HistoryReader} applies
 * the gates that make it safe to serve at all.
 *
 * Served in portal mode too, one tool for both: there the portal is one more
 * set of limits on top of the same gates. It shows history when a brick it
 * grants reaches the change log; the object must be one it shows the user,
 * the rows those its change-log scope holds, and the attributes those the
 * object's view form shows. Nothing a console read refuses is served.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectHistory extends AbstractMCPTool implements PortalAware
{

	public function getNamespace(): string
	{
		return 'core';
	}

	/** Who changed what, which an operator can withhold on its own. */
	public function getToolset(): string
	{
		return 'history';
	}

	protected function defaultTitle(): string
	{
		return 'Get Object History';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return self::PORTAL_DESCRIPTION;
		}

		return 'What iTop recorded happening to one object, newest first: each change\'s date, user, attribute and values before and after. This is the only place "created by" and "last updated" exist, so read it for when something was opened, who last touched it or why a value is what it is. att_code narrows to one attribute. Case-log entries are included. A text field gives its previous text as \'from\' and no \'to\'; a link set change names the object in "link", an attachment its file and id in "attachment". An entry has change_id and origin; one made by your own MCP call also has tool and comment. has_more and next_offset page on. Untracked attributes and writes outside iTop leave no record, so an empty history proves nothing.';
	}

	/** What this tool is to a portal-mode connection, which has no class schema. */
	private const PORTAL_DESCRIPTION = 'Report what iTop recorded happening to one object the portal shows this user: each change with its date, who made it, the attribute affected and the values before and after, newest first. Served when the portal shows history - core_class_list says so in "history" - and limited to the fields the object\'s view form shows. Narrow to one attribute with att_code, using the field codes core_class_schema or core_object_get report.';

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Get iTop object history',
			readOnlyHint: true,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: false,
		);
	}

	public function getInputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'class'    => [
					'type'        => 'string',
					'description' => 'iTop class name, from core_class_list.',
				],
				'id'       => [
					'type'        => 'integer',
					'description' => 'The ID of the object whose history is wanted.',
					'minimum'     => 1,
				],
				'att_code' => [
					'type'        => 'string',
					'description' => 'Restrict to one attribute, e.g. "status". Empty (the default) reports every recorded operation, including the creation.',
					'default'     => '',
				],
				'limit'    => [
					'type'        => 'integer',
					'description' => 'Maximum number of entries to return, newest first.',
					'minimum'     => 1,
					'maximum'     => HistoryReader::MAX_LIMIT,
					'default'     => HistoryReader::DEFAULT_LIMIT,
				],
				'offset'   => [
					'type'        => 'integer',
					'description' => 'Number of entries to skip, for paging through a long history.',
					'minimum'     => 0,
					'default'     => 0,
				],
			],
			'required' => ['class', 'id'],
		];
	}

	/**
	 * @param string $class The class of the object whose history is wanted, e.g. 'UserRequest'
	 * @param int $id The ID of that object
	 * @param string $att_code Optional attribute code to restrict the history to, e.g. 'status'
	 * @param int $limit Maximum number of entries to return (default 50, max 500)
	 * @param int $offset Number of entries to skip for paging
	 * @return mixed An array containing the class, the id, the attribute asked about, the paging, the number of recorded operations and the entries themselves
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown, if the object is not found, or if the attribute is not one the class declares.
	 */
	public static function execute(
		string $class,
		int    $id,
		string $att_code = '',
		int    $limit = HistoryReader::DEFAULT_LIMIT,
		int    $offset = 0,
	): mixed
	{
		if ($id < 1) {
			throw ToolRefusal::Because("Invalid ID '{$id}'.");
		}
		if ($limit < 1 || $limit > HistoryReader::MAX_LIMIT) {
			throw ToolRefusal::Because('Invalid limit. Please specify a limit between 1 and '.HistoryReader::MAX_LIMIT.'.');
		}
		if ($offset < 0) {
			throw ToolRefusal::Because('Invalid offset. Please specify a non-negative offset.');
		}

		if (!ExclusionPolicy::Serves($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		$oAccess = self::portalRefusal(static fn () => ObjectAccess::Current());

		// The portal's refusal first, so that it is phrased as the portal's.
		if (!$oAccess->ShowsHistory()) {
			throw ToolRefusal::Because('The portal shows no history. Call core_class_list for what it offers.');
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}

		// The object gate before the log is read, so that a history request
		// cannot report the existence of something a plain read would deny.
		$oObject = $oAccess->Readable($class, $id) ?? throw ToolRefusal::Because("Object {$class}::{$id} not found.");
		$sFinalClass = get_class($oObject);

		$fShows = self::portalRefusal(static fn () => $oAccess->ShownOf($oObject));

		// A field the portal hides is answered as a code the class lacks, so
		// this cannot map out what the portal withholds.
		$sAttCode = trim($att_code);
		if ($sAttCode !== '' && (!MetaModel::IsValidAttCode($sFinalClass, $sAttCode) || !$fShows($sAttCode))) {
			throw ToolRefusal::Because(OutputFields::UnknownAttributes([$sAttCode], $sFinalClass));
		}
		// So is a case log the object's form hides: its text is the object's own (doc/adr/0004, Amendment 8).
		if ($sAttCode !== '' && MetaModel::GetAttributeDef($sFinalClass, $sAttCode) instanceof AttributeCaseLog && FormHiding::HiddenOn($oObject, $sAttCode)) {
			throw ToolRefusal::Because(OutputFields::UnknownAttributes([$sAttCode], $sFinalClass));
		}

		$aHistory = HistoryReader::Within(
			$oObject,
			static fn (DBObjectSearch $oSearch): ?DBSearch => $oAccess->Bounded($oSearch),
			$fShows,
			$sAttCode,
			$limit,
			$offset,
			// In the portal, the name of a key's old and new target where the user is shown the object, as the portal
			// says it; the console's caller reads the object itself.
			PortalMode::Current() === null ? null : static function (string $sTarget, int $iTarget) use ($oAccess): ?string {
				$oTarget = ExclusionPolicy::Serves($sTarget) && !ExclusionPolicy::ExcludesAttribute($sTarget, 'friendlyname') ? $oAccess->Readable($sTarget, $iTarget) : null;
				if ($oTarget === null) {
					return null;
				}
				ReadSummary::Note(get_class($oTarget), (int)$oTarget->GetKey());

				return (string)$oTarget->GetRawName();
			},
			// An object a link set's change linked or unlinked, and an attachment's id, are named where this account is
			// shown the object, the way a read of it would show it (ADR 0012 for the classes the operator excluded, ADR
			// 0011 for a portal's attachments, which are never read through UserRights).
			static function (string $sTarget, int $iTarget) use ($oAccess): ?string {
				if (!ExclusionPolicy::Serves($sTarget)) {
					return null;
				}
				$oShown = $sTarget === 'Attachment' && !$oAccess->AttachmentsAreObjects()
					? $oAccess->ShownAttachment($iTarget)
					: $oAccess->Readable($sTarget, $iTarget);

				// The class it is, which the link row does not say (it names the class its key points at, a parent such as
				// FunctionalCI), and the one the operator's exclusions are asked of.
				return $oShown !== null && ExclusionPolicy::Serves(get_class($oShown)) ? get_class($oShown) : null;
			},
			// The file name of an attachment added or removed: on the console where the class Attachment is readable, in a
			// portal where its forms show the attachments of this object.
			static fn (): bool => $oAccess->ShowsAttachmentsOf($oObject),
			// The tool and the reason of the MCP calls that wrote these changes, but only where the call is this account's own,
			// which is decided here and nowhere else (ADR 0014): the audit rows are read past the rights no profile grants on
			// them, so the filter on the user is the whole of the gate, exactly as core_my_activity applies it. What another
			// account's assistant did, and why it said it did it, is never answered.
			static function (array $aChanges): array {
				$iUser = (int)CMDBChange::GetCurrentUserId();
				if ($iUser < 1 || $aChanges === []) {
					return [];
				}

				$oSearch = DBObjectSearch::FromOQL('SELECT AltiooEventMCPService WHERE user_id = :user AND change_id IN (:changes)');
				$oSearch->AllowAllData();
				$oRows = new DBObjectSet($oSearch, [], ['user' => $iUser, 'changes' => $aChanges]);
				$aOwn = [];
				while ($oRow = $oRows->Fetch()) {
					$aOwn[(int)$oRow->Get('change_id')] = ['tool' => (string)$oRow->Get('mcp_name'), 'comment' => (string)$oRow->Get('change_comment')];
				}

				return $aOwn;
			}
		);

		// Before and after values and case-log entries are what other people
		// wrote, and a planted instruction later edited out stays readable here.
		if ($aHistory['entries'] !== []) {
			$aHistory['untrusted_text'] = ['fields' => ['entries'], 'note' => UntrustedMarker::UNTRUSTED_NOTICE];
		}

		return ToolOutput::Json($aHistory);
	}
}
