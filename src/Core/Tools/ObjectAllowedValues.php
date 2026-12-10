<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\JsonPayload;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Audit\ReadSummary;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use DBObject;
use DBObjectSet;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use UserRights;

/**
 * The objects the console would offer for one external key of one object: `UserRequest.agent_id` narrowed to the
 * members of the ticket's team, for the person to choose from (doc/adr/0027).
 *
 * `core_class_schema` reports a key's target class and what it `dependsOn`, and nothing that answers "which agents?":
 * the datamodel narrows the list by the object's other fields (`:this->team_id`), so it exists only for one object.
 * This builds that object in memory, from an existing one (`id`), from the fields of one about to be created
 * (`values`), or an existing one with fields pending (`id` and `values`), and asks iTop for the list with iTop's own
 * `AttributeExternalKey::GetAllowedValuesAsObjectSet()`. Nothing is written.
 *
 * The checks are asked here, in this tool's own source ({@see AllowedValues::Refusal()} is the one shared helper that
 * carries some, pinned by `AllowedValuesContractTest`, doc/adr/0014): the class and attribute, the exclusions among
 * everything the datamodel's filter names (ADR 0012; a joined class the account may not read does not refuse, ADR 0023
 * Amendment 1), the values given, checked as a write checks them before they bind `:this`, and for an existing object the access path of `core_object_get`.
 * In portal mode the list is the portal's own: the value set within the portal's scope, for a field the portal's edit
 * form (or the transition form of `stimulus`) lets the user set; a new object is the one a create action prepares
 * (`action`, `from_id`), asked of the create form.
 *
 * @internal
 * @since 2.2.0
 */
class ObjectAllowedValues extends AbstractMCPTool implements PortalAware
{
	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT = 200;

	#[\Override]
	public function getNamespace(): string
	{
		return 'core';
	}

	/** Reading and writing the objects themselves: the list is read to fill a field of one. */
	#[\Override]
	public function getToolset(): string
	{
		return 'objects';
	}

	#[\Override]
	protected function defaultTitle(): string
	{
		return 'List Allowed Values of a Key';
	}

	#[\Override]
	public function getDescription(): ?string
	{
		return 'List the objects the console would offer for one external key of one object, to propose to the person. '
			.'The list depends on the object\'s other fields, so say which object: id for an existing one, values for one being created, both for pending changes'
			.(PortalMode::Current() === null ? '' : ' (for a new one, the portal\'s create action: action and from_id, as core_object_create takes them)')
			.'; stimulus gives what that transition\'s form would offer, as a field a state locks is often set by one. '
			.'Answers id and friendlyname, their class, and "more" when the limit cut the list. Only objects this account may read. '
			.'core_class_schema lists the values of an enum.';
	}

