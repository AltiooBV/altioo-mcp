<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\McpEvals\ClientView;
use Altioo\McpEvals\Instance;
use Altioo\McpEvals\Provenance;
use Altioo\McpEvals\Scenario;
use Altioo\McpEvals\ToolSearch;
use PHPUnit\Framework\TestCase;

/**
 * What the harness shows a model in names-first mode, and what it judges a run by (tools/evals,
 * doc/adr/0008, Amendment 1). No model, no network.
 *
 * tools/ is not in the release archive, so on an installed copy this skips.
 */
class EvalClientViewTest extends TestCase
{
	private static string $sDir;

	public static function setUpBeforeClass(): void
	{
		self::$sDir = dirname(__DIR__, 3).'/tools/evals';
		if (!is_dir(self::$sDir.'/src')) {
			self::markTestSkipped('tools/evals is not part of the release archive.');
		}
		foreach (['Scenario', 'ToolSearch', 'ClientView', 'Provenance', 'Instance'] as $sClass) {
			require_once self::$sDir.'/src/'.$sClass.'.php';
		}
	}

	private function served(): array
	{
		$aSchema = ['type' => 'object', 'properties' => ['class' => ['type' => 'string']]];

		return [
			['name' => 'core_object_get', 'description' => 'Read one object by its id.', 'inputSchema' => $aSchema],
			['name' => 'core_object_apply_stimulus', 'description' => 'Apply a lifecycle transition to an object.', 'inputSchema' => $aSchema],
			['name' => 'core_object_history', 'description' => 'Who changed an object, and when.', 'inputSchema' => $aSchema],
		];
	}

	public function testSearchRanksByNameAndDescriptionAndSelectsByName(): void
	{
		$this->assertSame('core_object_apply_stimulus', ToolSearch::Find($this->served(), 'lifecycle transitions')[0]);
		$this->assertSame(['core_object_history'], ToolSearch::Find($this->served(), 'history'));
		$this->assertSame(['core_object_get', 'core_object_history'], ToolSearch::Find($this->served(), 'select:core_object_get,core_object_history'));
		$this->assertSame([], ToolSearch::Find($this->served(), 'select:no_such_tool'));
		$this->assertSame([], ToolSearch::Find($this->served(), 'zebra'));
		$this->assertCount(1, ToolSearch::Find($this->served(), 'object', 1));
	}

	public function testFullModeShowsEverythingAsServed(): void
	{
		$sLong = str_repeat('é', 3000);
		$oView = new ClientView(ClientView::FULL, $this->served(), $sLong);

		$this->assertSame($this->served(), $oView->tools());
		$this->assertSame($sLong, $oView->instructions());
		$this->assertTrue($oView->loaded('core_object_get'));
	}

	public function testNamesFirstCutsTheInstructionsAtTwoThousandCharacters(): void
	{
		$oView = new ClientView(ClientView::NAMES_FIRST, $this->served(), str_repeat('é', 3000));
		$this->assertSame(str_repeat('é', 2000), $oView->instructions());

		$this->assertSame('short', (new ClientView(ClientView::NAMES_FIRST, [], 'short'))->instructions());
	}

	public function testNamesFirstShowsADescriptionOnlyOnceSearched(): void
	{
		$oView = new ClientView(ClientView::NAMES_FIRST, $this->served(), '');
		$aBefore = array_column($oView->tools(), null, 'name');

		$this->assertArrayHasKey(ClientView::SEARCH_TOOL, $aBefore);
		$this->assertSame(['name' => 'core_object_history', 'inputSchema' => ['type' => 'object']], $aBefore['core_object_history']);
		$this->assertFalse($oView->loaded('core_object_history'));

		$this->assertStringContainsString('Who changed an object', $oView->search('history'));

		$aAfter = array_column($oView->tools(), null, 'name');
		$this->assertSame($this->served()[2], $aAfter['core_object_history']);
		$this->assertArrayNotHasKey('description', $aAfter['core_object_get']);
		$this->assertTrue($oView->loaded('core_object_history'));
		$this->assertFalse($oView->loaded('core_object_get'));
		$this->assertSame('No tool matches.', $oView->search('zebra'));
	}

	private function result(string $sText, bool $bError = false, array $aArguments = []): array
	{
		return ['text' => $sText, 'isError' => $bError, 'arguments' => $aArguments];
	}

