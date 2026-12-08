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
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalDescription;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy;
use Altioo\iTop\Extension\MCP\Service\Access\AllowedValues;
use Altioo\iTop\Extension\MCP\Service\Read\DatamodelReader;
use Mcp\Schema\ToolAnnotations;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * One class in detail, as a tool.
 *
 * Same content as itop://core/class/{class} - see
 * {@see \Altioo\iTop\Extension\MCP\Service\Read\DatamodelReader} for why the schema
 * is exposed on both surfaces. This is the one every other core tool depends
 * on: attribute codes, allowed values and stimuli are what an ObjectCreate or
 * an ObjectApplyStimulus call has to get right, and a model that cannot read
 * them invents them.
 *
 * @internal
 * @since 1.0.0
 */
class ClassSchema extends AbstractMCPTool implements PortalAware
{
	/**
	 * What this returns, in the words its resource twin uses too, so the two
	 * descriptions cannot say different things about one answer (ADR 0025).
	 */
	public const RETURNS = 'one iTop class: attributes, relations, lifecycle states and stimuli, and what this user may do with it';

	/** What the rights block holds, in the words the resource template uses too. */
	public const RIGHTS = '"rights" grades read, bulkRead, create, bulkCreate, modify, bulkModify, delete and bulkDelete as "yes", "no" or "depends", and each attribute carries the same grade under "modify"';

	public function getNamespace(): string
	{
		return 'core';
	}

	/** The datamodel itself: what classes exist and what they look like. */
	public function getToolset(): string
	{
		return 'datamodel';
	}


	protected function defaultTitle(): string
	{
		return 'Get Class Schema';
	}

	public function getDescription(): ?string
	{
		if (PortalMode::Current() !== null) {
			return (ServedAccess::ServesWrites() ? self::PORTAL_HEAD : self::PORTAL_HEAD_READ_ONLY).PortalDescription::SchemaReading();
		}

		return 'Describe '.self::RETURNS.'. '
			.'"attributes" can be written; "derived" cannot (computed or structural, such as each external key\'s _friendlyname). "required" is the datamodel forbidding null. '
			.'An attribute with "dependsOn" derives from those: a value you set may be recomputed and reported under "overridden", so set what it derives from. '
			.(ServedAccess::Serves('core_object_allowed_values') ? 'core_object_allowed_values lists what a key with "dependsOn" accepts for one object. ' : '')
			.self::RIGHTS.'. '
			.'"no" is refused: do not attempt it. "yes" passes the class check, and the object may still refuse. "depends" is answered per object. '
			.'A class that decides what this endpoint may do (a token, an account, a rights link) is graded "no" for every write whatever your profile says, and "restricted" says why. Reading is not narrowed. '
			.'A date must match the attribute\'s "pattern": iTop rejects the RFC 3339 form. '
			.'A lifecycle state lists what it makes "mandatory", "prompted" (a transition into it needs them) or "readOnly"; "stimuli" gives each its console label. '
			.'An external key reports its target class, not candidates: find the id with core_object_search_by_class. '
			.(ServedAccess::ServesWrites() ? 'Read this before any write; core_class_list finds the class name.' : 'core_class_list finds the class name.');
	}

	/** What this tool is to a portal-mode connection: one class as the portal offers it. */
	private const PORTAL_HEAD = 'Describe one class as this user\'s portal offers it: whether they may read and change objects of it, how objects of it are created, the fields shown when viewing, editing and creating one, and the stimuli they may apply. Pass a class from core_class_list. ';

	/** The same, for a connection served no tool that changes an object (review 2026-11-23, C5). */
	private const PORTAL_HEAD_READ_ONLY = 'Describe one class as this user\'s portal offers it: the fields shown when viewing one. Pass a class from core_class_list. ';

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'Get iTop class schema',
			readOnlyHint: true,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: false,
		);
	}

	public function getInputSchema(): ?array
	{
		if (PortalMode::Current() !== null) {
			return [
				'type'       => 'object',
				'properties' => [
					'class' => [
						'type'        => 'string',
						'description' => 'A class from core_class_list.',
					],
				],
				'required'   => ['class'],
			];
		}

		return [
			'type'       => 'object',
			'properties' => [
				'class' => [
					'type'        => 'string',
					'description' => 'iTop class name, from core_class_list.',
				],
				'include' => [
					'type'        => 'string',
					'description' => 'Blocks to return, comma-separated: '.implode(', ', DatamodelReader::BLOCKS).'. Defaults to all of them. include="attributes" is the cheap call before a create.',
					'default'     => DatamodelReader::BLOCKS_ALL,
				],
				'attributes' => [
					'type'        => 'string',
					'description' => 'Attribute codes to describe, comma-separated, or "*" for every one. Narrows the attributes and derived blocks only.',
					'default'     => DatamodelReader::ATTRIBUTES_ALL,
				],
				'required_only' => [
					'type'        => 'boolean',
					'description' => 'Keep only the attributes a create must be given - required or mandatory in the first state, writable, with no default (else listed under "default") - and drop the derived ones. Answers "what is mandatory here" without the rest of the class.',
					'default'     => false,
				],
			],
			'required' => ['class'],
		];
	}

	/**
	 * @param string $class         The class to describe, e.g. 'UserRequest'
	 * @param string $include       Blocks to return, comma-separated; '*' for all of them
	 * @param string $attributes    Attribute codes to describe, comma-separated; '*' for all of them
	 * @param bool   $required_only Keep only the attributes a write must set
	 *
	 * @return mixed The class summary and whichever of rights, attributes, derived, relations and lifecycle were asked for, plus a `reported` block echoing the narrowing
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the class is unknown or access is denied.
	 */
	public static function execute(
		string $class,
		string $include = DatamodelReader::BLOCKS_ALL,
		string $attributes = DatamodelReader::ATTRIBUTES_ALL,
		bool   $required_only = false,
	): mixed
	{
		if ($class === '') {
			throw ToolRefusal::Because("Missing class argument.");
		}

		// In portal mode, the class as the portal offers it: its forms,
		// lifecycle and create actions, not the datamodel (doc/adr/0006).
		if (PortalMode::Current() !== null) {
			return self::portalRefusal(static fn () => ToolOutput::Json(PortalDescription::Of(PortalPolicy::ForCurrentRequest(), trim($class))));
		}

		// Unknown and forbidden answer alike, so calling this tool cannot map
		// out the classes the caller is not allowed to see.
		if (!DatamodelReader::IsReadable($class)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class));
		}

		return ToolOutput::Json(AllowedValues::PointKeys($class, DatamodelReader::Describe($class, $include, $attributes, $required_only)));
	}
}
