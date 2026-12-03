<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Service\Read\AttributeDescription;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * The sibling of B12 (batch 5 notes): the database reads a word as 0, so `agent_id: "John"` matched every request with
 * no agent, and a word on a number matched the ones holding 0. A filter on an external key or a number takes a number.
 */
class NumericFilterRefusalTest extends ItopDataTestCaseAlias
{
	protected function setUp(): void
	{
		parent::setUp();
		if (!MetaModel::IsValidAttCode('UserRequest', 'agent_id')) {
			$this->markTestSkipped('Needs request management.');
		}
	}

	private function refusal(callable $fCall): string
	{
		try {
			$fCall();
		} catch (ToolCallException $e) {
			return $e->getMessage();
		}
		$this->fail('the filter was accepted');
	}

	public function testAWordOnAnExternalKeyIsRefusedOnSearchAndCount(): void
	{
		foreach (['John', '', 'abc1', true] as $mValue) {
			$sSearch = $this->refusal(fn () => ObjectSearchByClass::execute('UserRequest', ['agent_id' => $mValue]));
			$sCount = $this->refusal(fn () => ObjectCount::execute('UserRequest', ['agent_id' => $mValue]));

			$this->assertSame("The filter on 'agent_id' takes the id of the object it points to, a number.", $sSearch);
			$this->assertSame($sSearch, $sCount);
			$this->assertStringNotContainsString('John', $sSearch, 'the value is not quoted back');
		}
	}

	public function testAnIdIsStillAFilter(): void
	{
		foreach ([0, 12345678, '12345678', ' 7'] as $mValue) {
			$aCount = ToolOutput::Decode(ObjectCount::execute('UserRequest', ['agent_id' => $mValue]));
			$this->assertArrayHasKey('total', $aCount);
		}
	}

	public function testAWordOnANumberIsRefused(): void
	{
		$oRefusal = null;
		foreach (['UserRequest' => 'time_spent', 'Server' => 'id'] as $sClass => $sAttCode) {
			if (!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
				continue;
			}
			$oAttDef = MetaModel::GetAttributeDef($sClass, $sAttCode);
			$oRefusal = AttributeDescription::FilterRefusal($oAttDef, $sAttCode, 'abc');
			if ($oRefusal !== null) {
				$this->assertSame("The filter on '{$sAttCode}' takes a number.", $oRefusal);
				$this->assertNull(AttributeDescription::FilterRefusal($oAttDef, $sAttCode, '15'));
				$this->assertNull(AttributeDescription::FilterRefusal($oAttDef, $sAttCode, 15));
				$this->assertNull(AttributeDescription::FilterRefusal($oAttDef, $sAttCode, null));

				return;
			}
		}
		$this->assertNotNull($oRefusal, 'no number the datamodel has was refused a word');
	}
}
