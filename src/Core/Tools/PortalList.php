<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Core\Tools;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalBricks;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalRows;
use Altioo\iTop\Extension\MCP\Service\Read\UntrustedMarker;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Altioo\iTop\Extension\MCP\Service\Read\ShownSet;
use DBObjectSet;
use DBSearch;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use MetaModel;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;

/**
 * Runs one of the lists the portal shows this user: a ManageBrick, one of
 * its tabs, or a BrowseBrick level.
 *
 * The client names the list and never sends a query
 * (doc/adr/0001-portal-mode-bricks-bound-discovery.md). The brick's own query
 * is run here, intersected with the scope of its class, as the portal runs it;
 * a tab adds the condition the brick gives it, and a search adds the portal's
 * own naive full-text match on the columns the list shows. So "what is the
 * status of my requests" is the ongoing-tickets list, and a FAQ search is the
 * FAQ level with a search - each bounded the way the portal bounds it.
 *
 * A BrowseBrick level below the first can be narrowed to one parent, which
 * must itself be one of the parent level's rows: a path is checked level by
 * level, so a parent the user could not have clicked on lists nothing.
 *
 * @internal
 * @since 1.2.0
 */
class PortalList extends AbstractPortalTool
{
	private const DEFAULT_LIMIT = 20;

	/** Each word is a condition on every column the list shows, and the portal sets no limit of its own. */
	private const MAX_SEARCH_WORDS = 10;
	private const MAX_LIMIT = 100;

	protected function defaultTitle(): string
	{
		return 'List from the Portal';
	}

