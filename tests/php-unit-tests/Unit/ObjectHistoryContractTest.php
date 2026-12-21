<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectHistory as HistoryTool;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Core\CoreExtensions;
use Altioo\iTop\Extension\MCP\Service\Access\DocumentFetch;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectHistory;
use Altioo\iTop\Extension\MCP\Service\Rights\ChangeLogReservation;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Rights\FormHiding;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * The three gates that make the change log safe to serve.
 *
 * CMDBChangeOp is granted per profile, as a class, and the grant says nothing
 * about the object a row points at nor about the attribute it names: objkey is
 * an integer column. So a caller holding it could otherwise read the history
 * of objects its silo hides, and the former values of attributes it may not
 * read today. Each gate below is the difference between this tool and an OQL
 * query a model could write for itself, which is the reason the tool exists.
 *
 * A source scan for the same reason as CurrentUserContactTest: UserRights and
 * MetaModel do not exist without iTop, and a unit suite that boots neither can
 * still hold the invariant in place.
 */
class ObjectHistoryContractTest extends TestCase
{
	/**
	 * A secret does not come back through the change log.
	 *
	 * A read masks an attribute whose type iTop marks secret. The change log
	 * is a second copy of the same values, and it was not masked:
	 * AttributeDefinition records oldvalue and newvalue generically and
	 * AttributePassword does not override that, so changing an OAuth client's
	 * secret writes the old and the new one into a CMDBChangeOpSetAttribute
	 * row - which this tool then read back for anyone allowed the attribute.
	 *
	 * Rights were checked and sensitivity was not. They are different
	 * questions: iTop answers the second by attribute type, not by profile,
	 * and SECURITY.md says in as many words that a secret in a tracked
	 * attribute is a secret in five more places.
	 *
	 * The row survives - when, who and which attribute is what an auditor
	 * needs and discloses nothing - and an attribute the datamodel no longer
	 * declares is masked too, since nothing left can say whether it was a
	 * secret.
	 */
	public function testASecretIsNotReadableThroughTheChangeLog(): void
	{
		$oSource = SourceCalls::OfClass(ObjectHistory::class);

		$this->assertTrue($oSource->HasCall(ObjectSerializer::class.'::IsSensitive'), 'the history grades by rights alone');
		$this->assertTrue($oSource->HasConstant(ObjectSerializer::class.'::MASK'), 'a sensitive value is dropped or returned, not masked');
		$this->assertTrue(
			$oSource->UsesInOrder(['MetaModel::IsValidAttCode', ObjectSerializer::class.'::MASK'], 'masked'),
			'an attribute the datamodel no longer declares is reported in the clear'
		);
		$this->assertTrue(
			$oSource->CallsInOrder([ObjectHistory::class.'::masked', ObjectHistory::class.'::withCaseLogEntry'], 'read'),
			'the case-log text is resolved before the masking can reach it'
		);
	}

	/**
	 * A work note's history row says what was written.
	 *
	 * CMDBChangeOpSetAttributeCaseLog declares lastentry - an integer - and no
	 * oldvalue or newvalue, so a row about a case log said who wrote one and
	 * when, and nothing about what it said. That is not the wrong column being
	 * read: iTop never writes the text there, which is why the console renders
	 * those entries from the object instead.
	 *
	 * So the text is read from the object, after MayReadAttribute() has
	 * allowed the attribute the entry belongs to, and matched on date and user
	 * rather than on lastentry - an index that later entries push along, and
	 * that an edited log leaves pointing at somebody else's words. A wrong
	 * attribution on the tab an auditor reads is far worse than a missing one,
	 * so no match answers null.
	 */
	public function testACaseLogRowCarriesTheEntryThatWasWritten(): void
	{
		$oSource = SourceCalls::OfClass(ObjectHistory::class);

		$this->assertTrue($oSource->HasString('CMDBChangeOpSetAttributeCaseLog'), 'the one operation with no value of its own is not recognised');
		$this->assertTrue($oSource->HasString('GetAsArray') && $oSource->HasCallTo('GetAsArray'), 'the text is not read from the object that holds it');
		$this->assertStringNotContainsString("Get('lastentry')", $oSource->Code(), 'the entry is matched on an index that moves');
		$this->assertTrue(
			$oSource->CallsInOrder([ObjectSerializer::class.'::MayReadAttribute', ObjectHistory::class.'::withCaseLogEntry'], 'read'),
			'the text is read before the attribute rights have allowed it'
		);
		$this->assertStringContainsString('catch(\\Throwable', $oSource->Code(), 'one unreadable entry costs the whole history');
	}

