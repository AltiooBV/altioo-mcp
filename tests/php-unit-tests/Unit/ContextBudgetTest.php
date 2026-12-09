<?php
/**
 * @copyright Copyright (C) 2026 Altioo
 * @license   https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Service\Portal\PortalAccess;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Core\CoreExtensions;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Core\ServerInstructions;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use PHPUnit\Framework\TestCase;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * What a client pays to be told what this endpoint offers, so that growth is a
 * decision and not a side effect.
 *
 * Every tool's description and input schema, and the server's instructions,
 * are put in front of a model before its first question. They were measured
 * (review of 2026-11-05, tools/measure-surface.php): on a full-scope token the
 * whole surface is about 66 KB, which is a sixth of a small model's window. A
 * sentence added to a description costs that on every connection of every
 * client, and nothing else here would notice.
 *
 * The budgets are the measured sizes, rounded up a little. A tool that grows
 * past its budget fails here, and the change that grows it raises the number in
 * the same commit, which is where a reviewer sees it. This is a size check and
 * not a snapshot of the surface: what the words say is ADR 0008's, and is
 * deferred. The output schemas and the answers a tool gives are measured in the
 * report and are not budgeted here.
 *
 * Sizes are of the PHP strings, in the console's mode: the portal's are
 * smaller, and the live numbers (JSON-encoded, with the date formats the
 * instructions carry on an instance) are somewhat larger.
 */
class ContextBudgetTest extends TestCase
{
	/**
	 * Bytes of description, and of the JSON of the input schema, per core tool.
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	private const BUDGET = [
		'ClassList'           => [480, 1310],
		'ClassSchema'         => [1410, 860],
		'CurrentUser'         => [550, 40],
		'Instructions'        => [400, 40],
		'MyActivity'          => [430, 470],
		'MyOpenTickets'       => [250, 40],
		'ObjectAllowedValues' => [520, 930],
		'ObjectApplyStimulus' => [630, 1070],
		'ObjectAttach'        => [390, 1560],
		'ObjectBulkCreate'    => [370, 860],
		'ObjectBulkDelete'    => [340, 1390],
		'ObjectBulkUpdate'    => [580, 1660],
		'ObjectCount'         => [360, 1070],
		'ObjectCreate'        => [430, 790],
		'ObjectDelete'        => [530, 940],
		'ObjectFindByName'    => [480, 1190],
		'ObjectGet'           => [460, 720],
		'ObjectGetDocument'   => [540, 550],
		'ObjectGetRelated'    => [560, 1190],
		'ObjectHistory'       => [720, 680],
		'ObjectSearchByClass' => [450, 3200],
		'ObjectSearchByOQL'   => [330, 2630],
		'ObjectUpdate'        => [640, 1180],
		'PortalList'          => [760, 900],
		'SetObsoleteData'     => [390, 400],
		'Version'             => [240, 40],
	];

	/** The whole of what the budgets above add up to, with a little room. 2.2.0: core_version, the twin of itop://core/version (ADR 0025), +302 and +36. Batch 2 of the 2026-11-23 review: the class schema says what a lifecycle state requires (C3) and the list says abstract classes are dropped (C8), 14480 -> 14580, and the history says what its entries carry (C16), 14580 -> 14730, and the document tool says it takes no uri (C18), 14730 -> 14790, plus batch 1's delete wording (14480 -> 14650): 14960. Batch 3: core_current_user says it gives the time zone and the time now (C10), 14993: 15000. L1, the prompt's tool twin core_my_open_tickets (ADR 0025, amended): +222, 15222: 15230. C16's added fields in the history, +118, 15348: 15350. Input schemas: the history, the document's uri (C18) and obsolete_ok on the stimulus and the two bulk tools (S3), 24873 -> 25456: 25460; core_object_allowed_values, +975: 26435 (26440). 2026-12-07, the instructions cut to 2,000 characters (PF-8): the tools received what concerns them (dates on the eight that take or filter one, +40 to +90 each; mentions on the two updates, only where an instance reads the setting; the deletion plan; listing and counting on the searches, SearchByClass 240 -> 400, OQL 220 -> 280, Count 260 -> 310, PortalList 700 -> 760) and every other description was trimmed: 16214 -> 11977, and the schemas lost their class and transition examples, 26435 -> 25573. 2026-12-08, core_object_apply_stimulus names the transitions the account may apply (ADR 0028, Amendment 1): +187 for an administrator of a stock iTop in English (14 labels), measured; 12165. 2026-12-09, the two updates say how to mention in the same words on every instance (ADR 0031, R28-2), 226 each, which a live instance already carried with its own classes and limit and the unit run, with no datamodel, never counted: Update 360 -> 590, BulkUpdate 300 -> 530, 12170 -> 12622: 12630. Then the date examples, from iTop's internal storage format (the same constants on every instance, ADR 0031), which a live instance always carried and the unit run, with no datamodel, never counted: +50 to +60 on the eight tools that take or filter a date, measured 13014: 13020; the portal's, 9290: 9300. 2026-12-09, R30-1: the two delete tools say their plan includes the attachments that go with it ("attachments included"), ObjectDelete 510 -> 530 (measured 525) and ObjectBulkDelete 320 -> 340 (338), 13020 -> 13060 (13058); the schema's new list is in the output schema, which no budget counts. R30-AC-1: core_object_find_by_name says it does not match masked values or labels the user may not read, +52, 430 -> 480 (measured 478), 13060 -> 13120 (13112). */
	private const TOTAL_DESCRIPTIONS = 13120;
	private const TOTAL_INPUT_SCHEMAS = 25580;

