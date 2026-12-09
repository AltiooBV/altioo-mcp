<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Core\CoreExtensions;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAware;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

/**
 * Every core resource and resource template has a tool twin (ADR 0025).
 *
 * Plenty of clients never fetch a resource, and support for templates is
 * thinner still, while every client reads tools/list. A resource without a
 * twin is content those clients cannot reach - which is how itop://core/version
 * went without one from 1.0 to 2.1.
 *
 * The pairs are written out rather than derived, like the surface list and the
 * context budgets, so adding a resource is a reviewed decision about its tool.
 * What is checked about each pair is that the tool is served wherever the
 * resource is: the same toolset, no profile the resource does not require,
 * portal mode if the resource has it, and the read grade. A tool may be served
 * in more places than its resource (core_class_list in portal mode), never in
 * fewer - except under a delete-only token, which is served every resource and
 * no read tool, because resources are not graded (ADR 0025). That both are built on one handler is said in each class's docblock
 * and held by the integration suite's comparison of their answers.
 */
class ResourceToolTwinTest extends TestCase
{
	/** Resource or template URI => the tool that returns the same thing. */
	public const TWINS = [
		'itop://core/instructions'                     => 'core_instructions',
		'itop://core/version'                          => 'core_version',
		'itop://core/current-user'                     => 'core_current_user',
		'itop://core/classes'                          => 'core_class_list',
		'itop://core/class/{class}'                    => 'core_class_schema',
		'itop://core/document/{class}/{id}/{att_code}' => 'core_object_get_document',
	];

	/**
	 * Prompt name => the tool that returns the same thing (ADR 0025, amended for prompts). A prompt is something a person
	 * starts and the model cannot: a client lists it as a slash command only the user types, so a model that searches its
	 * tools never finds it (review 2026-11-23, L1).
	 */
	public const PROMPT_TWINS = [
		'core_my_open_tickets' => 'core_my_open_tickets',
	];

	protected function setUp(): void
	{
		parent::setUp();
		MCPRegistry::Clear();
		CoreExtensions::RegisterServiceProvider();
	}

	protected function tearDown(): void
	{
		MCPRegistry::Clear();
		parent::tearDown();
	}

	/** @return array<string, object> URI => resource or template. */
	private static function resources(): array
	{
		return MCPRegistry::GetResources() + MCPRegistry::GetResourceTemplates();
	}

	public function testEveryResourceHasATwin(): void
	{
		$aUris = array_keys(self::resources());
		sort($aUris);
		$aTwinned = array_keys(self::TWINS);
		sort($aTwinned);

		$this->assertSame(
			$aTwinned,
			$aUris,
			'a resource was added without a tool twin, or one was removed: give it a tool over the same handler and add the pair to TWINS (ADR 0025)'
		);
	}

	public function testEveryTwinIsARegisteredTool(): void
	{
		$aTools = MCPRegistry::GetTools();
		foreach (self::TWINS as $sUri => $sTool) {
			$this->assertArrayHasKey($sTool, $aTools, "{$sUri} names {$sTool} as its twin, which is not registered");
		}
	}

	public function testATwinIsServedWhereverItsResourceIs(): void
	{
		$aTools = MCPRegistry::GetTools();
		foreach (self::resources() as $sUri => $oResource) {
			$oTool = $aTools[self::TWINS[$sUri] ?? ''] ?? null;
			if ($oTool === null) {
				continue; // reported by the two tests above
			}
			$sTool = self::TWINS[$sUri];

			$this->assertSame($oResource->getToolset(), $oTool->getToolset(), "{$sTool} is not in the toolset of {$sUri}, so a token narrowed to one serves only the other");
			$this->assertSame(
				[],
				array_values(array_diff($oTool->requiredProfiles(), $oResource->requiredProfiles())),
				"{$sTool} requires a profile {$sUri} does not"
			);
			if ($oResource instanceof PortalAware) {
				$this->assertInstanceOf(PortalAware::class, $oTool, "{$sUri} is served in portal mode and {$sTool} is not");
			}

			$aHints = $oTool->getAnnotations()?->jsonSerialize() ?? [];
			$this->assertSame(
				AccessPolicy::CAPABILITY_READ,
				AccessPolicy::CapabilityOf(
					array_key_exists('readOnlyHint', $aHints) ? (bool)$aHints['readOnlyHint'] : null,
					array_key_exists('destructiveHint', $aHints) ? (bool)$aHints['destructiveHint'] : null
				),
				"{$sTool} is not graded read, so a read-only token is served {$sUri} and not its twin"
			);
		}
	}

