<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Server;

use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use AttachmentPlugIn;
use AttributeBlob;
use MetaModel;
use StimulusUserAction;
use Throwable;
use UserRights;

/**
 * Whether some class would let the current account get past one of this module's own writing tools' per-class
 * rights (ADR 0028), which is what keeps a tool that can never succeed out of the server (ServedElements).
 *
 * Each case below is what that tool's own source asks of a class, in console mode, and nothing more: the
 * class is read and the right the tool asks is allowed, and the checks that need an object, a value or the
 * state of the instance stay the tool's own (ADR 0014). Asked of the account as it is, every profile it holds
 * counted together, because UserRights answers for them all. Every question here is one `UserRights` answers
 * without an object, so a "depends" is a yes, as it is in the tool.
 *
 * What it leaves out, on purpose, is anything that is not the account's grants: the access-granting barrier,
 * the exclusion of a required field, the write cap, and a database in read-only mode. The last is asked first
 * and the answer is "served": `UserRights` says no to every write while the database is read-only, so
 * the rule would withdraw every writing tool from every account for as long as an instance is under
 * maintenance, and the tools say why on each call. A tool listed once is not listed again by a client that
 * caches the list.
 *
 * @internal
 * @since 2.2.0
 */
final class WriteReach
{
	/**
	 * The tools this decides, in the order of their documentation. `core_set_obsolete_data` is not one: it
	 * stores the person's own preference and writes no object.
	 *
	 * @var array<int, string>
	 */
	public const TOOLS = [
		'core_object_create',
		'core_object_bulk_create',
		'core_object_update',
		'core_object_bulk_update',
		'core_object_delete',
		'core_object_bulk_delete',
		'core_object_apply_stimulus',
		'core_object_attach',
	];

	/** iTop's own attachment class, from the module that may or may not be installed. */
	private const ATTACHMENT_CLASS = 'Attachment';

	public static function Governs(string $sIdentifier): bool
	{
		return in_array($sIdentifier, self::TOOLS, true);
	}

	/**
	 * Whether at least one class passes this tool's per-class rights for the current account.
	 *
	 * Classes the tools never act on are skipped as every tool skips them: abstract, not served (unknown or
	 * excluded, ADR 0012) and the change log.
	 */
	public static function SomeClassPasses(string $sIdentifier): bool
	{
		if (!self::Governs($sIdentifier)) {
			return true;
		}
		// No iTop datamodel is loaded (the unit suite, which runs without one): nothing can be asked, so nothing is
		// withheld. A rule that hides only what no class can pass hides nothing it cannot judge.
		if (!class_exists('MetaModel') || !class_exists('UserRights')) {
			return true;
		}
		// The state of the database is not what this account is granted: left to each call.
		if (MetaModel::DBIsReadOnly()) {
			return true;
		}
		// ADR 0026: whoever may edit a host may remove its attachment, without the delete right on any class.
		if ($sIdentifier === 'core_object_delete' && self::mayRemoveAnAttachment()) {
			return true;
		}

		foreach (self::classes() as $sClass) {
			if (self::passes($sIdentifier, $sClass)) {
				return true;
			}
		}

		return false;
	}

	/** @return \Generator<int, string> The classes the writing tools may act on at all. */
	private static function classes(): \Generator
	{
		foreach (MetaModel::GetClasses() as $sClass) {
			if (MetaModel::IsAbstract($sClass) || !ExclusionPolicy::Serves($sClass) || ChangeLogReservation::IsReserved($sClass)) {
				continue;
			}

			yield $sClass;
		}
	}

	private static function passes(string $sIdentifier, string $sClass): bool
	{
		return match ($sIdentifier) {
			// core_object_create: the class is created, and read as every tool reads it. None of the four takes an
			// attachment as its object (ADR 0026, Amendment 1), whatever the rights say.
			'core_object_create' => !AttachmentReservation::IsReserved($sClass) && self::allows($sClass, UR_ACTION_CREATE),
			// A bulk create asks the single right (create) and, as no bulk create right exists, the bulk modify one.
			'core_object_bulk_create' => !AttachmentReservation::IsReserved($sClass) && self::allows($sClass, UR_ACTION_CREATE) && self::allows($sClass, UR_ACTION_BULK_MODIFY),
			'core_object_update' => !AttachmentReservation::IsReserved($sClass) && self::allows($sClass, UR_ACTION_MODIFY),
			'core_object_bulk_update' => !AttachmentReservation::IsReserved($sClass) && self::allows($sClass, UR_ACTION_MODIFY) && self::allows($sClass, UR_ACTION_BULK_MODIFY),
			'core_object_delete' => self::allows($sClass, UR_ACTION_DELETE),
			'core_object_bulk_delete' => self::allows($sClass, UR_ACTION_DELETE) && self::allows($sClass, UR_ACTION_BULK_DELETE),
			// A transition changes the object, so the modify right comes with it.
			'core_object_apply_stimulus' => self::allows($sClass, UR_ACTION_MODIFY) && self::mayApplyATransitionOn($sClass),
			// An attachment is not a host (ADR 0026, Amendment 1).
			'core_object_attach' => !AttachmentReservation::IsReserved($sClass) && self::allows($sClass, UR_ACTION_MODIFY) && self::mayAttachTo($sClass),
			default => true,
		};
	}

	/** Read, which every tool asks first of a class, and the right the tool is asking. */
	private static function allows(string $sClass, int $iAction): bool
	{
		return (bool)UserRights::IsActionAllowed($sClass, $iAction) && (bool)UserRights::IsActionAllowed($sClass, UR_ACTION_READ);
	}

