<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectBulkUpdate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCreate;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, R27-FB-1b (doc/adr/0012, Amendment 6): which values an external key accepts followed the data the
 * operator excluded, so a dry run told a member of a hidden team from a stranger. A key whose allowed-values query reads
 * something excluded is refused whatever the value, and each writing tool asks it in its own source (doc/adr/0014), before
 * it looks at a value. What it answers needs a datamodel: ExcludedKeyValuesTest.
 */
class KeyFollowsExcludedContractTest extends TestCase
{
	/** @return array<string, array{0: class-string, 1: string, 2: string}> Tool, its method, the first thing it does with a value. */
	public static function tools(): array
	{
		return [
			'create'        => [ObjectCreate::class, 'execute', WriteValues::class.'::Validated'],
			'update'        => [ObjectUpdate::class, 'execute', WriteValues::class.'::Validated'],
			'apply a stimulus' => [ObjectApplyStimulus::class, 'execute', WriteValues::class.'::Validated'],
			'bulk create'   => [ObjectBulkCreate::class, 'createOne', ObjectBulkCreate::class.'::validatedValues'],
			'bulk update'   => [ObjectBulkUpdate::class, 'execute', ObjectBulkUpdate::class.'::objectFor'],
		];
	}

	/** @dataProvider tools */
	public function testAToolAsksWhetherAKeyFollowsWhatIsExcludedBeforeItLooksAtAValue(string $sTool, string $sMethod, string $sThen): void
	{
		$this->assertTrue(
			SourceCalls::OfClass($sTool)->CallsInOrder([ExclusionPolicy::class.'::RefusalToSetKeys', $sThen], $sMethod),
			"{$sTool}::{$sMethod}() looks at a value before it has asked whether the key may be set"
		);
	}

	/** Decided by the datamodel and the setting alone: it is given no object and no value. */
	public function testTheRefusalIsGivenNoObjectAndNoValue(): void
	{
		foreach (['RefusalToSetKey' => ['string', 'string'], 'RefusalToSetKeys' => ['string', 'array']] as $sMethod => $aExpected) {
			$aTypes = array_map(
				static fn (\ReflectionParameter $oParameter): string => (string)$oParameter->getType(),
				(new ReflectionMethod(ExclusionPolicy::class, $sMethod))->getParameters()
			);
			$this->assertSame($aExpected, $aTypes, $sMethod);
		}
	}

	/** The query is parsed, not scanned: QueryNamesExcluded() withholds when unsure, which is too wide for refusing a write. */
	public function testTheQueryIsParsedAndNotScanned(): void
	{
		$oSource = SourceCalls::OfClass(ExclusionPolicy::class);

		$this->assertTrue($oSource->HasCall(ExclusionSearches::class.'::FilterReadsExcluded', 'keyFollowsExcluded'));
		$this->assertFalse($oSource->HasCallTo('QueryNamesExcluded'));
		$this->assertFalse(SourceCalls::OfClass(ExclusionSearches::class)->HasCallTo('QueryNamesExcluded', 'FilterReadsExcluded'));
	}

	/** A mandatory key of this kind is an excluded mandatory field: a create, a state change and a portal's actions follow. */
	public function testAMandatoryKeyOfThisKindIsAnExcludedMandatoryField(): void
	{
		$oSource = SourceCalls::OfClass(ExclusionPolicy::class);

		foreach (['RefusalToCreate', 'RefusalToTransition'] as $sMethod) {
			$this->assertTrue($oSource->HasCallTo('keyFollowsExcluded', $sMethod), $sMethod);
		}
		$this->assertTrue(SourceCalls::OfClass(PortalPolicy::class)->HasCall(ExclusionPolicy::class.'::RefusalToCreate', 'MayCreate'));
		$this->assertTrue(SourceCalls::OfClass(PortalPolicy::class)->HasCall(ExclusionPolicy::class.'::RefusalToTransition', 'StimuliOn'), 'a portal offers a state change that is always refused');
	}

	/** The only value a key allows is not filled in for one of this kind: it would say what the excluded data holds. */
	public function testTheOnlyAllowedValueIsNotFilledInForAKeyOfThisKind(): void
	{
		$this->assertTrue(SourceCalls::OfClass(EditPolicy::class)->HasCall(ExclusionPolicy::class.'::RefusalToSetKey', 'FillOnlyValues'));
	}

	/** A console is not a portal user's to be sent to. */
	public function testTheRefusalsAreWordedForTheMode(): void
	{
		$oSource = SourceCalls::OfClass(ExclusionPolicy::class);

		foreach (['RefusalToSetKey', 'RefusalToTransition', 'consoleHint'] as $sMethod) {
			$this->assertTrue($oSource->HasCall(\Altioo\iTop\Extension\MCP\Helper\PortalMode::class.'::Current', $sMethod), $sMethod);
		}
		$this->assertTrue($oSource->HasCallTo('consoleHint', 'RefusalToCreate'));
	}
}