	public function getDescription(): ?string
	{
		return 'Run one of the lists this user\'s portal shows them, as the portal runs it: the brick\'s own query, limited to what the portal\'s scopes let them read. '
			.'Call core_class_list for the lists this portal has: pick one by title and class, as ids differ from one portal to another. Lists are already this user\'s own: pass no contact id. A list with tabs can be narrowed to one; without one it covers every tab. A list with a parent is a browse level: parent_id narrows it to the children of one row of its parent list, which is how a hierarchy (a service catalogue, FAQ categories) is walked down. '
			.'search matches words in the columns the list shows, all of them required; quote a phrase to match it whole. '
			.'Each row carries its class and id, for core_object_get.';
	}

	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations(
			title: $this->getTitle() ?? 'List from the portal',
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
				'list'      => [
					'type'        => 'string',
					'description' => 'A list id from core_class_list.',
				],
				'tab'       => [
					'type'        => 'string',
					'description' => 'One of the list\'s tabs, by id. Empty (the default) covers every tab.',
					'default'     => '',
				],
				'parent_id' => [
					'type'        => 'integer',
					'description' => 'For a browse level below the first: the id of the row above it to list the children of. 0 (the default) lists the whole level.',
					'default'     => 0,
				],
				'search'    => [
					'type'        => 'string',
					'description' => 'Words to look for in the columns the list shows. Empty (the default) lists everything.',
					'default'     => '',
				],
				'limit'     => [
					'type'        => 'integer',
					'description' => 'Maximum number of rows to return.',
					'default'     => self::DEFAULT_LIMIT,
					'minimum'     => 1,
					'maximum'     => self::MAX_LIMIT,
				],
				'offset'    => [
					'type'        => 'integer',
					'description' => 'Number of rows to skip; pass back the next_offset of the previous page.',
					'default'     => 0,
					'minimum'     => 0,
				],
			],
			'required'   => ['list'],
		];
	}

	/**
	 * @param string $list      A list id from core_class_list
	 * @param string $tab       One of its tabs, or '' for all of them
	 * @param int    $parent_id For a browse level, the row above to list the children of; 0 for the whole level
	 * @param string $search    Words to look for in the list's columns
	 * @param int    $limit     Maximum number of rows
	 * @param int    $offset    Rows to skip
	 *
	 * @return mixed The list, the tab, the rows and whether there are more
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) if the list is not one the portal offers, or the portal cannot be read
	 */
	public static function execute(string $list, string $tab = '', int $parent_id = 0, string $search = '', int $limit = self::DEFAULT_LIMIT, int $offset = 0): mixed
	{
		if ($limit < 1 || $limit > self::MAX_LIMIT) {
			throw ToolRefusal::Because('Invalid limit. Please specify a limit between 1 and '.self::MAX_LIMIT.'.');
		}
		if ($offset < 0) {
			throw ToolRefusal::Because('Invalid offset. Please specify a non-negative offset.');
		}

		$aResolved = self::Resolve($list, $tab, $parent_id);
		$oPolicy = $aResolved['policy'];
		$aList = $aResolved['list'];
		$sClass = $aResolved['class'];

		try {
			$oQuery = $aResolved['query'];
			if ($oQuery === null) {
				return ToolOutput::Json(self::answer($list, $tab, $parent_id, $sClass, 0, $limit, $offset, []));
			}

			$fKeep = self::addSearch($oQuery, $sClass, $aList['columns'], $search);

			$aPage = ShownSet::Page($oQuery, self::order($aList, $sClass), $limit, $offset, ['php' => [], 'nested' => false], $fKeep);
			if ($aPage['refusal'] !== null) {
				throw ToolRefusal::Because($aPage['refusal']);
			}
			$aRows = [];
			foreach ($aPage['objects'] as $oObject) {
				$aRows[] = self::serialized($oObject, $aList['columns']);
			}

			return ToolOutput::Json(UntrustedMarker::MarkRows(self::answer($list, $tab, $parent_id, $sClass, $aPage['total'], $limit, $offset, $aRows), $aRows, $sClass)
				+ self::tabsOf($oPolicy, $aList, $sClass));
		} catch (ToolCallException $oException) {
			throw $oException;
		} catch (\Throwable $oException) {
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to run the portal list', $oException));
		}
	}

	/**
	 * A list the portal offers this user, and the query that bounds it: what
	 * {@see execute()} runs, and what a tool that counts or groups the same
	 * rows runs instead, so that neither can see a row the other would not.
	 *
	 * The refusals are the list's own and quote nothing the client sent.
	 *
	 * @return array{policy: PortalPolicy, list: array<string, mixed>, class: string, query: ?DBSearch} The query is null when the list can hold nothing for this user.
	 *
	 * @throws \Mcp\Server\Exception\ToolCallException (see ToolRefusal) When the list, the tab or the parent is not one the portal offers.
	 *
	 * @since 1.3.0
	 */
	public static function Resolve(string $list, string $tab, int $parent_id): array
	{
		$oPolicy = self::policy();

		$aList = $oPolicy->ListDefinition(trim($list));
		if ($aList === null || $oPolicy->ReadSet((string)$aList['class']) === null) {
			// Not quoted back: a list id is the client's text, and an unknown
			// one and one the scopes empty answer alike.
			throw ToolRefusal::Because('The portal offers no such list. Call core_class_list for the lists it offers.');
		}

		$sClass = (string)$aList['class'];
		self::refuseReserved($sClass);

		try {
			$oQuery = PortalRows::ListQuery($oPolicy, $aList, trim($tab), $parent_id);
		} catch (ToolCallException $oException) {
			throw $oException;
		} catch (\Throwable $oException) {
			throw ToolRefusal::Because(ErrorReport::OpaqueFailure('Failed to run the portal list', $oException));
		}

		return ['policy' => $oPolicy, 'list' => $aList, 'class' => $sClass, 'query' => $oQuery];
	}

	/**
	 * The portal's search, on the same terms as its ManageBrick's: each word
	 * required, a quoted phrase matched whole, over the columns the list
	 * shows - an external key through the name of what it points at.
	 *
	 * A column the object's form hides is not looked in on that object (doc/adr/0004, Amendment 3).
	 *
	 * @param array<int, string> $aColumns
	 *
	 * @return (\Closure(\DBObject): bool)|null What is still to be asked of each object, on a class whose PHP decides what it hides.
	 */
	private static function addSearch(DBSearch $oQuery, string $sClass, array $aColumns, string $sSearch): ?\Closure
	{
		$sSearch = trim($sSearch);
		if ($sSearch === '') {
			return null;
		}

		$aAttCodes = [];
		foreach (array_merge(['friendlyname'], $aColumns) as $sAttCode) {
			if (!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
				continue;
			}
			$aAttCodes[] = MetaModel::GetAttributeDef($sClass, $sAttCode)->IsExternalKey() ? $sAttCode.'_friendlyname' : $sAttCode;
		}
		$aAttCodes = array_values(array_unique(array_filter(
			$aAttCodes,
			// Nor a name an exclusion reaches (doc/adr/0012, Amendment 3): a search over it is a search of what it quotes.
			static fn (string $sAttCode): bool => MetaModel::IsValidAttCode($sClass, $sAttCode) && !ExclusionPolicy::ExcludesAttribute($sClass, $sAttCode)
		)));
		// A key's name stays a column the search looks in, as iTop's own portal searches the columns its lists show, a name
		// the read withholds included (doc/adr/0030, Amendment 1; decided by Guy Couronne, 2026-12-09).
		if ($aAttCodes === []) {
			throw ToolRefusal::Because('This list shows no column a search can look in.');
		}

		$aNeedles = preg_match('/^"(.*)"$/', $sSearch, $aMatches) === 1
			? [$aMatches[1]]
			: array_values(array_filter(explode(' ', $sSearch), static fn (string $s): bool => $s !== ''));
		if (count($aNeedles) > self::MAX_SEARCH_WORDS) {
			throw ToolRefusal::Because(sprintf('A search takes at most %d words; narrow it, or quote a phrase to match it whole.', self::MAX_SEARCH_WORDS));
		}
		FormHiding::GuardAdded($oQuery, static function (DBSearch|\DBObjectSearch $oSearch) use ($aAttCodes, $aNeedles): void {
			foreach ($aNeedles as $sNeedle) {
				$oSearch->AddCondition_FullTextOnAttributes($aAttCodes, $sNeedle);
			}
		});

		return FormHiding::DecidedInPhp($sClass)
			? static fn (\DBObject $oObject): bool => ShownSet::ShowsWords($oObject, $aAttCodes, $aNeedles)
			: null;
	}

	/**
	 * Newest first for a ManageBrick, which lists what the user filed; a
	 * browse level by what it shows first, its name. The id breaks ties so
	 * that paging is stable.
	 *
	 * @param array<string, mixed> $aList
	 *
	 * @return array<string, bool>
	 */
	private static function order(array $aList, string $sClass): array
	{
		if ($aList['kind'] === PortalBricks::BRICK_BROWSE) {
			$sFirst = $aList['columns'][0] ?? null;
			if (is_string($sFirst) && MetaModel::IsValidAttCode($sClass, $sFirst)) {
				return [$sFirst => true, 'id' => true];
			}
		}

		return ['id' => false];
	}

	/**
	 * The tabs of a ManageBrick list made of groups, each with how many rows
	 * it holds for this user, as the portal counts them on its tab headers.
	 *
	 * @param array<string, mixed> $aList
	 *
	 * @return array<string, mixed>
	 */
	private static function tabsOf(PortalPolicy $oPolicy, array $aList, string $sClass): array
	{
		if ($aList['tabs'] === []) {
			return [];
		}

		/** @var array<string, string> $aConditions */
		$aConditions = $aList['tabs'];

		$aTabs = [];
		foreach (array_map('strval', array_keys($aConditions)) as $sTab) {
			$oTab = $oPolicy->Bounded(PortalRows::TabQuery(DBSearch::FromOQL((string)$aList['oql']), $aList, $sTab), $sClass);
			// Counted as the rows are listed: without the rows of an excluded subclass (doc/adr/0012).
			$aTabs[] = ['tab' => $sTab, 'count' => $oTab === null ? 0 : (new DBObjectSet(ExclusionSearches::Narrowed($oTab, $sClass)))->Count()];
		}

		return ['tabs' => $aTabs];
	}

	/**
	 * @param array<int, array<string, mixed>> $aRows
	 *
	 * @return array<string, mixed>
	 */
	private static function answer(string $sList, string $sTab, int $iParent, string $sClass, int $iTotal, int $iLimit, int $iOffset, array $aRows): array
	{
		$iNext = $iOffset + $iLimit;

		return [
			'list'        => $sList,
			'tab'         => $sTab === '' ? null : $sTab,
			'parent_id'   => $iParent > 0 ? $iParent : null,
			'class'       => $sClass,
			'total'       => $iTotal,
			'objects'     => $aRows,
			'has_more'    => $iNext < $iTotal,
			'next_offset' => $iNext < $iTotal ? $iNext : null,
		];
	}
}
