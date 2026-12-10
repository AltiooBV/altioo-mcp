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
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessGrants;
use Altioo\iTop\Extension\MCP\Service\Rights\WriteCap;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use UserRights;
use DBObjectSet;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;

/**
 * Apply a lifecycle stimulus on an iTop object.
 *
 * Equivalent to the REST core/apply_stimulus operation.
 *
 * Example:
 *   class:    "UserRequest"
 *   id:       42
 *   stimulus: "ev_assign"
 *   fields:   { "agent_id": 3, "team_id": 12 }
 *   comment:  "Assigned via MCP"
 *
 * @internal
 * @since 1.0.0
 */
class ObjectApplyStimulus extends AbstractMCPTool implements PortalAware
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
		return 'Apply Stimulus';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return self::PORTAL_DESCRIPTION.' '.FilterDate::InstanceHint(false);
		}

		return 'Apply a lifecycle stimulus (state transition) to an object. core_class_schema first: it reports the states, the stimuli and what each state requires. '
			.'The dry run checks the transition against the current state and reports what is missing. '
			.'Read `overridden` as carefully as `changes`: a derived attribute is recomputed, so setting it changes nothing.'
			.' '.FilterDate::InstanceHint(false)
			// Last, so the steps above come first however many labels an account has.
			.self::transitionsClause();
	}

	/** The most transition labels the description names; "…" says there are more. */
	private const TRANSITIONS_LISTED = 15;

	/**
	 * The transitions this account may apply, by the instance's own labels, so that a person's words for one lead
	 * here: no word of ours would be another iTop's (ADR 0028, Amendment 1). Console only; nothing when none.
	 */
	private static function transitionsClause(): string
	{
		$aLabels = ServedAccess::TransitionLabels();
		if ($aLabels === []) {
			return '';
		}

		return ' Transitions this account may apply: '.implode(', ', array_slice($aLabels, 0, self::TRANSITIONS_LISTED))
			.(count($aLabels) > self::TRANSITIONS_LISTED ? ', …' : '.');
	}

	public function getOutputSchema(): ?array
	{
		return WriteOutcome::OutcomeSchema([
			'stimulus'      => [
				'type'        => 'string',
				'description' => 'The stimulus that was applied.',
			],
			'state'         => [
				'type'        => 'string',
				'description' => 'The state the object is in now: the one it reached on a real call, the one it is still in on a dry run.',
			],
			'would_move_to' => [
				'type'        => ['string', 'null'],
				'description' => 'On a dry run, the state the object would move to; null on a real call, where state is where it is.',
			],
			'after'         => WriteOutcome::AfterSchemaProperty(),
			'changes'       => WriteOutcome::ChangesSchemaProperty('The attributes the transition set, including the ones the lifecycle filled in by itself.'),
			'overridden'    => WriteOutcome::OverriddenSchemaProperty(),
			'defaulted'     => WriteOutcome::DefaultedSchemaProperty(),
		]);
	}

	public function getInputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'class'    => [
					'type'        => 'string',
					'description' => 'iTop class name.',
				],
				'id'       => [
					'type'        => 'integer',
					'description' => 'ID of the object to transition.',
					'minimum'     => 1,
				],
				'stimulus' => [
					'type'        => 'string',
					'description' => 'Stimulus code to apply. core_object_get lists those the current state accepts.',
				],
				'fields'   => [
					'type'                 => JsonPayload::MAP_TYPE,
					'description'          => 'Optional attribute values to set before applying the stimulus.',
					'additionalProperties' => true,
				],
				'simulate' => DryRun::SimulateSchemaProperty('apply the stimulus'),
				'comment'  => ChangeTracking::CommentSchemaProperty('the transition is being applied'),
				'obsolete_ok' => WriteOutcome::ObsoleteOkBriefSchemaProperty('act on'),
			],
			'required' => ['class', 'id', 'stimulus'],
		];
	}

	/** What this tool is to a portal-mode connection, which has no class schema yet. */
	private const PORTAL_DESCRIPTION = 'Apply a state change the portal offers this user on an object now. '
			.'core_object_get lists the stimuli the object\'s current state accepts; any other is refused. '
			.'fields may set what the transition asks for (the target state\'s mandatory or prompted fields) and what the edit form leaves writable. '
			.'Dry run by default (simulate): it reports the state the object would move to and anything mandatory still missing.';

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Apply stimulus to iTop object',
			readOnlyHint: false,
			destructiveHint: false, // additive create
			idempotentHint: false, // each call can create another row
			openWorldHint: false,
		);
	}

	/**
	 * Apply a stimulus on an iTop object.
	 *
	 * @param string $class The class of the object to transition, e.g. 'UserRequest'
	 * @param int $id The ID of the object to transition, e.g. 42
	 * @param string $stimulus The stimulus code to apply, e.g. 'ev_assign'
	 * @param array $fields Optional attribute values to set before applying the stimulus, e.g. ['agent_id' => 3]
	 * @param bool $simulate When true (default), the transition is validated but not applied
	 * @param string|null $comment Why the transition is being applied, recorded on the audit row
	 * @param bool $obsolete_ok Act on an obsolete object even though this account hides them, as core_object_update
	 * @return array The state the object is in, or the state it would move to
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown, if access is denied, if the object is not found, if the stimulus is invalid for the current state, or if mandatory attributes are missing.
	 */
	public static function execute(
		string  $class,
		int     $id,
		string  $stimulus,
		array   $fields = [],
		bool    $simulate = DryRun::SIMULATE_BY_DEFAULT,
		?string $comment = null,
		bool    $obsolete_ok = false,
	): mixed
	{
		// The advisory scope, before anything reads it: a token pinned to dry
		// runs rehearses whatever the caller passed, and normalising here means
		// every branch and every reported `simulated` below is already right.
		$simulate = DryRun::Simulated($simulate);

		// Validate input parameters
		if ($id < 1) {
			throw ToolRefusal::Because("Invalid ID. Please specify a valid object ID.");
		}
		if ($stimulus === '') {
			throw ToolRefusal::Because("Stimulus cannot be empty. Please specify a valid stimulus code.");
		}

		if (!ExclusionPolicy::Serves($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}
		$sAccessRefusal = AccessGrants::RefusalFor($class, $id, $fields);
		if ($sAccessRefusal !== null) {
			throw ToolRefusal::Because($sAccessRefusal);
		}
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}

		if (MetaModel::DBIsReadOnly()) {
			throw ToolRefusal::Because("The database is in read-only mode, cannot apply stimulus on objects.");
		}

		if (MetaModel::IsAbstract($class)) {
			throw ToolRefusal::Because("Class '{$class}' is abstract, cannot apply stimulus.");
		}
		// A class whose state attribute is excluded has no lifecycle on this channel (doc/adr/0012).
		if (!MetaModel::HasLifecycle($class) || ExclusionPolicy::ExcludesAttribute($class, MetaModel::GetStateAttributeCode($class))) {
			throw ToolRefusal::Because("Class '{$class}' does not have a lifecycle, cannot apply stimulus.");
		}

		// Applying a stimulus is a modification
		if (!UserRights::IsActionAllowed($class, UR_ACTION_MODIFY)) {
			throw ToolRefusal::Because("Access denied: cannot modify objects of class '{$class}'.");
		}

		// What this request's mode adds to UserRights: in portal mode, the
		// portal's scopes, forms and lifecycle (doc/adr/0006).
		$oAccess = self::portalRefusal(static fn () => ObjectAccess::Current());

		// Check access rights on the specific object before retrieving it, to avoid information leaks about the existence of the object
		$oSearch = ObjectQuery::ById($class, $id);
		$oSet = new DBObjectSet($oSearch);
		// Based on GetRelated - object search manages read access
		if ($oSet->Count() === 0 || $oAccess->Hides($class, $id)) {
			throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
		}

		// Fetch() instantiates the leaf from the finalclass column it has
		// already read, so the object in hand names its own class.
		// GetFinalClassName() was a query asking for something that had already
		// arrived. Rewound immediately: IsActionAllowed() below is handed this
		// same set, and the rights addon is free to iterate it.
		$oObject = $oSet->Fetch();
		$oSet->Rewind();

		$sFinalClass = get_class($oObject);
		if ($sFinalClass !== $class) {
			if (ExclusionPolicy::ExcludesClass($sFinalClass) || !UserRights::IsActionAllowed($sFinalClass, UR_ACTION_READ)) {
				throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
			}
			$oSetFinal = new DBObjectSet(ObjectQuery::ById($sFinalClass, $id));
			// Based on GetRelated - object search manages read access
			if ($oSetFinal->Count() === 0) {
				throw ToolRefusal::Because("Object {$class}::{$id} not found."); // hide that the object exists
			}
			// Even if the rights are allowed, this is not the correct class to use.
			throw ToolRefusal::Because("Object {$class}::{$id} is of class '{$sFinalClass}'. Rerun the apply stimulus with the correct final class."); // hide that the object exists
		}

		if (!UserRights::IsActionAllowed($class, UR_ACTION_MODIFY, $oSet)) {
			throw ToolRefusal::Because("Access denied: cannot update objects of class '{$class}'.");
		}
		// Validate its current state
		if ($oObject->IsReadOnly()) {
			throw ToolRefusal::Because("Object {$class}::{$id} is in read-only mode, cannot apply stimulus on object.");
		}
		$sCurrentState = $oObject->GetState();
		if ($sCurrentState === '') {
			throw ToolRefusal::Because("Object {$class}::{$id} is in an invalid state, cannot apply stimulus.");
		}

		// The mode's refusals first: a portal lists only the stimuli it offers,
		// never the whole lifecycle.
		$sModeRefusal = self::portalRefusal(static fn () => $oAccess->RefusalToChange($oObject)
			?? $oAccess->RefusalToApply($oObject, $stimulus)
			?? $oAccess->RefusalToSet($oObject, $fields, $stimulus));
		if ($sModeRefusal !== null) {
			throw ToolRefusal::Because($sModeRefusal);
		}

		// An object this account cannot see in its own searches is probably being acted on from a stale id, as
		// core_object_update says, and after the portal's own refusals, as it does (review 2026-11-23, S3).
		WritePlan::RefuseHiddenObsolete($oObject, get_class($oObject), $obsolete_ok, 'change');

		// Validate the stimulus is available on this class
		$aTransitions = MetaModel::EnumTransitions($class, $sCurrentState);
		// The console offers only the transitions a person applies, to an administrator too: the others are iTop's own, for a
		// deadline that passed or a parent that was resolved (doc/adr/0004, Amendment 6).
		$aStimuli = MetaModel::EnumStimuli($class);
		if (!isset($aTransitions[$stimulus]) || !(($aStimuli[$stimulus] ?? null) instanceof \StimulusUserAction)) {
			$aAvailable = array_filter(array_keys($aTransitions), static fn ($sCode): bool => ($aStimuli[$sCode] ?? null) instanceof \StimulusUserAction);
			throw ToolRefusal::Because(
				(isset($aTransitions[$stimulus])
					? "Stimulus '{$stimulus}' is one iTop applies by itself, so it cannot be applied to {$class}::{$id}."
					: "Invalid stimulus '{$stimulus}' on {$class}::{$id} in state '{$sCurrentState}'.")
				.($aAvailable === [] ? ' No transitions available.' : ' Available: '.implode(', ', $aAvailable).'.')
			);
		}

		// Check access rights on the stimulus (e.g. agent can apply ev_assign but not ev_reassign)
		if (!UserRights::IsStimulusAllowed($class, $stimulus, $oSet)) {
			throw ToolRefusal::Because("Access denied: cannot apply stimulus '{$stimulus}' to this object of class '{$class}'.");
		}

		// A target state that makes an excluded attribute mandatory refuses the transition for every object, whatever the
		// object holds, so that no answer says the attribute exists or whether it is empty (doc/adr/0004, Amendment 2).
		// Before the values, so that the answer does not depend on them either.
		$sTargetState = $aTransitions[$stimulus]['target_state'];
		$sExcludedRefusal = ExclusionPolicy::RefusalToTransition($class, $stimulus, $sTargetState, $sCurrentState);
		if ($sExcludedRefusal !== null) {
			throw ToolRefusal::Because($sExcludedRefusal);
		}

		// A key whose accepted values follow what the operator excluded is not set, whatever the value: asked before any
		// value is looked at, so that a member, a non-member and an id that does not exist are answered alike
		// (doc/adr/0012, Amendment 6).
		$sKeyRefusal = ExclusionPolicy::RefusalToSetKeys($class, array_keys($fields));
		if ($sKeyRefusal !== null) {
			throw ToolRefusal::Because($sKeyRefusal);
		}

		// A set holding this object and nothing else, built fresh: $oSet has
		// been Fetch()ed above and its cursor is spent, and the rights addon is
		// free to iterate whatever it is handed.
		$oInstanceSet = DBObjectSet::FromObject($oObject);

		// What the target state makes mandatory, narrowed to what this mode asks the caller for: a portal's transition
		// form leaves a field hidden or read only, and no refusal names it. Asked before any value is set, as the portal
		// builds its form.
		// What the console's own stimulus form asks for: the target state's flags and the ones the transition sets on itself,
		// merged (MetaModel::GetTransitionAttributes()), which is also what iTop reads for the portal's form.
		$aMandatory = [];
		foreach (MetaModel::GetTransitionAttributes($class, $stimulus, $sCurrentState) as $sAttCode => $iExpectCode) {
			if (((int)$iExpectCode & OPT_ATT_MANDATORY) !== 0) {
				$aMandatory[] = (string)$sAttCode;
			}
		}
		$aAsked = self::portalRefusal(static fn () => $oAccess->MandatoryForStimulus($oObject, $stimulus, $aMandatory));
		// A field the portal's form makes the user write a new entry in. Asked of what the caller sent, not of what the object holds.
		$aMustChange = self::portalRefusal(static fn () => $oAccess->MustChangeForStimulus($oObject, $stimulus));

		// Set fields before applying the stimulus (e.g. agent_id for ev_assign).
		// Every rule a value has to pass is in one place, shared with the
		// update and the portal; the stimulus is what lets a transition set
		// what its target state prompts for.
		[$aValidatedValues, $aIssues] = WriteValues::Validated($oObject, $class, $fields, $oInstanceSet, $stimulus);
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to apply stimulus due to fields : ".json_encode($aIssues));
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
			throw ToolRefusal::Because("Failed to apply stimulus due to setting fields : ".implode(', ', $aIssues));
		}

		// Once everything is Set(), because a datamodel filter reads the
		// object and this call may have moved what it reads. See EditPolicy.
		$aIssues = EditPolicy::RefusalsForExternalKeys($oObject, array_keys($aValidatedValues))
			+ $oAccess->RefusalsForReach($oObject, array_keys($aValidatedValues));
		if (!empty($aIssues)) {
			throw ToolRefusal::Because("Failed to apply stimulus due to fields : ".implode(', ', $aIssues).AllowedValues::ChoicesFor($oAccess, $oObject, array_keys($aIssues), $stimulus));
		}

		// Check for missing mandatory attributes before applying the stimulus, to provide a more helpful error message
		// in this common case. Before the transition's actions run, so one an action would fill is asked for too.

		// Two buckets, not one list: an empty mandatory attribute the caller may
		// set is a call it can correct, and one it may not set is a call that
		// will never work. Told only "missing mandatory: a, b, c", a model sets
		// all three, is refused on c, and cannot tell a typo from a denial.
		$aMissingFillable = [];
		$aMissingBlocked  = [];
		// An attribute this account may not read is counted and never named: a refusal that said what it is told that it exists
		// (review 2026-11-27, session B's note). The stock profiles have no attribute rights, so this is a configuration's.
		$iMissingUnnamed  = 0;

		foreach (array_merge($aAsked, array_diff($aMustChange, $aAsked)) as $sAttCode) {
			// Asked of the attribute itself, as EditPolicy::isPromptedBy() does. Get()
			// returns a string, an int, an ormLinkSet, an ormCaseLog... depending on the
			// attribute, and no one comparison fits them all: an empty external key is 0,
			// and on PHP 8 `0 != ''` is true, so the soft test this replaces counted every
			// empty key as filled and let ev_assign through with no team and no agent
			// (review 2026-11-23, B1). AttributeDefinition::HasAValue() is false for an
			// empty key, string, link set, case log and document alike.
			if (in_array($sAttCode, $aMustChange, true) ? self::sentANewEntry($fields[$sAttCode] ?? null) : $oObject->HasAValue($sAttCode)) {
				continue;
			}

			if (UserRights::IsActionAllowedOnAttribute($class, $sAttCode, UR_ACTION_READ, $oInstanceSet) !== UR_ALLOWED_YES) {
				++$iMissingUnnamed;
				continue;
			}

			$sBlocked = self::whyItCannotBeSet($class, $sAttCode, $oInstanceSet);
			if ($sBlocked !== null) {
				$aMissingBlocked[$sAttCode] = $sBlocked;
				continue;
			}

			$aMissingFillable[] = $sAttCode;
		}

		// Both at once. Raising the fillable ones first and the blocked ones
		// only on the next call means the caller sets a and b onto an object
		// for a transition it was never going to be allowed to complete, and
		// learns that on a second round trip.
		if (!empty($aMissingFillable) || !empty($aMissingBlocked) || $iMissingUnnamed > 0) {
			throw ToolRefusal::Because(self::missingMandatoryMessage($stimulus, $aMissingFillable, $aMissingBlocked, $iMissingUnnamed).AllowedValues::ChoicesFor($oAccess, $oObject, $aMissingFillable, $stimulus));
		}

		// Before the check, because the check is what moves them: CheckToWrite()
		// runs DoComputeValues(), and a class that derives an attribute from
		// others overwrites whatever was just Set() into it.
		$aRequested = WritePlan::Requested($oObject, $class, array_keys($aValidatedValues));

		// iTop's own pre-write check, on top of the target-state check above:
		// that one knows what the transition requires, this one knows what the
		// class and its extensions require of any write.
		DryRun::Check($oObject, "{$class}::{$id}", static fn (): string => AllowedValues::ChoicesFor($oAccess, $oObject, AllowedValues::EmptyKeys($oAccess, $oObject), $stimulus));

		// What the check threw away, and whether it was legal in the first
		// place. DoCheckToWrite() never asked - by the time it looked, the
		// value was gone.
		$aOverridden = WritePlan::Overridden($oObject, $class, $aRequested);
		WritePlan::CheckRequested($oObject, $aRequested, $aOverridden, "{$class}::{$id}");

		$aChanges = WriteOutcome::Changes($oObject, $class, $stimulus);

		// The portal shows what its view form shows; a write that fills in
		// more reports no more than a read would (doc/adr/0005).
		$aChanges = self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aChanges, array_keys($aValidatedValues)));

		// The one change a transition is guaranteed to make, which nothing else
		// here can see.
		//
		// A dry run does not apply the stimulus - that is the point of it - so
		// the state has not moved in memory and ListChangedValues() reports
		// nothing about it. The caller was left with would_move_to and a
		// `changes` block that said the transition changes nothing, on the tool
		// whose whole purpose is to move a state: a user shown "here is what
		// will happen" saw an empty list.
		//
		// Added from the lifecycle rather than from the object, since the
		// object has not been touched. The real call adds the state it reached,
		// below: `changes` was taken before the write, so it did not hold it.
		// A rehearsal's reason is on its audit row as a write's is: the row is what lists it (R29-5).
		if ($simulate) {
			ChangeTracking::ExplainRehearsal($comment);
		}
		$sStateAttCode = MetaModel::GetStateAttributeCode($class);
		if ($simulate) {
			if ($sStateAttCode !== '' && $sTargetState !== '' && !array_key_exists($sStateAttCode, $aChanges)) {
				$aChanges[$sStateAttCode] = $sTargetState;
			}

			return ToolOutput::StructuredWrite(['class' => $class]
				+ WriteOutcome::Identity($class, $id)
				+ [
					'stimulus'      => $stimulus,
					'simulated'     => true,
					'valid'         => true,
					'state'         => $sCurrentState,
					'would_move_to' => $sTargetState,
					'after'         => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate),
					'changes'       => WriteOutcome::Map($aChanges),
					'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
					'overridden'    => WriteOutcome::Map($aOverridden),
					'defaulted'     => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
				]
				+ WriteOutcome::LinksKept($class, array_keys($aValidatedValues)));
		}

		// The operator's cap on committed writes per credential (ADR 0019): asked here, in this
		// tool's own source, once the call is known to commit and before it writes.
		// The object and the link rows the call would add, change or remove: a link row is an object the cap counts (ADR 0019).
		$sCapRefusal = WriteCap::RefusalFor(1 + WriteCap::LinkRowsOf($oObject, array_keys($aValidatedValues)));
		if ($sCapRefusal !== null) {
			throw ToolRefusal::Because($sCapRefusal);
		}

		// What is on disk before the write, to say afterwards what the write changed (review 2026-11-23, B4).
		$aBefore = WriteOutcome::Snapshot($oObject);

		// Said before the write, because the change record is built by the
		// write itself and reads what was last said.
		ChangeTracking::Explain($comment);

		// All validations passed, apply the stimulus
		$bApplied = false;
		try {
			$bApplied = $oObject->ApplyStimulus($stimulus);
		} catch (\Throwable $e) {
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure("Failed to apply stimulus '{$stimulus}' on {$class}::{$id}", $e));
		}
		// ApplyStimulus returns false if the state transition did not happen (e.g. due to a condition on the transition that is not met), but no exception is thrown in this case, so we need to check the return value to provide a helpful error message.
		if (!$bApplied) {
			throw ToolRefusal::Because("Failed to apply stimulus '{$stimulus}' on {$class}::{$id}.");
		}

		// The state the object reached, which the dry run lists as the state it would reach (review 2026-11-23,
		// retest B4): a transition always changes it, and the write left it out of what was pending. A value
		// masked for this account stays masked.
		if ($sStateAttCode !== '' && ($aChanges[$sStateAttCode] ?? null) !== ObjectSerializer::MASK) {
			$aChanges[$sStateAttCode] = $oObject->GetState();
		}

		return ToolOutput::StructuredWrite(['class' => $class]
			+ WriteOutcome::Identity($class, $id)
			+ [
				'stimulus'      => $stimulus,
				'simulated'     => false,
				'valid'         => true,
				'state'         => $oObject->GetState(),
				// Kept so the shape does not depend on simulate, and null because nothing
				// "would" move any more: the object is in `state` (review 2026-11-23, retest B4).
				'would_move_to' => null,
				'after'         => $aAfter = WriteOutcome::After($oObject, $class, array_keys($aValidatedValues), $simulate, WriteOutcome::AlsoRead($oObject, $aBefore, $aChanges, fn (array $aShown): array => self::portalRefusal(static fn () => $oAccess->Disclosed($oObject, $aShown, array_keys($aValidatedValues))))),
				'changes'       => WriteOutcome::Map($aChanges),
				'untrusted_text' => WriteOutcome::Untrusted($class, $aChanges, $aAfter)['untrusted_text'],
				'overridden'    => WriteOutcome::Map($aOverridden),
				'defaulted'     => WriteOutcome::Defaulted($aChanges, array_keys($aValidatedValues)),
			]
			+ WriteOutcome::LinksKept($class, array_keys($aValidatedValues)));
	}
	/**
	 * Why this caller cannot set an attribute the target state requires, or
	 * null when it can.
	 *
	 * Two reasons, and they are not the same problem. A right is a grant an
	 * administrator can make; an attribute the datamodel declares unwritable is
	 * not writable by anybody, and no grant changes that. Saying which one it
	 * is decides whether the caller has anyone to ask.
	 *
	 * Both are checked, in that order, exactly as the field validation earlier
	 * in this method checks them - it asked the right and then IsWritable(),
	 * and the mandatory-attribute check asked only the right, so a mandatory
	 * attribute that is read-only on the class was reported as one the caller
	 * should fill in.
	 *
	 * UR_ALLOWED_DEPENDS counts as a no: the object is in hand, so the addon
	 * has been given everything it needs to answer, and anything short of a yes
	 * is a no. See ObjectUpdate for the long version.
	 */
	private static function whyItCannotBeSet(string $sClass, string $sAttCode, DBObjectSet $oInstanceSet): ?string
	{
		if (UserRights::IsActionAllowedOnAttribute($sClass, $sAttCode, UR_ACTION_MODIFY, $oInstanceSet) !== UR_ALLOWED_YES) {
			return 'write access denied for this user';
		}

		if (!MetaModel::GetAttributeDef($sClass, $sAttCode)->IsWritable()) {
			return 'not writable on this class';
		}

		return null;
	}

	/**
	 * Whether the value a caller sent for a case log is a new entry with some text in it: the text itself, or an `add_item`
	 * whose message is not blank (the two forms EditPolicy accepts).
	 */
	private static function sentANewEntry(mixed $mValue): bool
	{
		if (is_string($mValue)) {
			return trim($mValue) !== '';
		}
		$aValue = is_object($mValue) ? (array)$mValue : $mValue;
		$mEntry = is_array($aValue) ? ($aValue['add_item'] ?? null) : null;
		$aEntry = is_object($mEntry) ? (array)$mEntry : $mEntry;

		return is_array($aEntry) && is_string($aEntry['message'] ?? null) && trim($aEntry['message']) !== '';
	}

	/**
	 * One refusal naming everything the transition is missing, and separating
	 * what the caller can do something about from what it cannot.
	 *
	 * Blocked attributes lead, because they decide whether retrying is worth
	 * anything at all: a caller that reads only the first sentence should come
	 * away knowing the call cannot succeed, rather than setting the fillable
	 * ones and arriving back here.
	 *
	 * @param array<int, string>    $aFillable Attribute codes this caller may set.
	 * @param array<string, string> $aBlocked  Attribute code => why it cannot be set.
	 */
	private static function missingMandatoryMessage(string $sStimulus, array $aFillable, array $aBlocked, int $iUnnamed = 0): string
	{
		if (empty($aBlocked) && $iUnnamed === 0) {
			return "Missing mandatory attribute(s) for applying stimulus '{$sStimulus}': ".implode(', ', $aFillable).'.';
		}

		$aNamed = [];
		foreach ($aBlocked as $sAttCode => $sReason) {
			$aNamed[] = "{$sAttCode} ({$sReason})";
		}
		if ($iUnnamed > 0) {
			$aNamed[] = $iUnnamed === 1 ? '1 attribute this account may not read' : "{$iUnnamed} attributes this account may not read";
		}

		$sMessage = "Stimulus '{$sStimulus}' cannot be applied: the transition requires mandatory attribute(s) this call cannot set: "
			.implode(', ', $aNamed).'. Retrying will not help - the missing rights have to be granted, or those attributes set another way.';

		if (!empty($aFillable)) {
			$sMessage .= ' Also missing, and settable by this user: '.implode(', ', $aFillable)
				.' - setting those alone will not be enough.';
		}

		return $sMessage;
	}
}
