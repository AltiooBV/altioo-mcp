<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\JsonPayload;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Read\ClassCatalog;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\AttachmentReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;

/**
 * Create a new iTop object.
 *
 * The `fields` parameter is a key/value map of attribute codes to values.
 * Use the itop://core/class/{classname} resource to discover mandatory attributes
 * and their types before calling this tool.
 *
 * @internal
 * @since 1.0.0
 */
class ObjectCreate extends AbstractMCPTool implements PortalAware
{
	public function getNamespace(): string
	{
		return 'core';
	}

	/** Reading and writing the objects themselves. */
	public function getToolset(): string
	{
		return 'objects';
	}


	protected function defaultTitle(): string
	{
		return 'Create Object';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return self::PORTAL_DESCRIPTION.' '.FilterDate::InstanceHint(false);
		}

		return 'Create one object. core_class_schema first: the attribute codes, their types and which are mandatory. '
			.'It starts in its initial state; the state, and fields that state locks, are set afterwards with core_object_apply_stimulus. '
			.'Read `overridden` as carefully as `changes`: a derived attribute is recomputed, so setting it changes nothing.'
			.' '.FilterDate::InstanceHint(false);
	}

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Create iTop object',
			readOnlyHint: false,
			destructiveHint: false, // additive create
			idempotentHint: false, // each call can create another row
			openWorldHint: false,
		);
	}


	public function getOutputSchema(): ?array
	{
		// In portal mode the answer also names the create action that ran.
		if (PortalMode::Current() !== null) {
			return WriteOutcome::OutcomeSchema([
				'action'     => [
					'type'        => 'string',
					'description' => 'The create action used.',
				],
				'after'      => WriteOutcome::AfterSchemaProperty(),
				'changes'    => WriteOutcome::ChangesSchemaProperty('Every attribute the new object is given, the ones the portal\'s rules preset included.'),
				'overridden' => WriteOutcome::OverriddenSchemaProperty(),
				'defaulted'  => WriteOutcome::DefaultedSchemaProperty(),
				'filled'     => WriteOutcome::FilledSchemaProperty(),
			]);
		}

		return WriteOutcome::OutcomeSchema([
			'after' => WriteOutcome::AfterSchemaProperty(),
			'changes'    => WriteOutcome::ChangesSchemaProperty('Every attribute of the object being created.'),
			'overridden' => WriteOutcome::OverriddenSchemaProperty(),
			'defaulted'  => WriteOutcome::DefaultedSchemaProperty(),
				'filled'     => WriteOutcome::FilledSchemaProperty(),
		]);
	}

	/** What this tool is to a portal-mode connection, which creates through the portal's create actions. */
	private const PORTAL_DESCRIPTION = 'Create an object through one of the portal\'s create actions, as its create form would. Name the action from core_class_list; when it starts from an object, pass that object\'s id as from_id, a row of the action\'s from_list in core_portal_list (walk down that list\'s parents). The action decides the class, and its rules preset what the portal presets - the caller, the organisation, the service - so send only the fields the create form leaves settable. If the portal has a list of answers (FAQ, knowledge base), search it first, and create only if the user still wants to. Dry run by default (simulate): it shows what the rules set and what would be created.';

	public function getInputSchema(): ?array
	{
		if (PortalMode::Current() !== null) {
			return [
				'type'       => 'object',
				'properties' => [
					'action'   => [
						'type'        => 'string',
						'description' => 'A create action id from core_class_list.',
					],
					'from_id'  => [
						'type'        => 'integer',
						'description' => 'For an action that starts from an object: its id, a row of the action\'s from_list. 0 (the default) for one that starts from nothing.',
						'default'     => 0,
					],
					'fields'   => [
						'type'                 => JsonPayload::MAP_TYPE,
						'description'          => 'Attribute code => value for the settable fields of the portal\'s create form for the class.',
						'additionalProperties' => true,
					],
					'simulate' => DryRun::SimulateSchemaProperty('create the object'),
					'comment'  => ChangeTracking::CommentSchemaProperty('the object is being created'),
				],
				'required'   => ['action', 'fields'],
			];
		}

		return [
			'type'       => 'object',
			'properties' => [
				'class'   => [
					'type'        => 'string',
					'description' => 'iTop class name, from core_class_list.',
				],
				'fields' => [
					'type'                 => JsonPayload::MAP_TYPE,
					'description'          => 'Key/value pairs to set. Keys are attribute codes. Call core_class_schema for the attribute codes of the class, their types and which ones are mandatory.',
					'additionalProperties' => true,
				],
				'simulate' => DryRun::SimulateSchemaProperty('create the object'),
				'comment'  => ChangeTracking::CommentSchemaProperty('the object is being created'),
			],
			'required' => ['class'],
		];
	}

	/**
	 * @param string $class The class of the object to create, e.g. 'UserRequest'
	 * @param array $fields A key/value map of attribute codes to values, e.g. ['title' => 'My request', 'description' => 'Details about my request']
	 * @param bool $simulate When true (default), the object is validated and described but not created
	 * @param string|null $comment Why the object is being created, recorded on the audit row
	 * @param string $action In portal mode, the portal's create action that decides the class and presets the object
	 * @param int $from_id In portal mode, the object the create action starts from
	 * @return mixed The class and ID of the newly created object, or what creating it would write
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown, if it's abstract, if access is denied, or if any provided attribute is invalid or not writable.
	 */
	public static function execute(
		string  $class = '',
		array   $fields = [],
		bool    $simulate = DryRun::SIMULATE_BY_DEFAULT,
		?string $comment = null,
		string  $action = '',
		int     $from_id = 0,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		// In portal mode the portal's create action decides the class and
		// presets the object; on the console the class named does
		// (doc/adr/0006). Every check below applies in both.
		$oAccess = self::portalRefusal(static fn () => ObjectAccess::Current());
		$oPrepared = self::portalRefusal(static fn () => $oAccess->Prepared(trim($action), $from_id));
		if ($oPrepared !== null) {
			$class = get_class($oPrepared);
		}
		$aAction = $oPrepared === null ? [] : ['action' => trim($action)];

		if (!ExclusionPolicy::Serves($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}
		// A field iTop requires is excluded: no create could pass, and the setting is said to be why.
		$sCreateRefusal = ExclusionPolicy::RefusalToCreate($class);
		if ($sCreateRefusal !== null) {
			throw ToolRefusal::Because($sCreateRefusal);
		}
		$sAccessRefusal = AccessGrants::RefusalFor($class, null, $fields);
		if ($sAccessRefusal !== null) {
			throw ToolRefusal::Because($sAccessRefusal);
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}
		// An attachment is added to its object, never written as an object of its own (ADR 0026, Amendment 1).
		if (AttachmentReservation::IsReserved($class)) {
			throw ToolRefusal::Because(AttachmentReservation::Refusal($class));
		}

		if (MetaModel::DBIsReadOnly()) {
			throw ToolRefusal::Because("The database is in read-only mode, cannot create objects.");
		}

		if (MetaModel::IsAbstract($class)) {
			throw ToolRefusal::Because(ClassCatalog::AbstractCreateRefusal($class));
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_CREATE)) {
			throw ToolRefusal::Because("Access denied: cannot create objects of class '{$class}'.");
		}

		$oObject = $oPrepared ?? MetaModel::NewObject($class);

		// The form once the rules are in: a portal's layout may read what
		// they set.
		$sModeRefusal = self::portalRefusal(static fn () => $oAccess->RefusalToSet($oObject, $fields));
		if ($sModeRefusal !== null) {
			throw ToolRefusal::Because($sModeRefusal);
		}

		// A key whose accepted values follow what the operator excluded is not set, whatever the value: asked before any
		// value is looked at, so that a member, a non-member and an id that does not exist are answered alike
		// (doc/adr/0012, Amendment 6).
		$sKeyRefusal = ExclusionPolicy::RefusalToSetKeys($class, array_keys($fields));
		if ($sKeyRefusal !== null) {
			throw ToolRefusal::Because($sKeyRefusal);
		}

		// Validate fields before applying any changes. Every rule a value has
		// to pass is in one place, shared with the update, the stimulus and
		// the portal; no instance set, since nothing exists yet.
		[$aValidatedValues, $aIssues] = WriteValues::Validated($oObject, $class, $fields, null);
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to create due to fields : ".implode(', ', $aIssues));
		}

		// Most validations passed, apply the changes
		foreach ($aValidatedValues as $sAttCode => $realValue) {
			try {
				$oObject->Set($sAttCode, $realValue);
			} catch (\Throwable $e) {
				$aIssues[$sAttCode] = ErrorReport::RejectedValue("Failed to set attribute '{$sAttCode}'", $e);
			}
		}
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to create due to setting fields : ".implode(', ', $aIssues));
		}

		// What the form makes mandatory and nobody gave: the only value allowed is filled in, as the console's
		// form does, and what has more than one is asked for below, once iTop has computed its own.
		$aMandatory = self::portalRefusal(static fn () => $oAccess->MandatoryOn($oObject));
		// Never over a field the caller sent: one sent empty is refused, not replaced.
		$aFilled = self::portalRefusal(static fn () => EditPolicy::FillOnlyValues($oObject, array_values(array_diff($aMandatory, array_keys($aValidatedValues))), $oAccess));
		if ($aFilled !== []) {
			// Asked of the filled values too: whose access a row is can be one of them.
			$sAccessRefusal = AccessGrants::RefusalFor($class, null, $fields + array_combine($aFilled, array_map(static fn (string $s) => $oObject->Get($s), $aFilled)));
			if ($sAccessRefusal !== null) {
				throw ToolRefusal::Because($sAccessRefusal);
			}
		}

		// Once everything is Set(), because a datamodel filter reads the
		// object and this call may have moved what it reads. See EditPolicy.
		$aIssues = EditPolicy::RefusalsForExternalKeys($oObject, array_keys($aValidatedValues))
			+ $oAccess->RefusalsForReach($oObject, array_keys($aValidatedValues));
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to create due to fields : ".implode(', ', $aIssues).AllowedValues::ChoicesFor($oAccess, $oObject, array_keys($aIssues)));
		}

		// Before the check, because the check is what moves them: CheckToWrite()
		// runs DoComputeValues(), and a class that derives an attribute from
		// others overwrites whatever was just Set() into it.
		$aRequested = WritePlan::Requested($oObject, $class, array_keys($aValidatedValues));

		// iTop's own pre-write check: mandatory attributes, DoCheckToWrite() on
		// the class and on every extension hooked into it. Without it the
		// first thing that fails is DBInsert(), from inside the ORM.
		DryRun::Check($oObject, "A {$class}", static fn (): string => AllowedValues::ChoicesFor($oAccess, $oObject, AllowedValues::EmptyKeys($oAccess, $oObject)));

		// iTop's check does not ask what the lifecycle's first state makes mandatory; the form does.
		$sMissing = EditPolicy::RefusalForMissingMandatory($oObject, $aMandatory);
		if ($sMissing !== null) {
			throw ToolRefusal::Because($sMissing.AllowedValues::ChoicesFor($oAccess, $oObject, AllowedValues::EmptyKeys($oAccess, $oObject)));
		}

		// What the check threw away. On a creation every attribute is in
		// `changes`, so an overridden one is reported there too - with the
		// computed value, which is exactly what makes it unreadable as a
		// refusal of what the caller sent.
		$aOverridden = WritePlan::Overridden($oObject, $class, $aRequested);
		WritePlan::CheckRequested($oObject, $aRequested, $aOverridden, "A {$class}");

		$aChanges = WriteOutcome::Changes($oObject, $class);

		// The portal shows what its view form shows; a write that fills in
		// more reports no more than a read would (doc/adr/0005).
		$aChanges = self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aChanges, array_keys($aValidatedValues)));

		if ($simulate) {
			// A rehearsal's reason is on its audit row as a write's is: the row is what lists it (R29-5).
			ChangeTracking::ExplainRehearsal($comment);
			// id is null rather than absent: a dry run has created nothing, and
			// saying so is not the same as answering with a different shape.
			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, null)
				+ $aAction
				+ self::credentialNote($class)
				+ [
					'simulated'  => true,
					'valid'      => true,
					'after'        => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate),
					'changes'    => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden' => WriteOutcome::Map($aOverridden),
					'defaulted'  => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
					'filled'     => WriteOutcome::Filled($aChanges, $aFilled),
				]);
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		// The object and the link rows the call would add, change or remove: a link row is an object the cap counts (ADR 0019).
		$sCapRefusal = WriteCap::RefusalFor(1 + WriteCap::LinkRowsOf($oObject, array_keys($aValidatedValues)));
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		// A creation has nothing on disk before it: whatever it holds afterwards is what it filled.
		$aBefore = [];

		// Said before the write, because the change record is built by the
		// write itself and reads what was last said.
		ChangeTracking::Explain($comment);

		try {
			$iId = $oObject->DBInsert();

			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, $iId)
				+ $aAction
				+ [
					'simulated'  => false,
					'valid'      => true,
					'after'        => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate, WriteOutcome::AlsoRead($oObject, $aBefore, $aChanges, fn (array $aShown): array => self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aShown, array_keys($aValidatedValues))))),
					'changes'    => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden' => WriteOutcome::Map($aOverridden),
					'defaulted'  => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
					'filled'     => WriteOutcome::Filled($aChanges, $aFilled),
				]
				+ self::credentialNote($class));
		} catch (\Throwable $e) {
			// A throw here does not mean nothing was written. DBInsert()
			// commits in DBInsertNoReload() and only then walks the loaded
			// attributes calling ReadExternalValues(), so the row can exist by
			// the time this runs - and the object carries its key from the
			// moment it does.
			//
			// Answering "failed" with the row committed is the worst thing
			// this tool can do: creating is not idempotent, nothing in the
			// protocol tells a model that a failed write may have written, and
			// the reasonable next move on an error is to try again. That is a
			// second ticket. So a committed id is reported as the success it
			// is, with the failure attached rather than substituted for it.
			$iCommittedId = WriteOutcome::CommittedId($oObject);
			if ($iCommittedId === null) {
				// DryRun::Check() ran first and refused everything the
				// caller could have corrected, so what reaches here is the
				// instance's problem, described in the instance's vocabulary.
				// ErrorReport explains the split.
				throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to create the object', $e));
			}

			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, $iCommittedId)
				+ $aAction
				+ [
					'simulated'  => false,
					'valid'      => true,
					'after'        => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate, WriteOutcome::AlsoRead($oObject, $aBefore, $aChanges, fn (array $aShown): array => self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aShown, array_keys($aValidatedValues))))),
					'changes'    => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden' => WriteOutcome::Map($aOverridden),
					'defaulted'  => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
					'filled'     => WriteOutcome::Filled($aChanges, $aFilled),
					'warning'    => ErrorReport::OpaqueFailure(
						"The {$class} was created and has id {$iCommittedId}, but the call failed after the write",
						$e
					),
				]);
		} finally {
			// For the audit row, whether or not iTop keeps a history of the class (ADR 0019): the row, if it was stored.
			WriteSummary::Note($class, WriteOutcome::CommittedId($oObject), WriteSummary::CREATED);
		}
	}

	/**
	 * The `note` key, on the classes that need one.
	 *
	 * Added as an array so it disappears entirely for every other class
	 * rather than appearing as an empty string nobody can act on.
	 *
	 * @return array<string, string>
	 */
	private static function credentialNote(string $sClass): array
	{
		$sNote = WriteOutcome::CredentialNote($sClass);

		return $sNote === null ? [] : ['note' => $sNote];
	}
}
