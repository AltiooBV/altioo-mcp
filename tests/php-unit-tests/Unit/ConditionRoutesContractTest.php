<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Api\AbstractObjectSearch;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectFindByName;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Core\Tools\PortalList;
use Altioo\iTop\Extension\MCP\Service\Read\NameSuggestion;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\SearchableModelReflection;
use Altioo\iTop\Extension\MCP\Service\Write\ExternalKeyPolicy;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__.'/../bootstrap.php';

/**
 * Every way a caller can name an attribute in a condition asks whether it may be searched (review 2026-12-09, R30-AR-1).
 *
 * A condition on a value the endpoint withholds reads it one prefix at a time: a masked secret (RT-3 of 2026-11-18), a
 * custom-fields value (doc/adr/0029), a key's label whose target the account may not read (doc/adr/0030).
 * `ObjectSerializer::IsUnsearchable()` says which, and each route asks it in its own source (doc/adr/0014). The routes
 * were a list written by hand, and `core_object_find_by_name`'s full-text search was missing from it (R30-RT-2).
 *
 * So the list is checked against the source. Every file under `src/` that builds a search condition is either a route on
 * {@see ASKS} or on {@see FIXED} with the reason it lets no caller choose the attribute. A new file that builds one fails
 * here until it is put on one of them.
 */
class ConditionRoutesContractTest extends TestCase
{
	/**
	 * What builds a condition, a sort, a full-text match or a query from text. A sort is `SetOrderBy(` or the order argument
	 * of `new DBObjectSet($search, $aOrderBy)` (anything but an empty array), and OQL is `FromOQL(` or `FromOQL_AllData(`
	 * (R31-AR-1). A union is a query too, and the match ignores case, as PHP's method and class names do (R30-AR-2).
	 */
	private const BUILDS = '/->AddCondition(?:Expression|_FullText[A-Za-z]*|_PointingTo|_ReferencedBy|Advanced)?\(|::FromOQL(?:_AllData)?\(|->SetOrderBy\(|new \\\\?DBObjectSet\([^,;()]*(?:\([^()]*\))?[^,;()]*,\s*+(?!\[\s*\])|new \\\\?DB(?:Object|Union)Search\(|->Intersect\(/i';

	/**
	 * The routes where a caller names the attribute, and the method that asks IsUnsearchable() for it.
	 *
	 * @return array<string, array{0: class-string, 1: string}>
	 */
	public static function asks(): array
	{
		return [
			'search by class, filter'           => [ObjectSearchByClass::class, 'execute'],
			'count, any attribute it looks at'  => [ObjectCount::class, 'mayRead'],
			'search, sort'                      => [AbstractObjectSearch::class, 'isMasked'],
			'the OQL checker, every OQL route'  => [SearchableModelReflection::class, 'masked'],
			'the suggestion of a name'          => [NameSuggestion::class, 'NearAttributes'],
			'find by name, the full-text match' => [ObjectFindByName::class, 'matchesIn'],
			'a key given as a criteria object'  => [ExternalKeyPolicy::class, 'refusalForCriteria'],
		];
	}

	/**
	 * Files that build a condition the caller does not choose the attribute of, and why.
	 *
	 * @var array<string, string>
	 */
	private const FIXED = [
		'Core/Tools/ObjectSearchByOQL.php'           => 'the caller\'s OQL, checked by SearchableModelReflection (asks)',
		'Core/Tools/MyActivity.php'                  => 'the audit rows of the caller\'s own account, by user and date',
		'Core/Tools/ObjectHistory.php'               => 'the audit rows of the changes it lists, by user and change',
		'Core/Tools/PortalList.php'                  => 'the portal\'s own lists, and a search over the columns the portal shows (live check 2026-12-09)',
		'Hook/AuditHousekeeping.php'                 => 'the retention purge, by date',
		'Service/Access/AllowedValues.php'           => 'the datamodel\'s own value set, and a name search on friendlyname only, which IsNamed() asks',
		'Service/Audit/ChangeSummary.php'            => 'the operations of one change, by change',
		'Service/Portal/PortalAccess.php'            => 'attachments of one host, by host and id',
		'Service/Portal/PortalBricks.php'            => 'the portal\'s own brick queries',
		'Service/Portal/PortalPolicy.php'            => 'the portal\'s scopes, and objects by id',
		'Service/Portal/PortalRows.php'              => 'the portal\'s lists and tabs, objects by id and a parent key',
		'Service/Read/DatamodelReader.php'           => 'parses a datamodel condition back to OQL, runs nothing',
		'Service/Read/ObjectHistory.php'             => 'the change log of one object, by class, key and attribute',
		'Service/Read/ObjectQuery.php'               => 'objects by id',
		'Service/Read/ShownSet.php'                  => 'adds the states that show a sorted field, from the datamodel, to a search a route already checked, and asks one object again for the words it matched, over the fields it shows',
		'Service/Rights/DetectionRuleTampering.php'  => 'reads the class of an audit rule, runs nothing',
		'Service/Rights/ExclusionSearches.php'       => 'narrows a search by excluded classes; its full-text helper leaves out what the caller withholds ($fWithheld)',
		'Service/Rights/FormHiding.php'              => 'adds the states that show a field, from the datamodel, to a search a route already checked',
		'Service/Rights/ExclusionSettings.php'       => 'the account\'s profiles, by user and name',
		'Service/Rights/RecipientQueries.php'        => 'reads the class of a recipient query, runs nothing',
		'Service/Rights/WriteCap.php'                => 'link rows of the objects a write touched, by key',
		'Service/Write/DeletionCascade.php'          => 'the attachments of a deleted object, by item_class and item_id, and of those, by id (ADR 0026, Amendment 3)',
		'Service/Write/EditPolicy.php'               => 'a key\'s value by id',
	];

