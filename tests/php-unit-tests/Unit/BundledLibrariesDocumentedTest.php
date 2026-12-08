<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * doc/extending.md tells a pack author which libraries the release carries. A package that composer.lock gains or
 * loses has to change that table.
 */
class BundledLibrariesDocumentedTest extends TestCase
{
	private const ROOT = __DIR__.'/../../..';

	public function testTheTableNamesEveryRuntimePackageAndNoOther(): void
	{
		$aLocked = array_column(json_decode((string)file_get_contents(self::ROOT.'/composer.lock'), true)['packages'], 'name');

		preg_match('/^\| Bundled here \|.*(?:\n\|.*)+/m', (string)file_get_contents(self::ROOT.'/doc/extending.md'), $aTable);
		$this->assertNotEmpty($aTable, 'the table of bundled libraries is gone from doc/extending.md');
		preg_match_all('#`([a-z0-9-]+/[a-z0-9._-]+)`#', $aTable[0], $aNamed);
		$aNamed = $aNamed[1];

		sort($aLocked);
		sort($aNamed);
		$this->assertSame($aLocked, $aNamed);
	}
}