	/**
	 * Stand-ins for the transition labels an instance gives `core_object_apply_stimulus`, as many and as long as an
	 * administrator of a stock iTop is given in English: 14, 149 bytes once joined.
	 */
	protected function setUp(): void
	{
		$aLabels = array_map(static fn (int $i): string => str_repeat(chr(ord('a') + $i), $i < 11 ? 9 : 8), range(0, 13));
		// Every tool served, so that no other description drops a sentence for want of one.
		MCPRegistry::Clear();
		CoreExtensions::RegisterServiceProvider();
		$aTools = array_keys(MCPRegistry::GetTools());
		MCPRegistry::Clear();
		ServedAccess::Remember(
			static fn (): array => ['toolsets' => [], 'tools' => $aTools, 'capabilities' => [], 'prompts' => []],
			static fn (): array => [],
			null,
			static fn (): array => $aLabels
		);
	}

	protected function tearDown(): void
	{
		ServedAccess::Forget();
	}

	/** The server's instructions for an unrestricted caller; ServerInstructionsTest holds every combination to it. */
	private const INSTRUCTIONS = 2000;

	/** @return array<string, string> Short class name => class. */
	private static function coreTools(): array
	{
		$aTools = [];
		foreach (glob(dirname(__DIR__, 3).'/src/Core/Tools/*.php') ?: [] as $sFile) {
			$sName = basename($sFile, '.php');
			if ($sName === 'AbstractPortalTool') {
				continue;
			}
			$aTools[$sName] = 'Altioo\\iTop\\Extension\\MCP\\Core\\Tools\\'.$sName;
		}

		return $aTools;
	}

	public function testEveryCoreToolHasABudget(): void
	{
		$this->assertEqualsCanonicalizing(
			array_keys(self::BUDGET),
			array_keys(self::coreTools()),
			'a core tool was added or removed: give it a budget here, which is the decision to add to every client\'s context'
		);
	}

