<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * Every answer of this module is JSON or plain text, and `DBObject::GetName()` is HTML-escaped (`R&amp;D`): a name is
 * read with `GetRawName()`. This holds the places only a portal reaches, which `PlainFriendlyNameTest` does not call.
 */
class PlainNameContractTest extends TestCase
{
	/** `GetName()` of a query expression, which is a code and not an object's name. */
	private const EXPRESSIONS = ['$oExpression->GetName()', '$oField->GetName()'];

	public function testNoAnswerIsBuiltFromTheEscapedName(): void
	{
		$sRoot = dirname(__DIR__, 3).'/src';
		$aFound = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sRoot, \FilesystemIterator::SKIP_DOTS)) as $oFile) {
			preg_match_all('/\$\w+->GetName\(\)/', (string)file_get_contents((string)$oFile), $aCalls);
			foreach (array_diff($aCalls[0], self::EXPRESSIONS) as $sCall) {
				$aFound[] = substr((string)$oFile, strlen($sRoot) + 1).': '.$sCall;
			}
		}

		$this->assertSame([], $aFound);
	}
}