	/**
	 * A case log the object's form hides is out of the query, so out of the total too, and unknown when asked for by name
	 * (doc/adr/0004, Amendment 8). Its text is the object's, which a read does not serve.
	 */
	public function testACaseLogTheFormHidesIsAskedOfInBothPlaces(): void
	{
		foreach ([[ObjectHistory::class, 'read'], [HistoryTool::class, 'execute']] as [$sClass, $sMethod]) {
			$oSource = SourceCalls::OfClass($sClass);
			$this->assertTrue($oSource->HasCall(FormHiding::class.'::HiddenOn', $sMethod), "{$sClass}::{$sMethod}() serves a hidden case log");
			$this->assertStringContainsString('instanceofAttributeCaseLog&&FormHiding::HiddenOn(', $oSource->Code($sMethod));
		}
		$sCode = SourceCalls::OfClass(ObjectHistory::class)->Code('read');
		$this->assertLessThan(strpos($sCode, 'DBObjectSearch::FromOQL'), strpos($sCode, 'FormHiding::HiddenOn('), 'asked before the query is built');
	}

	/**
	 * The object is the gate, and there is no second one.
	 *
	 * ActivityPanelHelper reads these same rows for whatever object is on
	 * screen and asks UserRights nothing about CMDBChangeOp: in the console,
	 * seeing the ticket is seeing its history. A class grant required here
	 * would make this stricter than the UI it mirrors, on an instance where
	 * nobody had granted something iTop never asks for - which is what it did,
	 * until a get on a real ticket came back with the object and no audit
	 * block.
	 */
	public function testTheChangeLogNeedsNoGrantOfItsOwn(): void
	{
		foreach ([[HistoryTool::class, 'execute'], [ObjectHistory::class, 'AttributionFor']] as [$sClass, $sMethod]) {
			$oSource = SourceCalls::OfClass($sClass);
			$this->assertFalse(
				$oSource->HasCallTo('IsActionAllowed', $sMethod) && $oSource->HasString('CMDBChangeOp', $sMethod),
				"{$sClass}::{$sMethod}() asks for a right the console does not"
			);
			$this->assertFalse(
				$oSource->HasCallTo('IsReadable', $sMethod),
				"{$sClass}::{$sMethod}() still gates on a class grant"
			);
		}
	}

	/**
	 * Newest first means by id, not by date.
	 *
	 * One change writes several CMDBChangeOp rows carrying that change's
	 * timestamp, so a date sort leaves their order to the database. iTop says
	 * so where it runs the same query, and orders by the id instead.
	 */
	public function testTheOrderIsByIdBecauseTimestampsRepeat(): void
	{
		$sCode = SourceCalls::OfClass(ObjectHistory::class)->Code();

		$this->assertStringContainsString("['id'=>false]", $sCode, 'newest-first is not ordered by id');
		$this->assertStringNotContainsString("['date'=>", $sCode, 'rows are still ordered by a timestamp several of them share');
	}

	/**
	 * The object gate, applied with the object set rather than the class alone
	 * - a silo answers per object. The tool asks it of the mode's access, which
	 * asks it of UserRights in both modes.
	 */
	public function testTheObjectMustBeOneTheCallerCouldHaveRead(): void
	{
		$oTool = SourceCalls::OfClass(HistoryTool::class);
		$sGate = SourceCalls::OfClass(ObjectAccess::class)->Code('Readable');

		$this->assertTrue($oTool->HasCallTo('Readable', 'execute'));
		$this->assertNotSame([], array_filter($oTool->Strings('execute'), static fn (string $s): bool => str_contains($s, 'not found.')), 'a refused object must not be distinguishable from an absent one');
		$this->assertStringContainsString('UR_ACTION_READ,newDBObjectSet(ObjectQuery::ById($sClass,$iId))', $sGate);
		$this->assertStringContainsString('UR_ACTION_READ,newDBObjectSet(ObjectQuery::ById($sFinalClass,$iId))', $sGate,
			'reading the parent was taken to say something about the leaf');
	}

