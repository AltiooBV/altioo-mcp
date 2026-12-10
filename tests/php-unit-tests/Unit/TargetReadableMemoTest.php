<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Read\TargetReadable;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * R30-RT-1: ADR 0030's readable-target check asked the database once per external field per object. The answer for a target is
 * asked once per request, for one account in one mode, and never carried to another account, another mode or the next request.
 */
class TargetReadableMemoTest extends TestCase
{
	protected function tearDown(): void
	{
		TargetReadable::Forget();
		WriteSummary::Forget();
		parent::tearDown();
	}

	/** @return array{0: \Closure(): bool, 1: \stdClass} */
	private static function counting(bool $bAnswer): array
	{
		$oCount = new \stdClass();
		$oCount->n = 0;

		return [static function () use ($oCount, $bAnswer): bool {
			$oCount->n++;

			return $bAnswer;
		}, $oCount];
	}

	public function testManyFieldsAndRowsSharingATargetAskOnce(): void
	{
		[$fAsk, $oCount] = self::counting(true);

		for ($i = 0; $i < 50; $i++) {
			$this->assertTrue(TargetReadable::Found(7, null, 'Person', 12, $fAsk), 'two labels of a key, on each of fifty rows');
		}

		$this->assertSame(1, $oCount->n);
	}

	public function testAnotherTargetAnotherAccountAnotherModeOrTheNextRequestIsAskedAgain(): void
	{
		[$fAsk, $oCount] = self::counting(true);

		TargetReadable::Found(7, null, 'Person', 12, $fAsk);
		TargetReadable::Found(7, null, 'Person', 13, $fAsk);
		TargetReadable::Found(7, null, 'Contact', 12, $fAsk);
		TargetReadable::Found(8, null, 'Person', 12, $fAsk);
		TargetReadable::Found(7, 'portal-a', 'Person', 12, $fAsk);
		$this->assertSame(5, $oCount->n, 'five different questions');

		TargetReadable::Forget();
		TargetReadable::Found(7, null, 'Person', 12, $fAsk);
		$this->assertSame(6, $oCount->n, 'the next request asks again');
	}

	/** A write can move the target out of what the account reads, so a later row of a bulk update asks again. */
	public function testAWriteTheRequestRecordsDropsWhatWasRemembered(): void
	{
		[$fBefore] = self::counting(true);
		[$fAfter, $oCount] = self::counting(false);

		$this->assertTrue(TargetReadable::Found(7, null, 'Person', 12, $fBefore));
		$this->assertTrue(TargetReadable::Found(7, null, 'Person', 12, $fAfter), 'the premise: remembered until a write');

		WriteSummary::Note('Person', 12, WriteSummary::UPDATED);
		$this->assertFalse(TargetReadable::Found(7, null, 'Person', 12, $fAfter), 'the person was moved');
		$this->assertFalse(TargetReadable::Found(7, null, 'Person', 12, $fAfter));
		$this->assertSame(1, $oCount->n, 'and remembered again from there');
	}

	public function testANoIsRememberedToo(): void
	{
		[$fAsk, $oCount] = self::counting(false);

		$this->assertFalse(TargetReadable::Found(7, null, 'Person', 12, $fAsk));
		$this->assertFalse(TargetReadable::Found(7, null, 'Person', 12, $fAsk));
		$this->assertSame(1, $oCount->n);
	}

	public function testAQueryThatFailsIsNotRemembered(): void
	{
		$fFail = static function (): bool {
			throw new \RuntimeException('down');
		};
		try {
			TargetReadable::Found(7, null, 'Person', 12, $fFail);
			$this->fail('the failure was swallowed');
		} catch (\RuntimeException) {
		}

		[$fAsk, $oCount] = self::counting(true);
		$this->assertTrue(TargetReadable::Found(7, null, 'Person', 12, $fAsk));
		$this->assertSame(1, $oCount->n);
	}
}
