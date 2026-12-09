<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;

require_once __DIR__.'/../bootstrap.php';

/**
 * R28-2 (live review 2026-12-08): on a live install eight tools never matched their hash in tools-manifest.json,
 * because the date examples were read from attribute classes the manifest's build has not loaded and the mention sentence
 * was read from the instance. The manifest is built without an iTop; a description built with one must be the same text, bar the one that is documented
 * (core_object_apply_stimulus's transition labels, ADR 0028 Amendment 1).
 */
class ToolDescriptionsStaticTest extends ItopDataTestCaseAlias
{
	private const INSTANCE_DERIVED = ['core_object_apply_stimulus'];

	public function testEveryDescriptionButOneIsWhatTheManifestWasBuiltFrom(): void
	{
		$sScript = dirname(__DIR__, 3).'/tools/tools-manifest.php';
		if (!is_file($sScript)) {
			$this->markTestSkipped('tools/ is not part of the release archive.');
		}
		// The manifest is built in a process of its own, where no datamodel is loaded: that is what it hashes.
		$sOut = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($sScript).' 2>&1');
		$aManifest = json_decode((string)$sOut, true, 512, JSON_THROW_ON_ERROR);

		$iChecked = 0;
		foreach (glob(dirname(__DIR__, 3).'/src/Core/Tools/*.php') ?: [] as $sPath) {
			$sShort = basename($sPath, '.php');
			if (str_starts_with($sShort, 'Abstract')) {
				continue;
			}
			$sClass = 'Altioo\\iTop\\Extension\\MCP\\Core\\Tools\\'.$sShort;
			$oTool = new $sClass();
			$sName = $oTool->getQualifiedName();
			if (in_array($sName, self::INSTANCE_DERIVED, true)) {
				continue;
			}
			$this->assertArrayHasKey($sName, $aManifest['tools'], $sName.' is not in the manifest');
			$this->assertSame(
				$aManifest['tools'][$sName]['definition']['description'],
				$oTool->getDescription(),
				$sName.': its description, with a datamodel loaded, is not the one the manifest hashes'
			);
			$iChecked++;
		}
		$this->assertGreaterThan(15, $iChecked);
	}
}