	/**
	 * Today's rights, not the ones in force when the row was written. A
	 * revoked permission that stayed readable through the log would be a
	 * revocation in name only.
	 *
	 * Asked in the one place both ways in read the log, so that the portal's
	 * narrower read cannot be the one that forgets it.
	 */
	public function testEveryRowIsFilteredByTodaysAttributeRights(): void
	{
		$oSource = SourceCalls::OfClass(ObjectHistory::class);

		$this->assertTrue(
			$oSource->HasCall(ObjectSerializer::class.'::MayReadAttribute', 'read'),
			'rows naming an attribute are served without asking whether this caller may read it'
		);
		foreach (['For', 'Within'] as $sWay) {
			$this->assertTrue($oSource->HasCall(ObjectHistory::class.'::read', $sWay),
				"{$sWay}() reads the log without the gates read() applies");
		}
	}

	/**
	 * iTop files a row under get_class($this), so a leaf object's history is
	 * recorded under the leaf. Querying by the name the caller happened to ask
	 * about would match nothing and report "no history" for an object with
	 * plenty.
	 */
	public function testTheLogIsQueriedUnderTheObjectsOwnClass(): void
	{
		$this->assertStringContainsString(
			'get_class($oObject)',
			SourceCalls::OfClass(ObjectHistory::class)->Code('read')
		);
	}

	public function testItIsItsOwnToolsetSoAnOperatorCanWithholdIt(): void
	{
		$this->assertSame('history', (new HistoryTool())->getToolset());
	}

	/**
	 * A ceiling, and a low default. priv_change is the one table an old
	 * instance holds tens of millions of rows in.
	 */
	public function testThePagingIsBoundedOnBothSides(): void
	{
		$aSchema = (new HistoryTool())->getInputSchema();

		$this->assertSame(ObjectHistory::MAX_LIMIT, $aSchema['properties']['limit']['maximum']);
		$this->assertSame(ObjectHistory::DEFAULT_LIMIT, $aSchema['properties']['limit']['default']);
		$this->assertLessThan(ObjectHistory::MAX_LIMIT, ObjectHistory::DEFAULT_LIMIT);
		$this->assertSame(['class', 'id'], $aSchema['required']);
	}

	/**
	 * Cheap enough to be unconditional for one object; the search tools ask,
	 * because there the number of these reads is the page size. Asked of the
	 * mode's access, which on the console is the change log's attribution.
	 */
	public function testASingleObjectReadIsAttributedWithoutBeingAsked(): void
	{
		$this->assertTrue(SourceCalls::OfClass(ObjectGet::class)->HasCallTo('Attribution', 'execute'));
		$this->assertTrue(SourceCalls::OfClass(ObjectAccess::class)->HasCall(ObjectHistory::class.'::AttributionFor', 'Attribution'));

		foreach ([ObjectSearchByOQL::class, ObjectSearchByClass::class] as $sTool) {
			$aSchema = (new $sTool())->getInputSchema();
			$this->assertArrayHasKey('audit', $aSchema['properties'], $sTool.' cannot be asked for attribution');
			$this->assertFalse($aSchema['properties']['audit']['default'], $sTool.' attributes every page by default');
		}
	}

	/**
	 * A page too large to attribute is refused rather than served slowly, and
	 * the ceiling has to be below the paging one or it never bites.
	 */
	public function testAnUnattributablePageIsRefused(): void
	{
		$this->assertLessThan(ObjectSearchByOQL::MAX_LIMIT, ObjectHistory::MAX_AUDIT_PAGE);

		foreach ([ObjectSearchByOQL::class, ObjectSearchByClass::class] as $sTool) {
			$this->assertTrue(
				SourceCalls::OfClass($sTool)->HasCallTo('refuseUnattributablePage', 'execute'),
				$sTool.' serves an unbounded number of attribution reads'
			);
		}
	}