	/**
	 * @dataProvider asks
	 */
	public function testEveryWayOfNamingAnAttributeInAConditionAsksWhetherItMayBeSearched(string $sClass, string $sMethod): void
	{
		// By file: SearchableModelReflection extends a class that needs iTop to load.
		$oSource = SourceCalls::OfFile(self::src().'/'.self::relative($sClass));

		$this->assertTrue($oSource->HasCall(ObjectSerializer::class.'::IsUnsearchable', $sMethod), "{$sClass}::{$sMethod}() lets a withheld value be searched on");
		$this->assertFalse($oSource->HasCall(ObjectSerializer::class.'::IsSensitive', $sMethod), "{$sClass}::{$sMethod}() asks only whether a value is masked");
	}

	/**
	 * The routes where a caller's condition, join, sort or group reaches a field, and the method that guards it where the
	 * object's form hides that field (doc/adr/0004, Amendment 3).
	 *
	 * @return array<string, array{0: class-string, 1: string}>
	 */
	public static function guards(): array
	{
		return [
			'search by class'            => [ObjectSearchByClass::class, 'execute'],
			'search by OQL'              => [ObjectSearchByOQL::class, 'execute'],
			'count, console'             => [ObjectCount::class, 'inConsole'],
			'find by name'               => [ObjectFindByName::class, 'matchesIn'],
			'a key as a query, criteria' => [ExternalKeyPolicy::class, 'theOne'],
		];
	}

	/**
	 * @param class-string $sClass
	 *
	 * @dataProvider guards
	 */
	public function testEachRouteReadsAFieldOnlyWhereTheObjectsFormShowsIt(string $sClass, string $sMethod): void
	{
		$this->assertTrue(SourceCalls::OfFile(self::src().'/'.self::relative($sClass))->HasCall(FormHiding::class.'::Guard', $sMethod), "{$sClass}::{$sMethod}() matches a field where the object's form hides it");
	}

	/**
	 * iTop's own lookup of a key runs a query or a criteria object with none of these rules, so it is given the id the
	 * policy found, and a key in a row of a list is an id from the start (review 2026-12-10, R35-11 and R35-4).
	 */
	public function testITopIsNeverHandedTheCallersSearchForAKey(): void
	{
		$sValidated = SourceCalls::OfFile(self::src().'/Service/Write/WriteValues.php')->Code('Validated');
		$this->assertStringContainsString('ExternalKeyPolicy::RefusalFor($sClass,$sAttCode,$value,$iFound)', $sValidated);
		$this->assertStringContainsString('RestValue::FromDecodedJson($iFound??$value)', $sValidated);

		$oPolicy = SourceCalls::OfFile(self::src().'/'.self::relative(ExternalKeyPolicy::class));
		$this->assertStringContainsString('if($oAttDef->IsLinkSet()&&is_array($value)){returnself::refusalInRows(', $oPolicy->Code('RefusalFor'), 'the rows of a list are asked in both modes');
	}

	public function testThePortalsSearchLooksOnlyInWhatTheObjectsFormShows(): void
	{
		$this->assertTrue(SourceCalls::OfFile(self::src().'/'.self::relative(PortalList::class))->HasCall(FormHiding::class.'::GuardAdded', 'addSearch'));
	}

