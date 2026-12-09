<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Service\Audit\AttemptSummary;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * R30-2: what a refused write was aimed at, read from its own arguments. The datamodel and the exclusions are the
 * controller's to ask ({@see \Altioo\iTop\Extension\MCP\Controller\CallLog}, held by `RefusedWriteAuditTest`); this
 * is the reading, which must hold only numbers and one line of text.
 */
class AttemptSummaryTest extends TestCase
{
	private static function params(array $aArguments): string
	{
		return json_encode(['name' => 'core_object_update', 'arguments' => $aArguments], JSON_THROW_ON_ERROR);
	}

	public function testOneObjectIsNamedByClassAndId(): void
	{
		$aNamed = AttemptSummary::Named(self::params(['class' => 'UserRequest', 'id' => 15, 'attributes' => ['title' => 'secret']]));

		$this->assertSame('UserRequest', $aNamed['class']);
		$this->assertSame('UserRequest: 15', AttemptSummary::Line($aNamed['class'], $aNamed['ids']));
	}

	public function testABulkCallNamesItsIdsAndCountsTheTail(): void
	{
		$aNamed = AttemptSummary::Named(self::params(['class' => 'UserRequest', 'ids' => range(1, 60)]));

		$this->assertStringStartsWith('UserRequest: 1, 2, 3', AttemptSummary::Line('UserRequest', $aNamed['ids']));
		$this->assertStringEndsWith('(+10 more)', AttemptSummary::Line('UserRequest', $aNamed['ids']));
	}

	public function testOnlyPositiveNumbersAreIds(): void
	{
		$aNamed = AttemptSummary::Named(self::params(['class' => 'UserRequest', 'ids' => [3, '4', 0, -1, 'x; Person: 9', 3.5, null, ['a'], true]]));

		$this->assertSame([3 => true, 4 => true], $aNamed['ids']);
	}

	public function testACallThatNamesNoObjectGivesTheClassAlone(): void
	{
		$aNamed = AttemptSummary::Named(self::params(['class' => 'UserRequest', 'attributes' => []]));

		$this->assertSame('UserRequest', AttemptSummary::Line('UserRequest', $aNamed['ids']));
	}

	public function testAClassThatIsNotAStringIsNone(): void
	{
		$this->assertNull(AttemptSummary::Named(self::params(['class' => ['UserRequest'], 'id' => 1]))['class']);
		$this->assertNull(AttemptSummary::Named('not json')['class']);
		$this->assertNull(AttemptSummary::Named(null)['class']);
		$this->assertNull(AttemptSummary::Named(json_encode(['name' => 'x']))['class']);
	}

	public function testTheCommentIsOneLineCutToTheColumn(): void
	{
		$this->assertSame('first second', AttemptSummary::Comment(self::params(['comment' => "first\n\n  second\u{2028}"])));
		$this->assertSame(255, mb_strlen((string)AttemptSummary::Comment(self::params(['comment' => str_repeat('é', 400)]))));
		$this->assertNull(AttemptSummary::Comment(self::params(['comment' => "  \n "])));
		$this->assertNull(AttemptSummary::Comment(self::params(['comment' => ['no']])));
		$this->assertNull(AttemptSummary::Comment(self::params([])));
	}
}
