<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Support;

use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use Mcp\Schema\ToolAnnotations;

/**
 * A pack's tool that is graded as a write and writes no iTop object (a preference of its own), for ElementContractCheckerTest:
 * it says so with WriteSummary::NoteNothing() and nothing else.
 */
class WritePackToolNoteNothing extends FixtureTool
{
	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations('A preference', false, false, true, false);
	}

	public function execute(bool $simulate = true): mixed
	{
		$simulate = DryRun::Simulated($simulate);
		if (!$simulate) {
			WriteSummary::NoteNothing();
		}

		return $simulate ? 'rehearsed' : 'saved';
	}
}
