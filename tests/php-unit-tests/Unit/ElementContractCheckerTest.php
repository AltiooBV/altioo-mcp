<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Exception\MCPRegistrationException;
use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Api\Testing\ElementContract;
use Altioo\iTop\Extension\MCP\Test\Support\BadlyNamedTool;
use Altioo\iTop\Extension\MCP\Test\Support\FixturePrompt;
use Altioo\iTop\Extension\MCP\Test\Support\FixtureResource;
use Altioo\iTop\Extension\MCP\Test\Support\FixtureTool;
use Altioo\iTop\Extension\MCP\Test\Support\MixedParameterPackTool;
use Altioo\iTop\Extension\MCP\Test\Support\PackThrowingTheSdkClass;
use Altioo\iTop\Extension\MCP\Test\Support\PackWrittenAgainstSdk09;
use Altioo\iTop\Extension\MCP\Test\Support\ReadPackTool;
use Altioo\iTop\Extension\MCP\Test\Support\PortalAwareCoreSubclassInheriting;
use Altioo\iTop\Extension\MCP\Test\Support\PortalAwareCoreSubclassNoAsk;
use Altioo\iTop\Extension\MCP\Test\Support\PortalAwarePackTool;
use Altioo\iTop\Extension\MCP\Test\Support\PortalAwarePackToolAsking;
use Altioo\iTop\Extension\MCP\Test\Support\PortalAwarePackToolMentioning;
use Altioo\iTop\Extension\MCP\Test\Support\UndescribedTool;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolDeleting;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolDeletingBlind;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolInheriting;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolNoDryRun;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolNoSummary;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolNoteNothing;
use Altioo\iTop\Extension\MCP\Test\Support\WritePackToolSimulating;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassList;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectAttach;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectDelete;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

/**
 * The checker a downstream pack runs against its own elements.
 *
 * What is worth pinning here is not that it finds defects - MCPRegistryTest
 * already covers every clause - but that it finds *the same* defects, and
 * that a clean element comes back with an empty list. A checker that reports
 * something for a correct pack is a checker nobody keeps in their suite.
 */
class ElementContractCheckerTest extends TestCase
{
	protected function setUp(): void
	{
		MCPRegistry::Clear();
	}

	protected function tearDown(): void
	{
		MCPRegistry::Clear();
	}

	public function testAWellFormedElementHasNoViolations(): void
	{
		$this->assertSame([], ElementContract::Violations(new FixtureResource()));
		$this->assertSame([], ElementContract::Violations(new FixturePrompt()));
	}

	public function testCheckingDoesNotRegister(): void
	{
		MCPRegistry::Check(new FixtureTool());

		$this->assertSame([], MCPRegistry::GetTools(), 'Check() must not claim an identifier.');
	}

	public function testARefusalCarriesTheSameMessageRegistrationWouldThrow(): void
	{
		$oTool = new BadlyNamedTool();

		try {
			MCPRegistry::RegisterTool($oTool);
			$this->fail('Expected the registry to refuse this tool.');
		} catch (MCPRegistrationException $e) {
			$sThrown = $e->getMessage();
		}

		$aViolations = ElementContract::Violations($oTool);

		$this->assertCount(1, $aViolations);
		$this->assertSame(ElementContract::REFUSAL.$sThrown, $aViolations[0]);
	}

	public function testARefusalIsReportedAloneRatherThanAlongsideWarnings(): void
	{
		// UndescribedTool is both refused (empty description) and unannotated.
		$aViolations = ElementContract::Violations(new UndescribedTool());

		$this->assertCount(1, $aViolations);
		$this->assertStringStartsWith(ElementContract::REFUSAL, $aViolations[0]);
	}

	public function testAnUnannotatedToolIsWarnedAboutRatherThanRefused(): void
	{
		$oTool = new FixtureTool();

		// It registers: an unannotated tool is legal, merely graded harshly.
		MCPRegistry::RegisterTool($oTool);
		$this->assertNotEmpty(MCPRegistry::GetTools());

		$aViolations = ElementContract::Violations($oTool);

		$this->assertCount(1, $aViolations);
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('getAnnotations()', $aViolations[0]);
	}

	public function testViolationsOfAllKeepsOnlyTheFailingElements(): void
	{
		$aFindings = ElementContract::ViolationsOfAll([
			new FixtureResource(),
			new BadlyNamedTool(),
		]);

		$this->assertSame([BadlyNamedTool::class], array_keys($aFindings));
	}