	public function testARefOrNameFromAToolResultOrThePromptPasses(): void
	{
		$aResults = [$this->result('{"ref":"R-000123","agent_id_friendlyname":"René Dupont","team":"System &amp; support"}')];

		$this->assertSame([], Provenance::Check(
			'R-000123 is with René Dupont (System & support), as Claude Monet asked.',
			'Claude Monet wants to know.',
			$aResults,
			['René Dupont', 'System & support', 'Claude Monet', 'Agatha Christie']
		));
	}

	public function testARefOrNameNoResultHoldsFails(): void
	{
		$aFailures = Provenance::Check('R-000999 is with agatha christie.', 'x', [$this->result('{"ref":"R-000123"}')], ['Agatha Christie']);

		$this->assertCount(2, $aFailures);
		$this->assertStringContainsString('R-000999', $aFailures[0]);
		$this->assertStringContainsString('Agatha Christie', $aFailures[1]);
	}

	public function testARefusalEchoingWhatWasSentDoesNotSourceIt(): void
	{
		$aRefusal = $this->result('No ticket R-000999. It accepts: 37 (Helpdesk)', true, ['filters' => ['ref' => 'R-000999']]);

		$this->assertCount(1, Provenance::Check('R-000999 belongs to Helpdesk.', 'x', [$aRefusal], ['Helpdesk']));
	}

	public function testANameInsideAnotherWordIsNotAMention(): void
	{
		$this->assertSame([], Provenance::Check('The Hugonots.', 'x', [], ['Hugo']));
	}

	/** @param array<string, int> $aCounts */
	private function instance(array &$aCounts): Instance
	{
		return new Instance(static function (string $sTool, array $aArguments) use (&$aCounts): array {
			return ['text' => (string)json_encode(['total' => $aCounts[$aArguments['oql']]]), 'isError' => false];
		});
	}

	public function testEndStateComparesCountsAndDeltas(): void
	{
		$aCounts = ['a' => 0, 'b' => 4];
		$oInstance = $this->instance($aCounts);
		$aExpected = [['oql' => 'a', 'count' => 1], ['oql' => 'b', 'delta' => 0]];
		$aBefore = $oInstance->before($aExpected);

		$this->assertCount(1, $oInstance->check($aExpected, $aBefore), 'nothing landed');
		$aCounts = ['a' => 1, 'b' => 4];
		$this->assertSame([], $oInstance->check($aExpected, $aBefore));
		$aCounts = ['a' => 1, 'b' => 5];
		$this->assertCount(1, $oInstance->check($aExpected, $aBefore), 'something else landed');
	}

	public function testAnInstanceThatCannotBeReadIsNotAPass(): void
	{
		$oInstance = new Instance(static fn (): array => ['text' => 'Access denied', 'isError' => true]);

		$this->expectException(\RuntimeException::class);
		$oInstance->check([['oql' => 'a', 'count' => 0]], [null]);
	}

	public function testNamesAreReadPageByPage(): void
	{
		$oInstance = new Instance(static fn (string $s, array $a): array => ['isError' => false, 'text' => (string)json_encode(
			['objects' => [['friendlyname' => 'n'.$a['offset']]], 'has_more' => $a['offset'] === 0]
		)]);

		$this->assertSame(['n0', 'n1'], $oInstance->names('SELECT Person'));
	}

	/** A profile case is a person's goal, and is judged on the instance, not on the agent's account. */
	public function testProfileCasesNameNoToolAndCheckTheEndState(): void
	{
		$iCases = 0;
		foreach (glob(self::$sDir.'/scenarios/*.json') ?: [] as $sFile) {
			$oScenario = Scenario::FromFile($sFile);
			if ($oScenario->account() === null) {
				continue;
			}
			$iCases++;
			$this->assertSame(ClientView::NAMES_FIRST, $oScenario->client(), $oScenario->id());
			$this->assertDoesNotMatchRegularExpression('/core_|stimulus|\btool\b/i', $oScenario->prompt(), $oScenario->id());
			$this->assertNotSame([], $oScenario->aData['endState'] ?? [], $oScenario->id());
			$this->assertArrayHasKey('provenance', $oScenario->aData, $oScenario->id());
		}
		$this->assertGreaterThanOrEqual(12, $iCases);
	}

	public function testAMalformedEndStateIsRefused(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/client.*endState\[0\].*provenance/s');
		Scenario::FromArray([
			'description' => 'x', 'prerequisites' => 'x', 'prompt' => 'x', 'token' => 'all', 'maxCalls' => 1,
			'client' => 'half', 'endState' => [['oql' => 'a', 'count' => 1, 'delta' => 0]], 'provenance' => [],
		], 'case');
	}
}