	/**
	 * The change log is not an object the object tools serve.
	 *
	 * CMDBChange and CMDBChangeOp are ordinary DBObjects, so every generic
	 * tool would otherwise treat them as ordinary objects - and reach the rows
	 * without the object gate and the attribute gate this surface applies one
	 * layer above them. The console draws the same line: history is a tab on
	 * an object, never a class you search or a form you fill.
	 *
	 * Stated over the toolsets rather than over a list of tools, so that a
	 * tool added to any of them later is covered by this test on the day it is
	 * registered rather than on the day someone remembers.
	 *
	 * Resource templates count as much as tools: a {class} in a URI is a class
	 * argument by another name. The scan once covered tools only, and the
	 * document template served CMDBChangeOpSetAttributeBlob.prevdata - every
	 * replaced file on the instance, by id - beside a tool refusing it.
	 *
	 * @dataProvider objectFacingToolProvider
	 */
	public function testNoObjectToolWillTouchTheChangeLog(string $sName, string $sClass): void
	{
		$this->assertTrue(
			$this->anySourceWithParents($sClass),
			"{$sName} accepts a class without asking whether it is the change log"
		);
	}

	/**
	 * Every registered tool and resource template whose toolset is about
	 * objects, their documents or their relations. The datamodel and server
	 * toolsets describe rather than fetch, and the history toolset is the
	 * surface itself. Fixed resources take no class, so there is nothing for
	 * them to ask.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function objectFacingToolProvider(): array
	{
		MCPRegistry::Clear();
		CoreExtensions::RegisterServiceProvider();

		$aToolsets = ['objects', 'documents', 'relations'];
		$aTools = [];
		foreach (MCPRegistry::GetTools() as $sName => $oTool) {
			// A prompt's tool twin takes no class and returns the prompt's words: it cannot be handed the change log.
			if (in_array($oTool->getToolset(), $aToolsets, true) && !array_key_exists($sName, ResourceToolTwinTest::PROMPT_TWINS)) {
				$aTools[$sName] = [$sName, get_class($oTool)];
			}
		}
		$aTemplates = [];
		foreach (MCPRegistry::GetResourceTemplates() as $sUriTemplate => $oTemplate) {
			if (in_array($oTemplate->getToolset(), $aToolsets, true)) {
				$aTemplates[$sUriTemplate] = [$sUriTemplate, get_class($oTemplate)];
			}
		}
		MCPRegistry::Clear();

		self::assertNotEmpty($aTools, 'no object-facing tool was found; the scan has stopped working');
		self::assertNotEmpty($aTemplates, 'no object-facing resource template was found; the scan has stopped reading them');

		return $aTools + $aTemplates;
	}

	/**
	 * And beneath the doors, the one place every document read goes through,
	 * so that a door added later without the check still refuses.
	 */
	public function testEveryDocumentReadRefusesTheChangeLog(): void
	{
		$this->assertTrue(
			SourceCalls::OfClass(DocumentFetch::class)->HasCall(ChangeLogReservation::class.'::IsReserved', 'Fetch'),
			'DocumentFetch::Fetch() reads a blob without asking whether its class is the change log'
		);
	}

	/** Reserved roots cover their subclasses, which is what a list would not. */
	public function testTheReservationCoversSubclasses(): void
	{
		$this->assertTrue(ChangeLogReservation::IsReserved('CMDBChangeOp'));
		$this->assertTrue(ChangeLogReservation::IsReserved('CMDBChange'));
		$this->assertFalse(ChangeLogReservation::IsReserved('UserRequest'));
		// Case is not what decides it: OQL is parsed before this is asked.
		$this->assertTrue(ChangeLogReservation::IsReserved('cmdbchangeop'));
	}

	/** The source of a class and of every ancestor it inherits a guard from. */
	/**
	 * Does the class, or one it extends, call ChangeLogReservation::IsReserved()?
	 */
	private function anySourceWithParents(string $sClass): bool
	{
		for ($oClass = new ReflectionClass($sClass); $oClass !== false; $oClass = $oClass->getParentClass()) {
			if ($oClass->getFileName() !== false
				&& SourceCalls::OfFile($oClass->getFileName())->HasCall(ChangeLogReservation::class.'::IsReserved')) {
				return true;
			}
		}

		return false;
	}
}