	public function testSomethingThatIsNotAnElementIsRejectedLegibly(): void
	{
		$aViolations = ElementContract::Violations(new \stdClass());

		$this->assertCount(1, $aViolations);
		$this->assertStringContainsString('AbstractMCPTool', $aViolations[0]);
	}

	/**
	 * ADR 0017: a pack element declaring PortalAware is held to answering
	 * through ObjectAccess::Current(). Reported as a warning, since it
	 * registers and the operator's listing is what serves it.
	 */
	public function testAPortalAwarePackElementThatNeverAsksObjectAccessIsReported(): void
	{
		foreach ([new PortalAwarePackTool(), new PortalAwarePackToolMentioning()] as $oElement) {
			$aPortal = $this->portalFindings($oElement);

			$this->assertCount(1, $aPortal, get_class($oElement));
			$this->assertStringStartsWith(ElementContract::WARNING, $aPortal[0]);
			$this->assertStringContainsString('ObjectAccess::Current()', $aPortal[0]);
			$this->assertStringContainsString('mcp_portal_extensions', $aPortal[0]);
		}
	}

	public function testAPortalAwarePackElementThatCallsObjectAccessCurrentIsNotReported(): void
	{
		$this->assertSame([], $this->portalFindings(new PortalAwarePackToolAsking()));
	}

	public function testAPackElementThatDoesNotDeclarePortalAwareIsNotAskedToServeThePortal(): void
	{
		$this->assertSame([], $this->portalFindings(new FixtureTool()));
	}

	/**
	 * A class declared in the Core\ PHP namespace by a pack is not this
	 * module's own, so it gets no exemption.
	 */
	public function testASpoofedCoreNamespaceDoesNotExemptAPortalAwareElement(): void
	{
		require_once dirname(__DIR__).'/Support/SpoofedCorePortalTool.php';

		$aPortal = $this->portalFindings(new \Altioo\iTop\Extension\MCP\Core\Spoof\SpoofedCorePortalTool());

		$this->assertCount(1, $aPortal);
		$this->assertStringStartsWith(ElementContract::WARNING, $aPortal[0]);
	}

	/**
	 * Red-team F1 (2026-11-12): a core parent's source does not stand in for the
	 * pack's own. A subclass of a core tool that replaces execute() and reads
	 * through UserRights alone is reported, as any pack element would be.
	 */
	public function testASubclassOfACoreToolThatReplacesExecuteWithoutAskingIsReported(): void
	{
		$aPortal = $this->portalFindings(new PortalAwareCoreSubclassNoAsk());

		$this->assertCount(1, $aPortal);
		$this->assertStringStartsWith(ElementContract::WARNING, $aPortal[0]);
		$this->assertStringContainsString('ObjectAccess::Current()', $aPortal[0]);
	}

	/** A subclass that leaves execute() to core runs core's code, which asks. */
	public function testASubclassOfACoreToolThatKeepsItsExecuteIsNotReported(): void
	{
		$this->assertSame([], $this->portalFindings(new PortalAwareCoreSubclassInheriting()));
	}

	public function testACoreElementIsNotAskedForIt(): void
	{
		$this->assertSame([], $this->portalFindings(new ClassList()));
	}

	/**
	 * @return array<int, string>
	 */
	private function portalFindings(object $oElement): array
	{
		return array_values(array_filter(
			ElementContract::Violations($oElement),
			static fn (string $sFinding): bool => str_contains($sFinding, 'PortalAware')
		));
	}

	/**
	 * Review 2026-11-18, PA-1: the MCP-advisory scope is enforced only by DryRun::Simulated(), which a pack's write tool has to
	 * call itself and which nothing checked: a tool written from the documentation committed under an advisory credential.
	 */
	public function testAWriteToolThatNeverAsksDryRunSimulatedIsWarnedAbout(): void
	{
		$aViolations = ElementContract::Violations(new WritePackToolNoDryRun());

		$this->assertCount(1, $aViolations);
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('DryRun::Simulated()', $aViolations[0]);
		$this->assertStringContainsString('MCP-advisory', $aViolations[0]);
	}

	public function testAWriteToolThatAsksDryRunSimulatedIsNotWarnedAbout(): void
	{
		$this->assertSame([], ElementContract::Violations(new WritePackToolSimulating()));
	}

