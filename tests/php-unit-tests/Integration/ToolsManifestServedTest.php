<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Test\Support\CallsToolsOnTheWire;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;

require_once __DIR__.'/../bootstrap.php';

/**
 * R29-3 (live review 2026-12-09): the manifest stored `"outputSchema": null` for fourteen tools that tools/list does not send
 * the key for, so hashing a tool exactly as served failed on them. Every core tool a console connection is served is, member for
 * member, the definition the manifest holds, and its digest follows the recipe the manifest states.
 *
 * @group integration
 */
class ToolsManifestServedTest extends ItopDataTestCaseAlias
{
	use CallsToolsOnTheWire;

	/** Ends its description with the instance's own transition labels (ADR 0028, Amendment 1): the one documented difference. */
	private const INSTANCE_DERIVED = ['core_object_apply_stimulus'];

	/** Keys sorted at every depth, lists in their order: what the manifest's `digest` says to do to a served tool. */
	private static function sorted(mixed $mValue): mixed
	{
		if (is_object($mValue)) {
			$aMembers = get_object_vars($mValue);
			ksort($aMembers, SORT_STRING);
			$oSorted = new \stdClass();
			foreach ($aMembers as $sKey => $mMember) {
				$oSorted->$sKey = self::sorted($mMember);
			}

			return $oSorted;
		}

		return is_array($mValue) ? array_map([self::class, 'sorted'], $mValue) : $mValue;
	}

	public function testEveryServedCoreToolIsItsManifestEntryAndItsDigestFollowsTheRecipe(): void
	{
		$sScript = dirname(__DIR__, 3).'/tools/tools-manifest.php';
		if (!is_file($sScript)) {
			$this->markTestSkipped('tools/ is not part of the release archive.');
		}
		$oManifest = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($sScript).' 2>&1'), false, 512, JSON_THROW_ON_ERROR);

		$oSession = $this->ask([
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'altioo-mcp-tests', 'version' => '1.0.0']],
		]);
		$aServed = [];
		$sCursor = null;
		do {
			$aParams = $sCursor === null ? new \stdClass() : ['cursor' => $sCursor];
			$oAnswer = $this->ask(['jsonrpc' => '2.0', 'id' => ++$this->iRequestId, 'method' => 'tools/list', 'params' => $aParams], $oSession['session']);
			$this->assertInstanceOf(\stdClass::class, $oAnswer['body']->result ?? null, 'tools/list: '.json_encode($oAnswer['body']));
			foreach ($oAnswer['body']->result->tools as $oTool) {
				$aServed[$oTool->name] = $oTool;
			}
			$sCursor = $oAnswer['body']->result->nextCursor ?? null;
		} while ($sCursor !== null);

		$iChecked = 0;
		foreach ($oManifest->tools as $sName => $oEntry) {
			if (in_array($sName, self::INSTANCE_DERIVED, true) || !isset($aServed[$sName])) {
				continue; // not served to this caller: the manifest is the whole list, tools/list is filtered
			}
			$sServed = json_encode(self::sorted($aServed[$sName]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			$this->assertSame(
				json_encode($oEntry->definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
				$sServed,
				"{$sName}: the manifest holds a definition tools/list does not serve"
			);
			$this->assertSame($oEntry->sha256, hash('sha256', $sServed), "{$sName}: the tool as served does not hash to the manifest's digest");
			$iChecked++;
		}
		$this->assertGreaterThan(15, $iChecked, 'almost nothing was compared');
	}
}