	/**
	 * A resource twin does not drop the untrusted-text marker its tool carries (review R29-2).
	 *
	 * core_object_get_document put UntrustedMarker::UNTRUSTED_DOCUMENT_NOTICE before the file and
	 * itop://core/document/... returned the file bare, to a client that passes resources to a model. Both twins
	 * share a handler where they can; where a marker is named in the tool's own source, the resource's source
	 * names it too. A twin that gets its marker from a shared handler names it in neither, and is not asked.
	 */
	public function testAResourceTwinCarriesTheMarkersItsToolNames(): void
	{
		$aTools = MCPRegistry::GetTools();
		foreach (self::resources() as $sUri => $oResource) {
			$oTool = $aTools[self::TWINS[$sUri] ?? ''] ?? null;
			if ($oTool === null) {
				continue; // reported by the first two tests
			}
			$sToolSource = (string)file_get_contents((new \ReflectionClass($oTool))->getFileName());
			$sResourceSource = (string)file_get_contents((new \ReflectionClass($oResource))->getFileName());
			preg_match_all('/UntrustedMarker::[A-Z_]+/', $sToolSource, $aMatches);
			foreach (array_unique($aMatches[0]) as $sMarker) {
				$this->assertStringContainsString(
					$sMarker,
					$sResourceSource,
					self::TWINS[$sUri]." carries {$sMarker} and {$sUri} does not: text other people wrote reaches a model unmarked through the resource"
				);
			}
		}
	}

	/**
	 * Both descriptions say what comes back in the same words, taken from the
	 * tool's RETURNS (PORTAL_RETURNS in portal mode), so rewording one cannot
	 * leave the other describing a different answer. The rest of each text -
	 * when to call it, its arguments, its URI - is its own.
	 */
	public function testATwinsDescriptionsSayWhatItReturnsInTheSameWords(): void
	{
		$aTools = MCPRegistry::GetTools();
		foreach (self::resources() as $sUri => $oResource) {
			$oTool = $aTools[self::TWINS[$sUri] ?? ''] ?? null;
			if ($oTool === null) {
				continue; // reported by the first two tests
			}
			$sTool = self::TWINS[$sUri];
			$sConst = get_class($oTool).'::RETURNS';
			$this->assertTrue(defined($sConst), "{$sTool} declares no RETURNS sentence for its descriptions and {$sUri}'s to share");
			$this->assertTwinDescriptions((string)constant($sConst), $sUri, $oResource, $sTool, $oTool, 'console');
		}

		PortalMode::Remember('itop-portal');
		try {
			foreach (self::resources() as $sUri => $oResource) {
				$oTool = $aTools[self::TWINS[$sUri] ?? ''] ?? null;
				if ($oTool === null || !$oResource instanceof PortalAware) {
					continue; // not served in portal mode, so no portal text to agree on
				}
				$sClass = get_class($oTool);
				$sConst = defined($sClass.'::PORTAL_RETURNS') ? $sClass.'::PORTAL_RETURNS' : $sClass.'::RETURNS';
				$this->assertTwinDescriptions((string)constant($sConst), $sUri, $oResource, self::TWINS[$sUri], $oTool, 'portal');
			}
		} finally {
			PortalMode::Forget();
		}
	}