	public function testAReadLeavesOutWhatTheObjectsFormHides(): void
	{
		$this->assertTrue(SourceCalls::OfFile(self::src().'/'.self::relative(ObjectSerializer::class))->HasCall(FormHiding::class.'::HiddenOn', 'MayReadAttribute'));
	}

	/** The one route that serves a value without ObjectSerializer (review 2026-12-10, R32-5). */
	public function testADocumentIsNotServedWhereTheObjectsFormHidesIt(): void
	{
		$this->assertTrue(SourceCalls::OfFile(self::src().'/Service/Access/DocumentFetch.php')->HasCall(FormHiding::class.'::HiddenOn', 'served'));
	}

	public function testEveryFileThatBuildsAConditionIsARouteThatAsksOrSaysWhyItNeedNot(): void
	{
		$aRoutes = array_map(static fn (array $aRoute): string => self::relative($aRoute[0]), self::asks());

		$aUnlisted = [];
		foreach (self::buildingFiles() as $sRelative) {
			if (!in_array($sRelative, $aRoutes, true) && !isset(self::FIXED[$sRelative])) {
				$aUnlisted[] = $sRelative;
			}
		}

		$this->assertSame([], $aUnlisted, 'These files build a search condition: if a caller can name the attribute, ask '
			.'ObjectSerializer::IsUnsearchable() and add the route to asks(); otherwise add the file to FIXED with the reason.');
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function shapes(): array
	{
		return [
			'a sort through SetOrderBy'               => ['$oSearch->SetOrderBy($aOrder);', true],
			'a sort as the set\'s order argument'     => ['$oSet = new DBObjectSet($oSearch, $aOrderBy, [], null, $limit, $offset);', true],
			'the same, qualified and with a call'     => ['$o = new \\DBObjectSet(ExclusionSearches::Narrowed($oSearch, $c), self::order($a, $c));', true],
			'a literal order'                         => ['new DBObjectSet($oSearch, [\'date\' => false], $aArgs);', true],
			'OQL with all data'                       => ['$o = DBObjectSearch::FromOQL_AllData($sOql);', true],
			'a union of searches'                     => ['$o = new \\DBUnionSearch([$oOne, $oOther]);', true],
			'a method in another case'                => ['$oSearch->addcondition(\'name\', $sName);', true],
			'a plain array call'                      => ['$a = array_intersect($aOne, $aOther);', false],
			'OQL'                                     => ['$o = DBObjectSearch::FromOQL($sOql);', true],
			'a set of one query, no order'            => ['$o = new DBObjectSet($oSearch);', false],
			'a set with an empty order'               => ['$o = new DBObjectSet($oSearch, [], $aArgs);', false],
			'a set with an empty order, spaced'       => ['$o = new DBObjectSet($oSearch, [ ], $aArgs);', false],
			'a set of an id lookup'                   => ['$o = new DBObjectSet(ObjectQuery::ById($c, $i));', false],
		];
	}

	/**
	 * The pattern is what the list is checked with, so it is checked itself (R31-AR-1).
	 *
	 * @dataProvider shapes
	 */
	public function testThePatternSeesEveryWayCodeSortsOrBuildsAQuery(string $sCode, bool $bSeen): void
	{
		$this->assertSame($bSeen, preg_match(self::BUILDS, $sCode) === 1, $sCode);
	}

	public function testNoFileIsListedThatNoLongerBuildsACondition(): void
	{
		$this->assertSame([], array_values(array_diff(array_keys(self::FIXED), self::buildingFiles())), 'FIXED lists a file that builds no condition: remove it.');
		foreach (self::FIXED as $sRelative => $sReason) {
			$this->assertNotSame('', trim($sReason), "{$sRelative} is on FIXED with no reason");
		}
	}

	/** @return array<int, string> Paths under src/, for every file that builds a condition. */
	private static function buildingFiles(): array
	{
		$aFiles = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::src(), RecursiveDirectoryIterator::SKIP_DOTS)) as $oFile) {
			if ($oFile->getExtension() !== 'php') {
				continue;
			}
			if (preg_match(self::BUILDS, (string)file_get_contents($oFile->getPathname())) === 1) {
				$aFiles[] = str_replace('\\', '/', substr($oFile->getPathname(), strlen(self::src()) + 1));
			}
		}
		sort($aFiles);

		return $aFiles;
	}

	private static function src(): string
	{
		return dirname(__DIR__, 3).'/src';
	}

	/** @param class-string $sClass */
	private static function relative(string $sClass): string
	{
		return str_replace('\\', '/', substr($sClass, strlen('Altioo\\iTop\\Extension\\MCP\\'))).'.php';
	}
}
