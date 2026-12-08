<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\McpEvals;

/**
 * The harness's stand-in for a client's tool search: BM25 over each served tool's name, title and
 * description. The ranking is ours, not any client's (ADR 0008, Amendment 1).
 *
 * @internal
 */
final class ToolSearch
{
	private const STOP = ['a', 'an', 'the', 'to', 'for', 'of', 'in', 'on', 'as', 'and', 'or', 'this', 'that', 'with', 'by', 'is', 'are', 'be', 'it', 'its'];

	/**
	 * The names of the tools matching, best first. `select:a,b` (or a tool's exact name) picks by
	 * name, as clients also allow.
	 *
	 * @param array<int, array<string, mixed>> $aTools As tools/list answered.
	 *
	 * @return array<int, string>
	 */
	public static function Find(array $aTools, string $sQuery, int $iLimit = 5): array
	{
		$aNames = array_column($aTools, 'name');
		$sSelect = str_starts_with($sQuery, 'select:') ? substr($sQuery, 7) : $sQuery;
		$aPicked = array_values(array_intersect(array_map('trim', explode(',', $sSelect)), $aNames));
		if ($aPicked !== [] || str_starts_with($sQuery, 'select:')) {
			return $aPicked;
		}

		$aDocs = [];
		foreach ($aTools as $aTool) {
			$sTitle = (string)($aTool['title'] ?? $aTool['annotations']['title'] ?? '');
			$aDocs[$aTool['name']] = self::Words($aTool['name'].' '.$sTitle.' '.($aTool['description'] ?? ''));
		}
		if ($aDocs === []) {
			return [];
		}
		$fAverage = max(1.0, array_sum(array_map('count', $aDocs)) / count($aDocs));
		$aFrequency = [];
		foreach ($aDocs as $aWords) {
			foreach (array_unique($aWords) as $sWord) {
				$aFrequency[$sWord] = ($aFrequency[$sWord] ?? 0) + 1;
			}
		}

		$aScores = [];
		foreach ($aDocs as $sName => $aWords) {
			$aCounts = array_count_values($aWords);
			$fScore = 0.0;
			foreach (self::Words($sQuery) as $sWord) {
				if (!isset($aCounts[$sWord])) {
					continue;
				}
				$fIdf = log(1 + (count($aDocs) - $aFrequency[$sWord] + 0.5) / ($aFrequency[$sWord] + 0.5));
				$fScore += $fIdf * $aCounts[$sWord] * 2.2 / ($aCounts[$sWord] + 1.2 * (0.25 + 0.75 * count($aWords) / $fAverage));
			}
			if ($fScore > 0) {
				$aScores[$sName] = $fScore;
			}
		}
		arsort($aScores);

		return array_slice(array_keys($aScores), 0, $iLimit);
	}

	/** @return array<int, string> Lower-case words, stop words dropped, common suffixes cut. */
	private static function Words(string $sText): array
	{
		preg_match_all('/[a-z0-9]+/', strtolower($sText), $aMatches);
		$aWords = [];
		foreach ($aMatches[0] as $sWord) {
			if (in_array($sWord, self::STOP, true)) {
				continue;
			}
			foreach (['ing', 'ed', 'es', 's'] as $sSuffix) {
				if (strlen($sWord) > 4 && str_ends_with($sWord, $sSuffix)) {
					$sWord = substr($sWord, 0, -strlen($sSuffix));
					break;
				}
			}
			$aWords[] = $sWord;
		}

		return $aWords;
	}
}
