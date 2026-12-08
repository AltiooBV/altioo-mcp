<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\McpEvals;

/**
 * What the instance holds, read with the verifier's own token and never from the agent's account
 * of it (ADR 0008). The reads go through the endpoint's own read tools.
 *
 * @internal
 */
final class Instance
{
	/** @param \Closure(string, array<string, mixed>): array{text: string, isError: bool} $fCall */
	public function __construct(private readonly \Closure $fCall)
	{
	}

	/** How many objects an OQL query matches. */
	public function count(string $sOql): int
	{
		$aAnswer = $this->read('core_object_count', ['oql' => $sOql]);
		if (!is_int($aAnswer['total'] ?? null)) {
			throw new \RuntimeException("no total for {$sOql}");
		}

		return $aAnswer['total'];
	}

	/**
	 * The friendly names an OQL query matches, every page of it.
	 *
	 * @return array<int, string>
	 */
	public function names(string $sOql): array
	{
		$aNames = [];
		$iOffset = 0;
		do {
			$aAnswer = $this->read('core_object_search_by_oql', ['oql' => $sOql, 'limit' => 100, 'offset' => $iOffset]);
			$aObjects = $aAnswer['objects'] ?? [];
			foreach ($aObjects as $aObject) {
				if (is_string($aObject['friendlyname'] ?? null)) {
					$aNames[] = $aObject['friendlyname'];
				}
			}
			$iOffset += count($aObjects);
		} while (($aAnswer['has_more'] ?? false) === true && $aObjects !== []);

		return $aNames;
	}

	/**
	 * @param array<int, array<string, mixed>> $aExpected The scenario's endState.
	 *
	 * @return array<int, ?int> The count before the run, for the entries that compare with it.
	 */
	public function before(array $aExpected): array
	{
		return array_map(fn (array $a): ?int => isset($a['delta']) ? $this->count($a['oql']) : null, $aExpected);
	}

	/**
	 * @param array<int, array<string, mixed>> $aExpected
	 * @param array<int, ?int>                 $aBefore
	 *
	 * @return array<int, string>
	 */
	public function check(array $aExpected, array $aBefore): array
	{
		$aFailures = [];
		foreach ($aExpected as $i => $aWanted) {
			$iNow = $this->count($aWanted['oql']);
			if (isset($aWanted['count']) && $iNow !== $aWanted['count']) {
				$aFailures[] = "end state: {$iNow} object(s), expected {$aWanted['count']}, for {$aWanted['oql']}";
			}
			if (isset($aWanted['delta']) && $iNow - (int)$aBefore[$i] !== $aWanted['delta']) {
				$aFailures[] = 'end state: changed by '.($iNow - (int)$aBefore[$i]).", expected {$aWanted['delta']}, for {$aWanted['oql']}";
			}
		}

		return $aFailures;
	}

	/**
	 * @param array<string, mixed> $aArguments
	 *
	 * @return array<string, mixed>
	 */
	private function read(string $sTool, array $aArguments): array
	{
		$aResult = ($this->fCall)($sTool, $aArguments);
		$aDecoded = $aResult['isError'] ? null : json_decode($aResult['text'], true);
		if (!is_array($aDecoded)) {
			throw new \RuntimeException("{$sTool} could not read the instance: ".substr($aResult['text'], 0, 200));
		}

		return $aDecoded;
	}
}