	/**
	 * A class with a lifecycle the channel serves (its state attribute is not excluded), with a transition iTop's
	 * grants let this account apply. Asked of the class, as `core_object_apply_stimulus` asks before it loads the
	 * object: which of them the object's own state offers is left to the call.
	 */
	private static function mayApplyATransitionOn(string $sClass): bool
	{
		if (!self::hasServedLifecycle($sClass)) {
			return false;
		}

		return self::allowedStimuli($sClass)->valid();
	}

	/**
	 * The stimuli some transition of the class uses that iTop's grants let this account apply. Not the ones iTop applies by
	 * itself, which the tool refuses to everyone (doc/adr/0004, Amendment 6).
	 *
	 * @return \Generator<int, string>
	 */
	private static function allowedStimuli(string $sClass): \Generator
	{
		$aAsked = [];
		$aStimuli = MetaModel::EnumStimuli($sClass);
		foreach (array_keys(MetaModel::EnumStates($sClass)) as $sState) {
			/** @var array<string, array<string, mixed>> $aTransitions Stimulus code => transition. */
			$aTransitions = MetaModel::EnumTransitions($sClass, (string)$sState);
			foreach (array_keys($aTransitions) as $sStimulus) {
				if (isset($aAsked[$sStimulus])) {
					continue;
				}
				$aAsked[$sStimulus] = true;
				if (($aStimuli[$sStimulus] ?? null) instanceof StimulusUserAction && UserRights::IsStimulusAllowed($sClass, (string)$sStimulus)) {
					yield $sStimulus;
				}
			}
		}
	}

	/**
	 * The labels, in the account's language, of the transitions this account may apply: from the classes and the
	 * rights `core_object_apply_stimulus` is served by, each label once, sorted. Read from the instance's own
	 * dictionaries, so no word of one iTop is assumed of another (ADR 0028, Amendment 1).
	 *
	 * Left out, by {@see allowedStimuli()}: a stimulus iTop applies by itself. A class the channel does not serve, and
	 * one whose state attribute is excluded, give none (ADR 0012).
	 *
	 * @return array<int, string>
	 */
	public static function TransitionLabels(): array
	{
		if (!class_exists('MetaModel') || !class_exists('UserRights')) {
			return [];
		}

		$aLabels = [];
		foreach (self::classes() as $sClass) {
			if (!self::allows($sClass, UR_ACTION_MODIFY) || !self::hasServedLifecycle($sClass)) {
				continue;
			}
			$aStimuli = MetaModel::EnumStimuli($sClass);
			foreach (self::allowedStimuli($sClass) as $sStimulus) {
				$oStimulus = $aStimuli[$sStimulus] ?? null;
				if ($oStimulus === null) {
					continue;
				}
				$sLabel = trim((string)preg_replace('/\s+/u', ' ', (string)$oStimulus->GetLabel()));
				if ($sLabel !== '') {
					$aLabels[$sLabel] = $sLabel;
				}
			}
		}
		sort($aLabels, SORT_STRING | SORT_FLAG_CASE);

		return $aLabels;
	}

	private static function hasServedLifecycle(string $sClass): bool
	{
		return MetaModel::HasLifecycle($sClass) && !ExclusionPolicy::ExcludesAttribute($sClass, MetaModel::GetStateAttributeCode($sClass));
	}

	/**
	 * What `core_object_attach` needs of a class once its modify right is held, in either of its two routes: an
	 * Attachment, which the attachments module allows on the class and the account may create; or a document
	 * attribute of the class that it may write and the channel serves.
	 */
	private static function mayAttachTo(string $sClass): bool
	{
		if (MetaModel::IsValidClass(self::ATTACHMENT_CLASS) && self::attachmentsMayBeOn($sClass) && UserRights::IsActionAllowed(self::ATTACHMENT_CLASS, UR_ACTION_CREATE)) {
			return true;
		}

		foreach (MetaModel::ListAttributeDefs($sClass) as $sAttCode => $oAttDef) {
			if ($oAttDef instanceof AttributeBlob
				&& $oAttDef->IsWritable()
				&& !ExclusionPolicy::ExcludesAttribute($sClass, (string)$sAttCode)
				&& UserRights::IsActionAllowedOnAttribute($sClass, (string)$sAttCode, UR_ACTION_MODIFY) !== UR_ALLOWED_NO) {
				return true;
			}
		}

		return false;
	}

	/**
	 * ADR 0026: an attachment is removed by whoever may modify the object it is attached to, which the delete tool
	 * asks of the host and not of the class. So the tool can succeed when the account reads the Attachment class
	 * and may modify a class the attachments module serves.
	 */
	private static function mayRemoveAnAttachment(): bool
	{
		if (!MetaModel::IsValidClass(self::ATTACHMENT_CLASS) || !ExclusionPolicy::Serves(self::ATTACHMENT_CLASS) || !UserRights::IsActionAllowed(self::ATTACHMENT_CLASS, UR_ACTION_READ)) {
			return false;
		}

		foreach (self::classes() as $sHostClass) {
			if (self::allows($sHostClass, UR_ACTION_MODIFY) && self::attachmentsMayBeOn($sHostClass)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the attachments module lists the class as one that has attachments (Ticket by default), as the tool
	 * asks it of the object. Absent before iTop 3.2.1, where nothing is asked; an answer that cannot be had is a yes,
	 * since a rule that hides what might succeed is the wrong way round.
	 */
	private static function attachmentsMayBeOn(string $sClass): bool
	{
		if (!class_exists('AttachmentPlugIn') || !method_exists('AttachmentPlugIn', 'IsAttachmentAllowedForObject')) {
			return true;
		}

		try {
			return AttachmentPlugIn::IsAttachmentAllowedForObject(MetaModel::NewObject($sClass));
		} catch (Throwable $e) {
			return true;
		}
	}
}
