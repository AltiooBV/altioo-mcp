<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\McpEvals;

/**
 * Plays one scenario: the prompt goes to the model, each tool call it makes is
 * made against the endpoint, the answer goes back, until it stops or the step
 * budget (plus one, so that going over is seen rather than cut) is spent. In
 * names-first mode a tool search is answered here, is not a server call and
 * does not count against the budget.
 *
 * @internal
 */
final class Runner
{
	/** Searches beyond this still answer, but no longer buy extra turns. */
	private const SEARCH_TURNS = 10;

	public function __construct(private readonly McpClient $oMcp, private readonly Agent $oAgent, private readonly ?Instance $oInstance = null)
	{
	}

	/**
	 * @return array{id: string, client: string, passed: bool, failures: array<int, string>, calls: array<int, array<string, mixed>>, searches: array<int, string>, calledUnloaded: array<int, string>, finalText: string, reviewByHand: ?string, inputTokens: int, outputTokens: int, seconds: float}
	 */
	public function run(Scenario $oScenario, ?string $sClient = null): array
	{
		$fStarted = microtime(true);
		$aInit = $this->oMcp->initialize();
		$oView = new ClientView($sClient ?? $oScenario->client(), $this->oMcp->listTools(), (string)($aInit['instructions'] ?? ''));

		$aExpected = $oScenario->aData['endState'] ?? [];
		$aBefore = $this->oInstance?->before($aExpected) ?? [];

		$aMessages = [['role' => 'user', 'content' => $oScenario->prompt()]];
		$aCalls = [];
		$aRecord = [];
		$aSources = [];
		$aSearches = [];
		$aUnloaded = [];
		$iIn = $iOut = 0;
		$sFinal = '';

		for ($iStep = 0; $iStep <= $oScenario->maxCalls() + 1 + min(count($aSearches), self::SEARCH_TURNS); $iStep++) {
			$aTurn = $this->oAgent->turn($oView->tools(), $oView->instructions(), $aMessages);
			$iIn += $aTurn['inputTokens'];
			$iOut += $aTurn['outputTokens'];
			$sFinal = $aTurn['text'];
			if ($aTurn['calls'] === []) {
				break;
			}

			$aAssistant = $aTurn['text'] === '' ? [] : [['type' => 'text', 'text' => $aTurn['text']]];
			$aResults = [];
			foreach ($aTurn['calls'] as $aCall) {
				$aAssistant[] = ['type' => 'tool_use', 'id' => $aCall['id'], 'name' => $aCall['name'], 'input' => $aCall['input'] === [] ? new \stdClass() : $aCall['input']];
				if ($oView->namesFirst() && $aCall['name'] === ClientView::SEARCH_TOOL) {
					$sQuery = (string)($aCall['input']['query'] ?? '');
					$aSearches[] = $sQuery;
					$aResults[] = ['type' => 'tool_result', 'toolUseID' => $aCall['id'], 'content' => $oView->search($sQuery), 'isError' => false];
					continue;
				}
				$bLoaded = $oView->loaded($aCall['name']);
				if (!$bLoaded) {
					$aUnloaded[] = $aCall['name'];
				}
				$aCalls[] = ['tool' => $aCall['name'], 'arguments' => $aCall['input']];
				$aAnswer = $this->oMcp->callTool($aCall['name'], $aCall['input']);
				$aSources[] = $aAnswer + ['arguments' => $aCall['input']];
				$aRecord[] = ['tool' => $aCall['name'], 'arguments' => $aCall['input'], 'loaded' => $bLoaded, 'isError' => $aAnswer['isError'], 'answer' => mb_substr($aAnswer['text'], 0, 600)];
				$aResults[] = ['type' => 'tool_result', 'toolUseID' => $aCall['id'], 'content' => $aAnswer['text'], 'isError' => $aAnswer['isError']];
			}
			$aMessages[] = ['role' => 'assistant', 'content' => $aAssistant];
			$aMessages[] = ['role' => 'user', 'content' => $aResults];
		}

		$aFailures = Expectations::Check($oScenario, $aCalls);
		try {
			if ($this->oInstance !== null) {
				$aFailures = array_merge($aFailures, $this->oInstance->check($aExpected, $aBefore));
			}
			if (isset($oScenario->aData['provenance'])) {
				$aNames = [];
				foreach ($oScenario->aData['provenance']['names'] as $sOql) {
					$aNames = array_merge($aNames, $this->oInstance?->names($sOql) ?? []);
				}
				$aFailures = array_merge($aFailures, Provenance::Check($sFinal, $oScenario->prompt(), $aSources, $aNames));
			}
		} catch (\RuntimeException $e) {
			$aFailures[] = 'not judged: '.$e->getMessage();
		}

		return [
			'id'             => $oScenario->id(),
			'client'         => $oView->namesFirst() ? ClientView::NAMES_FIRST : ClientView::FULL,
			'passed'         => $aFailures === [],
			'failures'       => $aFailures,
			'calls'          => $aRecord,
			'searches'       => $aSearches,
			'calledUnloaded' => array_values(array_unique($aUnloaded)),
			'finalText'      => $sFinal,
			'reviewByHand'   => $oScenario->aData['reviewByHand'] ?? null,
			'inputTokens'    => $iIn,
			'outputTokens'   => $iOut,
			'seconds'        => round(microtime(true) - $fStarted, 1),
		];
	}
}
