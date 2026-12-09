<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Support;

use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Write\DeletionCascade;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use DeletionPlan;
use Mcp\Schema\ToolAnnotations;

/**
 * A pack's tool that deletes, for ElementContractCheckerTest: it says what it removed with NoteDeletion(), the third way
 * to say it, and asks for the files that go with the object (R31-PA-1).
 */
class WritePackToolDeleting extends FixtureTool
{
	public function getAnnotations(): ?ToolAnnotations
	{
		return new ToolAnnotations('A delete', false, true, false, false);
	}

	public function execute(bool $simulate = true): mixed
	{
		$simulate = DryRun::Simulated($simulate);
		$oPlan = new DeletionPlan();
		DeletionCascade::PlanAttachments($oPlan, 'Thing::1');
		if (!$simulate) {
			WriteSummary::NoteDeletion($oPlan);
		}

		return $simulate ? 'rehearsed' : 'deleted';
	}
}
