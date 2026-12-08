<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Support;

use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Mcp\Schema\ToolAnnotations;

/**
 * A pack's tool that writes (not read-only), for ElementContractCheckerTest: it rehearses as it should (DryRun::Simulated())
 * and never says what it committed, through WriteSummary, so a write iTop keeps no history of would not be counted.
 */
class WritePackToolNoSummary extends FixtureTool
{
	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations('A write', false, false, false, false);
	}

	public function execute(bool $simulate = true): mixed
	{
		$simulate = DryRun::Simulated($simulate);

		return $simulate ? 'rehearsed' : 'written';
	}
}