	public function testAReadOnlyToolIsNotAskedForIt(): void
	{
		$this->assertSame([], array_filter(
			ElementContract::Violations(new ClassList()),
			static fn (string $s): bool => str_contains($s, 'DryRun::Simulated()')
		));
	}
	/**
	 * ADR 0019, Amendment 1 (2026-12-02, "Yes, add it"): a write iTop keeps no history of is counted, listed and held to the cap only
	 * when the tool says it committed it, and nothing static can tell which classes a tool writes, so every pack write tool says
	 * what it wrote, as every core one does. A warning, like the dry run's, and so a failure of a pack's own suite.
	 */
	public function testAWriteToolThatNeverSaysWhatItWroteIsWarnedAbout(): void
	{
		$aViolations = ElementContract::Violations(new WritePackToolNoSummary());

		$this->assertCount(1, $aViolations, json_encode($aViolations));
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('WriteSummary::Note(), NoteUpdate() or NoteDeletion()', $aViolations[0]);
		$this->assertStringContainsString('mcp_max_writes_per_hour', $aViolations[0]);
	}

	/** @return array<string, array{0: object}> */
	public static function toolsThatSayWhatTheyWroteProvider(): array
	{
		return [
			'Note() and a dry run asked first' => [new WritePackToolSimulating()],
			'NoteUpdate()' => [new WritePackToolNoDryRun()],
			'NoteDeletion()' => [new WritePackToolDeleting()],
			'NoteNothing(), a write that writes no iTop object (ADR 0019, Amendment 2)' => [new WritePackToolNoteNothing()],
			'a subclass that replaces nothing of a parent that says it' => [new WritePackToolInheriting()],
		];
	}

	/** @dataProvider toolsThatSayWhatTheyWroteProvider */
	public function testAWriteToolThatSaysWhatItWroteIsNotAskedForIt(object $oTool): void
	{
		$this->assertSame([], array_filter(
			ElementContract::Violations($oTool),
			static fn (string $s): bool => str_contains($s, 'WriteSummary')
		));
	}

	/**
	 * R31-PA-1: iTop removes the files of a deleted host outside the plan, so a pack's delete tool that never asks for them
	 * reports fewer than it removes and does not refuse when Attachment is excluded. Warned like the others, and a failure of
	 * the pack's own suite.
	 */
	public function testADeleteToolThatNeverAsksForTheFilesThatGoWithItsObjectIsWarnedAbout(): void
	{
		$aViolations = ElementContract::Violations(new WritePackToolDeletingBlind());

		$this->assertCount(1, $aViolations, json_encode($aViolations));
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('DeletionCascade::PlanAttachments()', $aViolations[0]);
		$this->assertSame([], ElementContract::Violations(new WritePackToolDeleting()), 'the one that asks passes');
		$this->assertSame([], array_filter(
			ElementContract::Violations(new WritePackToolSimulating()),
			static fn (string $s): bool => str_contains($s, 'PlanAttachments')
		), 'a write that is not a delete is not asked for it');
	}

	/** A tool that writes no iTop object says so, and passes; the one that says nothing is still warned (the decision of 2026-12-03). */
	public function testAToolThatWritesNoObjectSaysSoWithNoteNothing(): void
	{
		$this->assertSame([], ElementContract::Violations(new WritePackToolNoteNothing()));
		$this->assertCount(1, ElementContract::Violations(new WritePackToolNoSummary()), 'a tool that says nothing is warned as before');
	}

	public function testTheTwoWarningsAreIndependent(): void
	{
		$aNoDryRun = ElementContract::Violations(new WritePackToolNoDryRun());
		$this->assertCount(1, $aNoDryRun, 'says what it wrote, never rehearses');
		$this->assertStringContainsString('DryRun::Simulated()', $aNoDryRun[0]);

		$aNoSummary = ElementContract::Violations(new WritePackToolNoSummary());
		$this->assertStringNotContainsString('DryRun::Simulated()', $aNoSummary[0], 'rehearses, never says what it wrote');
	}

	/** A read-only tool writes nothing, so it has nothing to say. */
	public function testAReadOnlyToolIsNotAskedToSayWhatItWrote(): void
	{
		$this->assertSame([], ElementContract::Violations(new ReadPackTool()));
		$this->assertSame([], array_filter(
			ElementContract::Violations(new ClassList()),
			static fn (string $s): bool => str_contains($s, 'WriteSummary')
		));
	}

