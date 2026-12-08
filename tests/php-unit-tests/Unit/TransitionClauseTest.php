<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Service\Rights\ServedAccess;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * ADR 0028, Amendment 1: the console description of `core_object_apply_stimulus` lists the labels the server gives it,
 * at most fifteen, and "…" when there are more. The labels here are made up; which ones an account is given is
 * `TransitionDescriptionTest` (integration), read from the running iTop.
 */
class TransitionClauseTest extends TestCase
{
	protected function tearDown(): void
	{
		ServedAccess::Forget();
	}

	private function descriptionWith(int $iLabels): string
	{
		$aLabels = $iLabels === 0 ? [] : array_map(static fn (int $i): string => sprintf('label-%02d', $i), range(1, $iLabels));
		ServedAccess::Remember(
			static fn (): array => ['toolsets' => [], 'tools' => [], 'capabilities' => [], 'prompts' => []],
			static fn (): array => [],
			null,
			static fn (): array => $aLabels
		);

		return (string)(new ObjectApplyStimulus())->getDescription();
	}

	public function testAFewLabelsAreAllListed(): void
	{
		$sDescription = $this->descriptionWith(3);

		$this->assertStringContainsString('may apply: label-01, label-02, label-03. ', $sDescription);
		$this->assertStringNotContainsString('…', $sDescription);
	}

	public function testMoreThanFifteenAreCutAndSaySo(): void
	{
		$sDescription = $this->descriptionWith(17);

		$this->assertStringContainsString('label-15, … ', $sDescription);
		$this->assertStringNotContainsString('label-16', $sDescription);
		$this->assertStringNotContainsString('…', $this->descriptionWith(15));
	}

	public function testNoLabelNoClause(): void
	{
		$this->assertStringNotContainsString('may apply', $this->descriptionWith(0));
	}
}
