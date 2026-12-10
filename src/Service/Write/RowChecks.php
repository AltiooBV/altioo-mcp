<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Write;

use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use DBObject;
use Dict;
use MetaModel;
use ormLinkSet;
use Throwable;

/**
 * The rows a write would add or change in the object's link sets, held to what iTop checks of their values.
 *
 * DBObject::CheckToWrite() looks at the object and not at its rows: those are checked when each is written, after the
 * object, so a work order without its team passed the dry run and the write then failed as a fault of the server
 * (live check of 2026-12-10, R35-1).
 *
 * Only the values are asked, column by column. A rule of the row's own class may read the object the row hangs on, which
 * on a create does not exist yet, so those stay with the write.
 *
 * @internal
 * @since 2.2.0
 */
final class RowChecks
{
	/** @return array<int, string> What is wrong, in iTop's words, each with the list and the row it is about. */
	public static function Issues(DBObject $oHost): array
	{
		$aIssues = [];
		/** @var array<string, mixed> $aChanges */
		$aChanges = $oHost->ListChanges();
		foreach (array_keys($aChanges) as $sAttCode) {
			$oAttDef = MetaModel::GetAttributeDef(get_class($oHost), $sAttCode);
			$oSet = $oAttDef->IsLinkSet() ? $oHost->Get($sAttCode) : null;
			if (!$oSet instanceof ormLinkSet || !$oSet->HasDelta()) {
				continue;
			}

			$iNew = 0;
			foreach ($oSet->ListModifiedLinks() as $oRow) {
				$bNew = $oRow->IsNew();
				if (!$bNew && !$oRow->IsModified()) {
					continue; // a row that is removed
				}
				$sRow = $bNew ? 'new row '.(++$iNew) : 'changed row '.(int)$oRow->GetKey();
				foreach (self::issuesOf($oHost, $oRow, (string)$oAttDef->GetExtKeyToMe()) as $sIssue) {
					$aIssues[] = "In '{$sAttCode}', {$sRow} ({$oAttDef->GetLinkedClass()}): {$sIssue}";
				}
			}
		}

		return $aIssues;
	}

	/** @return array<int, string> */
	private static function issuesOf(DBObject $oHost, DBObject $oRow, string $sToHost): array
	{
		$sClass = get_class($oRow);
		try {
			// What the write does first: the row points at its object, and its class fills in what it computes.
			if (!$oHost->IsNew()) {
				$oRow->Set($sToHost, $oHost->GetKey());
			}
			$oRow->DoComputeValues();

			$aIssues = [];
			/** @var array<string, mixed> $aChanges */
			$aChanges = $oRow->ListChanges();
			foreach (array_keys($aChanges) as $sCode) {
				$mResult = $sCode === $sToHost ? true : $oRow->CheckValue($sCode);
				if ($mResult !== true) {
					// As DBObject::DoCheckToWrite() words it.
					$aIssues[] = Dict::Format('Core:CheckValueError', $oRow->GetLabel($sCode), $sCode, (string)$mResult);
				}
			}
			$aServed = array_values(ExclusionPolicy::WithoutExcluded($sClass, DryRun::WithoutQuotedFiles($sClass, $aIssues)));

			return array_merge($aIssues !== [] && $aServed === [] ? ['it cannot be written as described.'] : $aServed, self::Issues($oRow));
		} catch (Throwable $e) {
			// A row that cannot be asked is the write's to judge, as every row was.
			ErrorReport::Log("Could not check a {$sClass} row before the write: ".get_class($e));

			return [];
		}
	}
}
