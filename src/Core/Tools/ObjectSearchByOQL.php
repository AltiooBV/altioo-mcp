<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\AbstractObjectSearch;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ClassRefusal;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectHistory;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectQuery;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Altioo\iTop\Extension\MCP\Service\Read\ShownSet;
use Mcp\Server\Exception\ToolCallException;
use DBObjectSearch;
use DBObjectSet;
use UserRights;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Helper\FilterDate;

/**
 * Search iTop objects using OQL.
 *
 * Example OQL: SELECT UserRequest WHERE status = 'open'
 *
 * @internal
 * @since 1.0.0
 */
class ObjectSearchByOQL extends AbstractObjectSearch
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
		return 'Search Objects by OQL';
	}

	public function getDescription(): ?string
	{
		return 'List or search objects with an OQL query: joins, LIKE, comparisons, any condition. Returns id and friendlyname unless output_fields names more. Count with core_object_count, not by paging. core_class_schema gives the attribute codes. '
			.FilterDate::InstanceHint(false);
	}


	public function getInputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'oql' => [
					'type'                 => 'string',
					'description'          => 'The OQL query to execute. OQL has no ORDER BY clause; sort with order_by instead. '
						.'SELECT on a parent class covers its subclasses, and each row reports its own class.',
				],
			] + self::fieldsSchemaProperties() + self::pagingSchemaProperties() + self::orderingSchemaProperties() + self::archivedSchemaProperty() + self::auditSchemaProperties() + self::actionsSchemaProperties(),
			'required' => ['oql'],
		];
	}

	/**
	 * @param string $oql The OQL query to execute, e.g. 'SELECT UserRequest WHERE status = "open"'
	 * @param int $limit Maximum number of results to return (default: 50, max: 1000)
	 * @param int $offset Number of results to skip for pagination (default: 0)
	 * @param string $order_by Attribute code to sort on; '' for the order the datamodel declares
	 * @param string $order_direction 'asc' or 'desc'
	 * @param string $output_fields Comma-separated attribute codes to return, or '*' for all of them
	 * @param bool $audit Also report when each object was created and last changed, and by whom; limited to a page of ObjectHistory::MAX_AUDIT_PAGE objects
	 * @param bool $actions Also report, per object, the write gates answered for that object and the stimuli its state accepts; same page limit
	 * @param string $archived 'exclude' (default), 'include' or 'only'
	 * @return array An array containing the class, total count, limit, offset, and list of matching objects with their attributes
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the OQL query is invalid, if the class is unknown, or if access is denied.
	 */
	public static function execute(
		string $oql,
		int    $limit = self::DEFAULT_LIMIT,
		int    $offset = self::DEFAULT_OFFSET,
		string $order_by = '',
		string $order_direction = self::DEFAULT_SORT,
		string $output_fields = ObjectSerializer::DEFAULT_LIST_FIELDS,
		bool   $audit = false,
		bool   $actions = false,
		string $archived = self::DEFAULT_ARCHIVED,
	): mixed
	{
		if ($limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT) {
			throw ToolRefusal::Because("Invalid limit. Please specify a limit between ".self::MIN_LIMIT." and ".self::MAX_LIMIT.".");
		}
		if ($offset < self::MIN_OFFSET) {
			throw ToolRefusal::Because("Invalid offset. Please specify a non-negative offset.");
		}

		ObjectQuery::CheckQuery($oql);
		$sUnproved = ExclusionSearches::OqlRefusal($oql);
		if ($sUnproved !== null) {
			throw ToolRefusal::Because($sUnproved);
		}

		$oSearch = DBObjectSearch::FromOQL($oql);
		$class  = $oSearch->GetClass();
		self::applyArchived($oSearch, $class, $archived);

		// The class comes from the query rather than from an argument, which is
		// exactly why this one matters: "SELECT CMDBChangeOpSetAttributeScalar"
		// is the shortest way round every gate core_object_history applies.
		if (ChangeLogReservation::IsReserved($class)) {
			throw ToolRefusal::Because(ChangeLogReservation::Refusal($class));
		}

		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ)) {
			throw ToolRefusal::Because(ClassRefusal::Unreadable($class)); // exists, but not for this account to read
		}

		if (!UserRights::IsActionAllowed($class, UR_ACTION_BULK_READ)) {
			throw ToolRefusal::Because("Bulk read access denied to class '{$class}'.");
		}

		// Every other class the query names - a joined one, a sub-query's, a union branch's - is asked the
		// same, in the same words as selecting it: a join answers whether a row of that class matches, which is
		// reading it (ADR 0023). The selected class is among them and has answered above.
		foreach (ExclusionSearches::ClassesNamed($oql) as $sNamed) {
			if (ChangeLogReservation::IsReserved($sNamed)
				|| !UserRights::IsActionAllowed($sNamed, UR_ACTION_READ)
				|| !UserRights::IsActionAllowed($sNamed, UR_ACTION_BULK_READ)) {
				throw ToolRefusal::Because(ClassRefusal::Unreadable($sNamed));
			}
		}

		$aOrderBy = self::orderBy($class, $order_by, $order_direction);
		$aFields = self::fieldsForPage($class, $output_fields, $limit);

		$aResults = [];
		$oSearch = ExclusionSearches::Narrowed($oSearch, $class);
		// A condition, a join or a sort on a field an object's form hides reads it as empty there (doc/adr/0004, Amendment 3).
		$aGuarded = FormHiding::Guard($oSearch);
		$oSet = new DBObjectSet($oSearch, $aOrderBy, [], null, $limit, $offset);
		if (!UserRights::IsActionAllowed($class, UR_ACTION_READ, $oSet)) {
			return ToolOutput::Json([
				'class' => $class,
				'oql' => $oql,
				'total'   => 0,
				'limit'   => $limit,
				'offset'  => $offset,
				'objects' => $aResults, // hides objects that the user shouldn't see
			] + self::pagingFooter(0, $limit, $offset));
		}

		// Execute the search and fetch results
		try {
			// Measured on the page this call returns, not on the limit it
			// allows: the cost is a question per object served, and four
			// matches under the default limit of 50 are four questions.
			$aPage = ShownSet::Page($oSearch, $aOrderBy, $limit, $offset, $aGuarded);
			if ($aPage['refusal'] !== null) {
				throw ToolRefusal::Because($aPage['refusal']);
			}
			$iTotal = $aPage['total'];
			self::refuseUnattributablePage($audit, self::pageSize($iTotal, $limit, $offset), $actions);

			$aResults = [];
			foreach ($aPage['objects'] as $oObject) {
				$sObjectFinalClass = self::finalClassIfReadable($oObject, $class);
				if ($sObjectFinalClass === null) {
					continue;
				}

				$aResults[] = self::serializeObject($oObject, $sObjectFinalClass, $aFields, $audit, $actions);
			}

			return ToolOutput::Json(UntrustedMarker::MarkRows([
				'class' => $class,
				'oql'       => $oql,
				'total'     => $iTotal,
				'limit'     => $limit,
				'offset'    => $offset,
				'objects'   => $aResults,
			] + self::pagingFooter($iTotal, $limit, $offset), $aResults, $class));
		} catch (ToolCallException $e) {
			// The refusal above, which the catch-all below would make opaque.
			throw $e;
		} catch (\OQLException $e) {
			// Building a DBObjectSet runs no query - it assigns and returns -
			// so a malformed filter can only surface here, where the set is
			// first read. Probing for it beforehand caught nothing.
			throw ToolRefusal::Because("Invalid filter condition. ".$e->getMessage());
		} catch (\Throwable $e) {
			// The OQLException above is the one a caller can act on, and it
			// keeps its message. Anything else came out of the query layer.
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to execute the search', $e));
		}
	}
}