	/** The core's own write tools say it in their own source, which the contract's own-module rule does not read. */
	public function testACoreWriteToolIsNotAffected(): void
	{
		foreach ([ObjectCreate::class, ObjectUpdate::class, ObjectDelete::class, ObjectAttach::class, ObjectBulkUpdate::class] as $sTool) {
			$this->assertSame([], array_filter(
				ElementContract::Violations(new $sTool()),
				static fn (string $s): bool => str_contains($s, 'WriteSummary')
			), $sTool);
		}
	}

	/**
	 * SDK 0.10: a nested JSON object reaches a parameter typed mixed, object, \stdClass or not at all as a \stdClass. A pack that
	 * guards with is_array() on such a parameter lets an object through, so the checker says so, naming the parameters.
	 */
	public function testAToolWhoseParametersWouldReceiveAStdClassIsWarnedAbout(): void
	{
		$aViolations = ElementContract::Violations(new MixedParameterPackTool());

		$this->assertCount(1, $aViolations);
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('$fields, $filters', $aViolations[0]);
		$this->assertStringNotContainsString('$ids', $aViolations[0], 'an array-typed parameter receives arrays at every level');
		$this->assertStringNotContainsString('$name', $aViolations[0], 'a scalar union is not an object');
	}

	/**
	 * What the contract tests of a security check rely on: every structured argument of a core tool is typed array, so the SDK
	 * hands it over as an array at every level and the tool's own is_array() checks keep meaning what they meant.
	 */
	public function testNoCoreToolTakesAParameterThatWouldReceiveAStdClass(): void
	{
		$aFiles = glob(dirname(__DIR__, 3).'/src/Core/Tools/*.php');
		$this->assertNotEmpty($aFiles);

		foreach ($aFiles as $sFile) {
			$sClass = 'Altioo\\iTop\\Extension\\MCP\\Core\\Tools\\'.basename($sFile, '.php');
			$oReflection = new \ReflectionClass($sClass);
			if ($oReflection->isAbstract() || !$oReflection->isSubclassOf(AbstractMCPTool::class)) {
				continue;
			}

			$aLoose = [];
			foreach ($oReflection->getMethod('execute')->getParameters() as $oParameter) {
				$oType = $oParameter->getType();
				$aMembers = $oType instanceof \ReflectionUnionType ? $oType->getTypes() : [$oType];
				foreach ($aMembers as $oMember) {
					if ($oMember === null || !$oMember instanceof \ReflectionNamedType
						|| in_array(ltrim($oMember->getName(), '\\'), ['mixed', 'object', 'stdClass'], true)) {
						$aLoose[] = $oParameter->getName();
					}
				}
			}
			$this->assertSame([], $aLoose, "{$sClass}::execute() takes a parameter that would receive a stdClass for a nested object");
		}
	}
	/**
	 * ADR 0024: the SDK's 0.9 exception names are aliases until 3.0, and a pack is told to move off them while it is
	 * a warning and not a fatal.
	 */
	public function testAPackThatNamesTheSdkOldExceptionsIsWarnedAboutThem(): void
	{
		$aViolations = ElementContract::Violations(new PackWrittenAgainstSdk09());

		$this->assertCount(1, $aViolations);
		$this->assertStringStartsWith(ElementContract::WARNING, $aViolations[0]);
		$this->assertStringContainsString('Mcp\\Exception\\ToolCallException', $aViolations[0]);
		$this->assertStringContainsString('Mcp\\Exception\\ResourceReadException', $aViolations[0]);
		$this->assertStringContainsString('until 3.0', $aViolations[0]);
		$this->assertStringContainsString('ToolRefusal::Because()', $aViolations[0]);
	}

	public function testAPackThatThrowsTheSdkClassDirectlyIsPointedToTheModulesRefusal(): void
	{
		$aViolations = ElementContract::Violations(new PackThrowingTheSdkClass());

		$this->assertCount(1, $aViolations);
		$this->assertStringContainsString('throws the SDK', $aViolations[0]);
		$this->assertStringContainsString('Mcp\\Server\\Exception\\ToolCallException', $aViolations[0]);
		$this->assertStringNotContainsString('until 3.0', $aViolations[0], 'the new name is not deprecated, only the habit of writing it');
	}

	/** A pack that names neither, and the module's own tools, are left alone. */
	public function testAPackThatUsesTheModulesRefusalsIsNotWarned(): void
	{
		$this->assertSame([], ElementContract::Violations(new ReadPackTool()));
		$this->assertSame([], ElementContract::Violations(new ClassList()));
	}
}