	/**
	 * @dataProvider toolProvider
	 */
	public function testAToolDoesNotGrowPastItsBudget(string $sName, string $sClass): void
	{
		$oTool = new $sClass();
		$iDescription = strlen((string)$oTool->getDescription());
		$iSchema = strlen((string)json_encode($oTool->getInputSchema()));

		$this->assertLessThanOrEqual(self::BUDGET[$sName][0], $iDescription, $sName.' description is '.$iDescription.' bytes; raise its budget on purpose, or cut it');
		$this->assertLessThanOrEqual(self::BUDGET[$sName][1], $iSchema, $sName.' input schema is '.$iSchema.' bytes; raise its budget on purpose, or cut it');
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function toolProvider(): array
	{
		$aRows = [];
		foreach (self::coreTools() as $sName => $sClass) {
			$aRows[$sName] = [$sName, $sClass];
		}

		return $aRows;
	}

	public function testTheWholeSurfaceDoesNotGrowPastItsBudget(): void
	{
		$iDescriptions = 0;
		$iSchemas = 0;
		foreach (self::coreTools() as $sClass) {
			$oTool = new $sClass();
			$iDescriptions += strlen((string)$oTool->getDescription());
			$iSchemas += strlen((string)json_encode($oTool->getInputSchema()));
		}

		$this->assertLessThanOrEqual(self::TOTAL_DESCRIPTIONS, $iDescriptions, 'the descriptions together grew: '.$iDescriptions);
		$this->assertLessThanOrEqual(self::TOTAL_INPUT_SCHEMAS, $iSchemas, 'the input schemas together grew: '.$iSchemas);
	}

	/**
	 * What a portal user is told: the tools portal mode serves, in portal mode,
	 * where descriptions and schemas differ from the console's. Measured with
	 * core_my_activity (doc/adr/0010), core_object_get_document and core_object_attach (doc/adr/0011) served there: 8087 -> 8812 bytes of descriptions (budget 8100 -> 8850), 6757 -> 8010 of input schemas (6800 -> 8050). 2.1.0: core_my_activity says what written is, 8812 -> 8910 (budget 8850 -> 8950). 2.2.0: the portal count says where a list's columns are, 8975 (budget 8980). B3's working example, 9040 (budget 9060). Per-class counts, 9159 (budget 9180). Batch 3: the time zone and the time now in core_current_user, 9202 (budget 9210). The prompt's tool twin, +235, (budget 9440). Portal create action wording, 9500 (budget 9510), the create action properties in the schema, 9620 (budget 9630). S4: core_class_schema no longer repeats the class list's description, -864, 8573 (budget 8580); the portal's input schemas 8265 (budget 8270). 2.2.0, core_object_allowed_values served in portal mode, +858, 9431 (budget 9440). 2026-12-07: the create action guidance, the lists and the date format moved from the instructions onto the portal's tools, and the rest was trimmed: 9500 -> 9228, schemas 9620 -> 9277.
	 */
	public function testThePortalSurfaceDoesNotGrowPastItsBudget(): void
	{
		MCPRegistry::Clear();
		CoreExtensions::RegisterServiceProvider();
		RequestScope::EnterPortal('itop-portal');
		try {
			$iDescriptions = 0;
			$iSchemas = 0;
			foreach (MCPRegistry::GetTools() as $oTool) {
				if (!PortalAccess::Serves($oTool)) {
					continue;
				}
				$iDescriptions += strlen((string)$oTool->getDescription());
				$iSchemas += strlen((string)json_encode($oTool->getInputSchema()));
			}
		} finally {
			RequestScope::Close();
			MCPRegistry::Clear();
		}

		$this->assertLessThanOrEqual(9300, $iDescriptions, 'the portal descriptions together grew: '.$iDescriptions);
		$this->assertLessThanOrEqual(9280, $iSchemas, 'the portal input schemas together grew: '.$iSchemas);
	}

	public function testTheInstructionsDoNotGrowPastTheirBudget(): void
	{
		$iBytes = strlen(ServerInstructions::Text(AccessPolicy::Unrestricted()));

		$this->assertLessThanOrEqual(self::INSTRUCTIONS, $iBytes, 'the instructions are '.$iBytes.' bytes; raise the budget on purpose, or cut it');
	}

	/**
	 * The output schemas of the read tools (review 2026-11-23, S2) are in every client's tools/list as the write tools' are, and
	 * were left out where they cost more than they tell: this is what they add up to, so another one is a decision.
	 */
	public function testTheReadToolsOutputSchemasStayWhereTheyWereDecided(): void
	{
		$iBytes = 0;
		$aDeclaring = [];
		foreach (self::coreTools() as $sName => $sClass) {
			$oTool = new $sClass();
			$aHints = $oTool->getAnnotations()?->jsonSerialize() ?? [];
			if (empty($aHints['readOnlyHint']) || $oTool->getOutputSchema() === null) {
				continue;
			}
			$aDeclaring[] = $sName;
			$iBytes += strlen((string)json_encode($oTool->getOutputSchema()));
		}
		sort($aDeclaring);

		$this->assertSame(['CurrentUser', 'MyOpenTickets', 'Version'], $aDeclaring, 'a read tool declares an output schema, or stops: decide it here and in ReadResultSchemaTest::COVERED');
		$this->assertLessThanOrEqual(1400, $iBytes, 'the read tools output schemas together grew: '.$iBytes);
	}
}
