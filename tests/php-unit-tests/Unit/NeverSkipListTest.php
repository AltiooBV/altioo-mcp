<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, R27-AR-2: the security regression tests that may never skip in CI are listed in
 * tools/ci/never-skip.txt, and tools/ci/check-never-skip.php fails the integration step when one skips or does not run.
 * This holds the two without an iTop: every entry names a test that exists, and the checker says no when it should.
 */
class NeverSkipListTest extends TestCase
{
	// tests/php-unit-tests/Unit -> module root
	private const ROOT = __DIR__.'/../../..';

	/** @var array<int, string> */
	private array $aFiles = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!is_file(self::ROOT.'/tools/ci/never-skip.txt')) {
			$this->markTestSkipped('tools/ is not in the release archive.');
		}
	}

	protected function tearDown(): void
	{
		array_map('unlink', $this->aFiles);
		parent::tearDown();
	}

	/** A renamed test would otherwise be found only by an install that runs it. */
	public function testEveryEntryNamesATestThatExists(): void
	{
		$aEntries = array_values(array_filter(
			array_map('trim', (array)file(self::ROOT.'/tools/ci/never-skip.txt')),
			static fn (string $sLine): bool => $sLine !== '' && $sLine[0] !== '#'
		));
		$this->assertNotSame([], $aEntries);

		foreach ($aEntries as $sLine) {
			[, , $sTest] = preg_split('/\s+/', $sLine);
			[$sClass, $sMethod] = explode('::', $sTest.'::', 3);
			$sFile = self::ROOT."/tests/php-unit-tests/Integration/{$sClass}.php";
			$this->assertFileExists($sFile, $sLine);
			if ($sMethod !== '') {
				$this->assertTrue(SourceCalls::OfFile($sFile)->HasMethod($sMethod), "{$sClass} has no {$sMethod}(): {$sLine}");
			}
		}
	}

	/** @return array<string, array{0: string, 1: array<int, array{0: string, 1: string, 2: string}>, 2: int, 3: string}> */
	public static function runs(): array
	{
		$aPassed = [['SecurityTest', 'testHolds', ''], ['SecurityTest', 'testCases with data set "a"', ''], ['SecurityTest', 'testCases with data set "b"', '']];

		return [
			'all ran and passed' => ["default * SecurityTest\n", $aPassed, 0, 'ran and passed'],
			'one skipped' => ["default * SecurityTest::testHolds\n", [['SecurityTest', 'testHolds', 'skipped']], 1, 'SecurityTest::testHolds skipped'],
			'one case of a provider skipped' => ["default * SecurityTest::testCases\n", [$aPassed[1], ['SecurityTest', 'testCases with data set "b"', 'skipped']], 1, 'testCases skipped'],
			'a skip in a listed class' => ["default * SecurityTest\n", [$aPassed[0], ['SecurityTest', 'testOther', 'skipped']], 1, 'SecurityTest skipped'],
			'one failed' => ["default * SecurityTest::testHolds\n", [['SecurityTest', 'testHolds', 'failure']], 1, 'testHolds failed'],
			'a method that did not run' => ["default * SecurityTest::testGone\n", $aPassed, 1, 'testGone did not run'],
			'a class that did not run' => ["default * OtherTest\n", $aPassed, 1, 'OtherTest did not run'],
			'another profile is not asked' => ["default * SecurityTest::testHolds\nitil * OtherTest\n", $aPassed, 0, 'ran and passed'],
			'another branch is not asked' => ["default * SecurityTest::testHolds\ndefault 3.3 OtherTest\n", $aPassed, 0, 'ran and passed'],
			'this branch is asked' => ["default 3.2 OtherTest\n", $aPassed, 1, 'did not run'],
			'a line that cannot be read' => ["default SecurityTest\n", $aPassed, 1, 'line 1'],
			'a list that asks for nothing' => ["# nothing\n", $aPassed, 1, 'asks for nothing'],
		];
	}

	/**
	 * @dataProvider runs
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $aCases Class, test name, and the element PHPUnit adds.
	 */
	public function testTheCheckerFailsTheStepWhenAListedTestDidNotRunAndPass(string $sList, array $aCases, int $iExit, string $sSays): void
	{
		$sXml = '';
		foreach ($aCases as [$sClass, $sName, $sElement]) {
			$sXml .= sprintf(
				'<testcase name="%s" class="Altioo\\Test\\%s">%s</testcase>',
				htmlspecialchars($sName, ENT_QUOTES),
				$sClass,
				$sElement === '' ? '' : "<{$sElement}/>"
			);
		}

		$aPipes = [];
		$rProcess = proc_open(
			[PHP_BINARY, self::ROOT.'/tools/ci/check-never-skip.php', $this->file("<testsuites><testsuite>{$sXml}</testsuite></testsuites>"), 'default', '3.2', $this->file($sList)],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$aPipes
		);
		$this->assertIsResource($rProcess);
		$sOutput = stream_get_contents($aPipes[1]).stream_get_contents($aPipes[2]);
		$iCame = proc_close($rProcess);

		$this->assertSame($iExit, $iCame, $sOutput);
		$this->assertStringContainsString($sSays, $sOutput);
	}

	private function file(string $sContent): string
	{
		$sFile = (string)tempnam(sys_get_temp_dir(), 'never-skip');
		file_put_contents($sFile, $sContent);
		$this->aFiles[] = $sFile;

		return $sFile;
	}
}