	#[\Override]
	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'List allowed values of an iTop external key',
			readOnlyHint: true,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: false,
		);
	}

	#[\Override]
	public function getInputSchema(): ?array
	{
		$aSchema = $this->consoleInputSchema();
		if (PortalMode::Current() !== null) {
			$aSchema['properties']['action'] = [
				'type'        => 'string',
				'description' => 'For a new object: a create action id from core_class_list, which decides the class and presets the object as the portal does.',
			];
			$aSchema['properties']['from_id'] = [
				'type'        => 'integer',
				'description' => 'For an action that starts from an object: its id, a row of the action\'s from_list. 0 (the default) for one that starts from nothing.',
				'default'     => 0,
			];
		}

		return $aSchema;
	}

	/** @return array<string, mixed> */
	private function consoleInputSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'class'     => [
					'type'        => 'string',
					'description' => 'Class of the object.',
				],
				'attribute' => [
					'type'        => 'string',
					'description' => 'An external key of the class. core_class_schema says which attributes are keys and what they point at.',
				],
				'id'        => [
					'type'        => 'integer',
					'description' => 'An existing object, whose own fields narrow the list. Leave out for one being created.',
					'minimum'     => 1,
				],
				'values'    => [
					'type'                 => JsonPayload::MAP_TYPE,
					'description'          => 'Attribute code => value for the fields that narrow the list, on top of the existing object, or all of the new one. Nothing is saved.',
					'additionalProperties' => true,
				],
				'stimulus'  => [
					'type'        => 'string',
					'description' => 'With id: the stimulus whose form is offering the field.',
				],
				'contains'  => [
					'type'        => 'string',
					'description' => 'Only objects whose name contains this text.',
				],
				'limit'     => [
					'type'        => 'integer',
					'description' => 'Most objects to list.',
					'minimum'     => 1,
					'maximum'     => self::MAX_LIMIT,
					'default'     => self::DEFAULT_LIMIT,
				],
			],
			'required' => ['class', 'attribute'],
		];
	}

	/**
	 * @param string               $class     The class of the object, e.g. 'UserRequest'
	 * @param string               $attribute The external key, e.g. 'agent_id'
	 * @param int                  $id        An existing object, or 0 for one being created
	 * @param array<string, mixed> $values    Fields that narrow the list, set on the object in memory only
	 * @param string               $stimulus  The transition whose form offers the field, for an existing object
	 * @param string               $contains  Text the names must contain
	 * @param int                  $limit     Most objects to list
	 * @param string               $action    In portal mode, for a new object: the portal's create action
	 * @param int                  $from_id   In portal mode, the object the create action starts from
	 *
	 * @return mixed The class of the values, the objects as id and friendlyname, and whether the limit cut the list
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class or attribute is unknown, the attribute is no external key, access is denied, or the object is not found.
	 */
	public static function execute(
		string $class,
		string $attribute,
		int    $id = 0,
		array  $values = [],
		string $stimulus = '',
		string $contains = '',
		int    $limit = self::DEFAULT_LIMIT,
		string $action = '',
		int    $from_id = 0,
	): mixed
	{
		$class = trim($class);
		$attribute = trim($attribute);
		$stimulus = trim($stimulus);
		if ($class === '' || $attribute === '') {
			throw ToolRefusal::Because('Missing class or attribute argument.');
		}
		if ($id < 0) {
			throw ToolRefusal::Because("Invalid ID '{$id}'.");
		}
		if ($limit < 1 || $limit > self::MAX_LIMIT) {
			throw ToolRefusal::Because('Invalid limit. Please specify a limit between 1 and '.self::MAX_LIMIT.'.');
		}
		if ($stimulus !== '' && $id < 1) {
			throw ToolRefusal::Because('A stimulus is applied to an existing object: pass its id.');
		}

		// The change log is never an object here (it is asked again, with the rest, by the helper below).
		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}

		// The class, the attribute, the class it points at, every class the datamodel's filter names, and the exclusions.
		$sRefusal = AllowedValues::Refusal($class, $attribute, $contains);
		if ($sRefusal !== null) {
			throw ToolRefusal::Because($sRefusal);
		}

		$oAccess = self::portalRefusal(static fn () => ObjectAccess::Current());
		if ($id > 0 && (trim($action) !== '' || $from_id !== 0)) {
			throw ToolRefusal::Because('action and from_id prepare a new object: leave them out when id names one.');
		}

		$oObject = self::objectInMemory($oAccess, $class, $attribute, $id, $values, $stimulus, trim($action), $from_id);
		// Not where the object's form hides the key or a field the list follows (doc/adr/0004, Amendment 5).
		$sHidden = AllowedValues::HiddenRefusal($oObject, $attribute, $stimulus);
		if ($sHidden !== null) {
			throw ToolRefusal::Because($sHidden);
		}

		$sTarget = (string)MetaModel::GetAttributeDef($class, $attribute)->GetTargetClass();
		$bNamed = AllowedValues::IsNamed($sTarget);
		try {
			[$aRows, $bMore] = self::portalRefusal(static fn () => AllowedValues::Choices($oAccess, $oObject, $attribute, $contains, $limit, $bNamed));
		} catch (\Mcp\Server\Exception\ToolCallException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw ToolRefusal::Because("The objects '{$attribute}' accepts cannot be listed for this object.");
		}
		foreach ($aRows as $aRow) {
			ReadSummary::Note($sTarget, $aRow['id']);
		}

		$aResult = [
			'class'       => $class,
			'attribute'   => $attribute,
			'targetClass' => $sTarget,
			'values'      => $aRows,
			'total'       => count($aRows),
			'more'        => $bMore,
			'limit'       => $limit,
		];
		if ($bMore) {
			$aResult['note'] = 'The list was cut at the limit. Raise it, or narrow it with contains.';
		}
		if ($aRows !== [] && $bNamed) {
			$aResult['untrusted_text'] = ['fields' => ['friendlyname'], 'note' => UntrustedMarker::UNTRUSTED_NOTICE];
		}

		return ToolOutput::Json($aResult);
	}

	/**
	 * The object the list is asked about, built in memory: the existing one, a fresh copy of it with the pending fields
	 * set, or a new one with its fields. Never saved. Its fields are held to what a write of them would be
	 * (WriteValues), so a value that could not be set is refused here as there, and in portal mode to the portal's form.
	 *
	 * @param array<string, mixed> $aValues
	 */
	private static function objectInMemory(ObjectAccess $oAccess, string $sClass, string $sAttribute, int $iId, array $aValues, string $sStimulus, string $sAction, int $iFromId): DBObject
	{
		if ($iId > 0) {
			// The access path of core_object_get: the object gate before the object is read, so that a refusal cannot tell that it exists.
			$oFound = self::portalRefusal(static fn () => $oAccess->Readable($sClass, $iId))
				?? throw ToolRefusal::Because("Object {$sClass}::{$iId} not found.");
			$sFinal = get_class($oFound);
			if (ExclusionPolicy::ExcludesAttribute($sFinal, $sAttribute)) {
				throw ToolRefusal::Because(AllowedValues::UnknownAttribute($sClass, $sAttribute));
			}
			// A fresh instance, so that what is set below cannot reach the one the ORM caches.
			$oObject = (new DBObjectSet(ObjectQuery::ById($sFinal, $iId)))->Fetch() ?? $oFound;
			$oInstanceSet = DBObjectSet::FromObject($oObject);
			if ($sStimulus !== '') {
				if (!MetaModel::HasLifecycle($sFinal)) {
					throw ToolRefusal::Because("Class '{$sClass}' does not have a lifecycle, so it has no stimulus.");
				}
				if (!isset(MetaModel::EnumTransitions($sFinal, $oObject->GetState())[$sStimulus])) {
					throw ToolRefusal::Because("Invalid stimulus '{$sStimulus}' on {$sClass}::{$iId} in state '{$oObject->GetState()}'.");
				}
				if (!((MetaModel::EnumStimuli($sFinal)[$sStimulus] ?? null) instanceof \StimulusUserAction)) {
					throw ToolRefusal::Because("Stimulus '{$sStimulus}' is one iTop applies by itself, so it has no form.");
				}
				if (!UserRights::IsStimulusAllowed($sFinal, $sStimulus, $oInstanceSet)) {
					throw ToolRefusal::Because("Access denied: cannot apply stimulus '{$sStimulus}' to this object of class '{$sClass}'.");
				}
			}
		} else {
			// A new object as a create would make it: in portal mode one of the portal's create actions decides the class and
			// presets it (org_id, caller_id, the service), on the console the class named does.
			$oPrepared = self::portalRefusal(static fn () => $oAccess->Prepared($sAction, $iFromId));
			if ($oPrepared !== null && !is_a(get_class($oPrepared), $sClass, true)) {
				throw ToolRefusal::Because('This create action does not create a '.$sClass.'.');
			}
			$sFinal = $oPrepared === null ? $sClass : get_class($oPrepared);
			if (MetaModel::IsAbstract($sFinal)) {
				throw ToolRefusal::Because("Class '{$sClass}' is abstract: name the class of the object to create.");
			}
			if (ExclusionPolicy::ExcludesAttribute($sFinal, $sAttribute)) {
				throw ToolRefusal::Because(AllowedValues::UnknownAttribute($sClass, $sAttribute));
			}
			$oObject = $oPrepared ?? MetaModel::NewObject($sFinal);
			$oInstanceSet = null;
		}

		// The mode's form: the portal lets the user set the key and the fields given, in the form of this stimulus or the edit form.
		$sModeRefusal = self::portalRefusal(static fn () => ($sStimulus === '' ? null : $oAccess->RefusalToApply($oObject, $sStimulus))
			?? $oAccess->RefusalToSet($oObject, [$sAttribute => null] + $aValues, $sStimulus));
		if ($sModeRefusal !== null) {
			throw ToolRefusal::Because($sModeRefusal);
		}

		if ($aValues !== []) {
			[$aValidated, $aIssues] = WriteValues::Validated($oObject, $sFinal, $aValues, $oInstanceSet, $sStimulus === '' ? null : $sStimulus);
			if ($aIssues === []) {
				foreach ($aValidated as $sAttCode => $mValue) {
					try {
						$oObject->Set($sAttCode, $mValue);
					} catch (\Throwable $e) {
						$aIssues[$sAttCode] = "Invalid value for attribute '{$sAttCode}'.";
					}
				}
			}
			// Once set, as a write checks them: among the values the datamodel allows for each, and inside the mode's reach
			// (the portal's scope), so that a list is never computed from a value this account could not write.
			if ($aIssues === []) {
				$aIssues = EditPolicy::RefusalsForExternalKeys($oObject, array_keys($aValidated)) + $oAccess->RefusalsForReach($oObject, array_keys($aValidated));
			}
			if ($aIssues !== []) {
				throw ToolRefusal::Because('The fields given cannot be set on this object, so the list cannot be asked for them: '.implode(', ', $aIssues));
			}
		}

		return $oObject;
	}
}
