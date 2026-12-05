<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Altioo\iTop\Extension\MCP\Core\ResourceTemplates\ClassDetail;
use Altioo\iTop\Extension\MCP\Core\Tools\ClassSchema;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use MetaModel;

require_once __DIR__.'/../bootstrap.php';

/**
 * The schema of a class answers, whatever the class is (profile pass 2026-12-04, PF-1).
 *
 * `Change` did not: `Change.child_changes_list` is a link set whose value set is `SELECT Change WHERE id != :this->id`,
 * and iTop cannot work a list out of an object that is not there. The tool and its resource twin answered "Error while
 * executing tool", on iTop 3.2 and 3.3, for the class every change transition tells a client to read first.
 */
class SchemaOfEveryClassTest extends ItopDataTestCaseAlias
{
	private function needsChange(): void
	{
		if (!MetaModel::IsValidAttCode('Change', 'child_changes_list')) {
			$this->markTestSkipped('Needs the change management datamodel (Change.child_changes_list).');
		}
	}

	/** @return array<string, mixed> */
	private function toolSchema(string $sClass): array
	{
		return ToolOutput::Decode(ClassSchema::execute($sClass));
	}

	public function testTheSchemaOfChangeIsServed(): void
	{
		$this->needsChange();

		$aAttributes = $this->toolSchema('Change')['attributes'];

		$this->assertArrayHasKey('title', $aAttributes, 'the schema is the one a create reads');
		$this->assertArrayHasKey('start_date', $aAttributes);
		$this->assertArrayHasKey('reject_reason', $aAttributes);
	}

	public function testTheListThatNeedsAnObjectIsDescribedWithoutValues(): void
	{
		$this->needsChange();

		$aList = $this->toolSchema('Change')['attributes']['child_changes_list'];

		$this->assertArrayHasKey('values', $aList, 'the attribute is described, with no list');
		$this->assertNull($aList['values']);
		$this->assertSame('Change', $aList['targetClass']);
		$this->assertNotSame('', trim((string)($aList['valuesHint'] ?? '')), 'and says why there is none');
		$this->assertStringContainsString('depend', (string)$aList['valuesHint']);
		$this->assertArrayHasKey('writeHint', $aList, 'how to write it is still said');
	}

	public function testTheResourceOfChangeIsServed(): void
	{
		$this->needsChange();

		$aResource = json_decode((new ClassDetail())->read('itop://core/class/Change', 'Change'), true, 512, JSON_THROW_ON_ERROR);
		$aTool = $this->toolSchema('Change');

		unset($aTool['reported'], $aResource['reported']);
		$this->assertSame($aTool, $aResource);
		$this->assertNull($aResource['attributes']['child_changes_list']['values']);
	}

	/** The class of the defect, not the one class: no class may fail to describe itself. */
	public function testNoServedClassFailsToDescribeItself(): void
	{
		$aFailed = [];
		foreach (MetaModel::GetClasses('bizmodel') as $sClass) {
			if (!ExclusionPolicy::Serves($sClass)) {
				continue;
			}
			try {
				$this->toolSchema($sClass);
			} catch (\Throwable $e) {
				if (!ToolRefusal::Is($e)) {
					$aFailed[$sClass] = get_class($e).': '.$e->getMessage();
				}
			}
		}

		$this->assertSame([], $aFailed);
	}
}
