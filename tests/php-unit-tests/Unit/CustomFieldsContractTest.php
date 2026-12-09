<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Api\AbstractObjectSearch;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Service\Read\CustomFieldsView;
use Altioo\iTop\Extension\MCP\Service\Read\NameSuggestion;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectHistory;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\SearchableModelReflection;
use Altioo\iTop\Extension\MCP\Service\Read\StoredValue;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__.'/../bootstrap.php';

/**
 * A custom-fields attribute is served through its handler's form and no other way (doc/adr/0029).
 *
 * The behaviour is held by CustomFieldsServedTest, which needs iTop. This holds the places the rule is written, which a
 * new route would have to be written beside: where a value of an attribute is rendered, and the checks that keep a value
 * from being filtered on.
 */
class CustomFieldsContractTest extends TestCase
{
	public function testAValueIsRenderedFromTheFormBeforeAnythingElseCouldRenderIt(): void
	{
		$oSource = SourceCalls::OfClass(ObjectSerializer::class);

		$this->assertTrue(
			$oSource->CallsInOrder([CustomFieldsView::class.'::Of', StoredValue::class.'::Of'], 'Value'),
			'a custom-fields value could reach GetForJSON(), which holds every field the form hides'
		);
	}

	public function testTheFormIsBuiltAsTheAttributeBuildsItAndAHiddenFieldIsLeftOut(): void
	{
		$oSource = SourceCalls::OfClass(CustomFieldsView::class);

		foreach (['GetHandler', 'BuildForm', 'GetForm'] as $sCall) {
			$this->assertTrue($oSource->HasCallTo($sCall, 'Of'), "the form is not built with {$sCall}()");
		}
		$this->assertTrue($oSource->HasCallTo('GetHidden', 'fieldsOf'), 'a field the form hides is served');
		$this->assertStringContainsString('HiddenField', $oSource->Code('fieldsOf'), 'a HiddenField is served');
		foreach (['GetForJSON', 'GetAsJSON', 'GetAsHTML', 'GetAsCSV', 'GetAsXML', 'GetForTemplate'] as $sRender) {
			$this->assertFalse($oSource->HasCallTo($sRender), "the value is rendered by the handler's {$sRender}(), not by its form");
		}
		$this->assertTrue($oSource->HasCall(CustomFieldsView::class.'::fieldsOf', 'fieldsOf'), 'a sub-form is not walked');
		$this->assertTrue($oSource->HasString('The form of this custom-fields attribute could not be built, so none of its value is served.', 'Of'), 'a form that fails is not refused whole');
	}

	/**
	 * @return array<string, array{0: class-string, 1: string}>
	 */
	public static function filterSides(): array
	{
		return [
			'search by class, filter' => [ObjectSearchByClass::class, 'execute'],
			'count, any attribute it looks at' => [ObjectCount::class, 'mayRead'],
			'search, sort' => [AbstractObjectSearch::class, 'isMasked'],
			'the OQL checker' => [SearchableModelReflection::class, 'masked'],
			'the suggestion of a name' => [NameSuggestion::class, 'NearAttributes'],
		];
	}

	/**
	 * @dataProvider filterSides
	 */
	public function testEveryWayOfNamingAnAttributeInAConditionAsksWhetherItMayBeSearched(string $sClass, string $sMethod): void
	{
		// By file: SearchableModelReflection extends a class that needs iTop to load.
		$oSource = SourceCalls::OfFile(dirname(__DIR__, 3).'/src/'.str_replace('\\', '/', substr($sClass, strlen('Altioo\\iTop\\Extension\\MCP\\'))).'.php');

		$this->assertTrue($oSource->HasCall(ObjectSerializer::class.'::IsUnsearchable', $sMethod), "{$sClass}::{$sMethod}() lets a custom-fields attribute be filtered on");
		$this->assertFalse($oSource->HasCall(ObjectSerializer::class.'::IsSensitive', $sMethod), "{$sClass}::{$sMethod}() asks only whether a value is masked");
	}

	public function testAHistoryEntryOfSuchAnAttributeLosesItsValuesBeforeAnythingIsDoneWithThem(): void
	{
		$this->assertTrue(
			SourceCalls::OfClass(ObjectHistory::class)->CallsInOrder([ObjectHistory::class.'::withoutCustomFieldsValues', ObjectHistory::class.'::masked'], 'read'),
			'a recorded value of a custom-fields attribute is served'
		);
		$this->assertTrue(SourceCalls::OfClass(ObjectHistory::class)->HasCall(CustomFieldsView::class.'::Is', 'withoutCustomFieldsValues'));
	}

	public function testNothingButTheStoredValueRendersAnAttributeWithGetForJson(): void
	{
		$aAllowed = [StoredValue::class];
		$aOffenders = [];
		$oFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/src', RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($oFiles as $oFile) {
			if ($oFile->getExtension() !== 'php') {
				continue;
			}
			$oSource = SourceCalls::OfFile($oFile->getPathname());
			if ($oSource->HasCallTo('GetForJSON') && !in_array($oSource->NamespaceName().'\\'.$oFile->getBasename('.php'), $aAllowed, true)) {
				$aOffenders[] = substr($oFile->getPathname(), strlen(dirname(__DIR__, 3)) + 1);
			}
		}

		$this->assertSame([], $aOffenders, 'a route renders a value with GetForJSON(), which for a custom-fields attribute holds every field of its handler');
	}
}