	private function assertTwinDescriptions(string $sReturns, string $sUri, object $oResource, string $sTool, object $oTool, string $sMode): void
	{
		$this->assertNotSame('', $sReturns, "{$sTool}'s sentence is empty, so this would pass on nothing");
		$this->assertStringContainsString($sReturns, (string)$oTool->getDescription(), "{$sTool}'s {$sMode} description does not say what it returns in the shared words");
		$this->assertStringContainsString($sReturns, (string)$oResource->getDescription(), "{$sUri}'s {$sMode} description does not say what it returns in {$sTool}'s words");
	}

	public function testEveryPromptHasATwinServedWhereverItIs(): void
	{
		$aPrompts = array_keys(MCPRegistry::GetPrompts());
		$aTwinned = array_keys(self::PROMPT_TWINS);
		sort($aPrompts);
		sort($aTwinned);
		$this->assertSame($aTwinned, $aPrompts, 'a prompt was added without a tool twin, or one was removed: give it a tool over the same handler and add the pair to PROMPT_TWINS (ADR 0025)');

		$aTools = MCPRegistry::GetTools();
		foreach (MCPRegistry::GetPrompts() as $sName => $oPrompt) {
			$sTool = self::PROMPT_TWINS[$sName] ?? '';
			$this->assertArrayHasKey($sTool, $aTools, "{$sName} names {$sTool} as its twin, which is not registered");
			$oTool = $aTools[$sTool];

			$this->assertSame($oPrompt->getToolset(), $oTool->getToolset(), "{$sTool} is not in the toolset of the prompt {$sName}");
			$this->assertSame([], array_values(array_diff($oTool->requiredProfiles(), $oPrompt->requiredProfiles())), "{$sTool} requires a profile {$sName} does not");
			if ($oPrompt instanceof PortalAware) {
				$this->assertInstanceOf(PortalAware::class, $oTool, "the prompt {$sName} is served in portal mode and {$sTool} is not");
			} else {
				$this->assertNotInstanceOf(PortalAware::class, $oTool, "{$sTool} is served in portal mode and the prompt {$sName} is not");
			}

			$aHints = $oTool->getAnnotations()?->jsonSerialize() ?? [];
			$this->assertSame(
				AccessPolicy::CAPABILITY_READ,
				AccessPolicy::CapabilityOf(
					array_key_exists('readOnlyHint', $aHints) ? (bool)$aHints['readOnlyHint'] : null,
					array_key_exists('destructiveHint', $aHints) ? (bool)$aHints['destructiveHint'] : null
				),
				"{$sTool} is not graded read"
			);

			// Same handler: the tool answers with the prompt's messages, and both ask the prompt whether to be offered.
			$sSource = (string)file_get_contents((new \ReflectionClass($oTool))->getFileName());
			$this->assertStringContainsString('::Messages()', $sSource, "{$sTool} does not answer with its prompt's messages");
			$this->assertStringContainsString('::Offered()', $sSource, "{$sTool} is not offered where its prompt is");
		}
	}

	public function testAPromptsAndItsTwinsDescriptionsSayWhatItIsForInTheSameWords(): void
	{
		$aTools = MCPRegistry::GetTools();
		foreach (MCPRegistry::GetPrompts() as $sName => $oPrompt) {
			$oTool = $aTools[self::PROMPT_TWINS[$sName]];
			$sPrompt = get_class($oPrompt);
			$this->assertNotSame('', (string)constant($sPrompt.'::RETURNS'));
			$this->assertStringContainsString((string)constant($sPrompt.'::RETURNS'), (string)$oPrompt->getDescription(), 'console prompt');
			$this->assertStringContainsString((string)constant($sPrompt.'::RETURNS'), (string)$oTool->getDescription(), 'console tool');

			PortalMode::Remember('itop-portal');
			try {
				$this->assertStringContainsString((string)constant($sPrompt.'::PORTAL_RETURNS'), (string)$oPrompt->getDescription(), 'portal prompt');
				$this->assertStringContainsString((string)constant($sPrompt.'::PORTAL_RETURNS'), (string)$oTool->getDescription(), 'portal tool');
			} finally {
				PortalMode::Forget();
			}
		}
	}
}
