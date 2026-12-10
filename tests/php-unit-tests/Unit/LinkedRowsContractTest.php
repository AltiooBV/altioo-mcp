<?php
/**
 * @copyright Copyright (C) 2026 Altioo
 * @license   https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Core\Tools\ObjectApplyStimulus;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectUpdate;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalAccess;
use Altioo\iTop\Extension\MCP\Service\Portal\PortalPolicy;
use Altioo\iTop\Extension\MCP\Service\Read\LinkedRows;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Read\StoredValue;
use Altioo\iTop\Extension\MCP\Service\Read\ValueCeilings;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Server\RequestScope;
use Altioo\iTop\Extension\MCP\Service\Write\ChildRows;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\RowValues;
use Altioo\iTop\Extension\MCP\Service\Write\UnservedColumns;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../bootstrap.php';

/**
 * The rows of a link set in portal mode are the portal's rows (RT-9), and a write
 * of one keeps the rows the portal hides (RT-10).
 *
 * The values need a portal and a datamodel, and are held by the integration suite
 * (`PortalLinkRowsTest`). This is ADR 0014's half: the two checks live in shared
 * code - one place every route that serialises a link set passes through, one
 * place every value a caller sends is converted - so each is taught to the
 * contract tests by name, and its body is pinned here.
 */
class LinkedRowsContractTest extends TestCase
{
	protected function tearDown(): void
	{
		LinkedRows::Forget();
		PortalMode::Forget();
	}

	/**
	 * Every route that reports a link set - a read, a portal list, a write's `applied`
	 * and `changes`, a dry run - goes through ObjectSerializer::Value(), so that is
	 * where the portal is asked, and it is asked before the datamodel's own rendering.
	 */
	public function testEveryLinkSetIsServedThroughTheOnePlaceThatAsksThePortal(): void
	{
		$oValue = SourceCalls::OfClass(ObjectSerializer::class);
		$this->assertTrue($oValue->HasCall(LinkedRows::class.'::Of', 'Value'), 'ObjectSerializer::Value() no longer asks which rows of a link set are shown');
		$this->assertTrue(
			$oValue->CallsInOrder([LinkedRows::class.'::Of', StoredValue::class.'::OfLinkSet'], 'Value'),
			'the portal is asked before the datamodel renders the set'
		);
		// The rows come from the access, whatever the ceiling: output_fields never decides which rows may be read.
		$this->assertStringContainsString('$bClip?ValueCeilings::MAX_LINKS:null', $oValue->Code('Value'));
	}

	/**
	 * StoredValue::OfLinkSet() renders every row with every scalar attribute, as
	 * AttributeLinkedSet::GetForJSON() does. It is called where the portal has been asked first and
	 * nowhere else: a second path that renders a set is a route the portal's rows do not govern.
	 * GetForJSON() is called in StoredValue::Of() alone, which converts one value and refuses a set;
	 * the row builders of PortalAccess reach it on one attribute of a row, never on a set.
	 */
	public function testNothingRendersALinkSetButTheSerializer(): void
	{
		$aAllowed = [
			'->GetForJSON'                          => ['Service/Read/StoredValue.php' => ['Of']],
			StoredValue::class.'::OfLinkSet'        => ['Service/Read/ObjectSerializer.php' => ['Value']],
		];

		$sOf = SourceCalls::OfClass(StoredValue::class)->Code('Of');
		$this->assertStringContainsString('if($oAttDefinstanceofAttributeLinkedSet){thrownew', $sOf, 'StoredValue::Of() renders a link set instead of refusing it');
		$this->assertLessThan(strpos($sOf, '->GetForJSON'), strpos($sOf, 'instanceofAttributeLinkedSet'), 'a set reaches GetForJSON() before Of() refuses it');

		$sSrc = dirname(__DIR__, 3).'/src';
		$aFound = [];
		$oIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sSrc, \FilesystemIterator::SKIP_DOTS));
		foreach ($oIterator as $oFile) {
			if ($oFile->getExtension() !== 'php') {
				continue;
			}
			$sRelative = substr($oFile->getPathname(), strlen($sSrc) + 1);
			$oSource = SourceCalls::OfFile($oFile->getPathname());
			foreach ($oSource->MethodNames() as $sMethod) {
				foreach (array_keys($aAllowed) as $sCall) {
					if ($oSource->HasCall($sCall, $sMethod)) {
						$aFound[$sCall][$sRelative][] = $sMethod;
					}
				}
			}
		}

		// The directory is walked in whatever order the filesystem returns it, which differs between
		// machines (it did on GitHub's runners), so both sides are compared sorted.
		foreach ([&$aAllowed, &$aFound] as &$aSide) {
			ksort($aSide);
			foreach ($aSide as &$aFiles) {
				ksort($aFiles);
			}
			unset($aFiles);
		}
		unset($aSide);
		$this->assertSame($aAllowed, $aFound, 'a link set is rendered somewhere new: rows rendered there are not the portal\'s rows');
	}

	/**
	 * A row is the linked object, so each of its columns is asked what a read of that object asks (doc/adr/0004,
	 * Amendment 3; R33-1), before its value is read. Its class is served whatever the form says: the exclusions and the
	 * masking that follow are asked of it.
	 */
	public function testEachColumnOfARowIsAskedAsOnAReadOfTheLinkedObject(): void
	{
		$oSource = SourceCalls::OfClass(StoredValue::class);
		$this->assertTrue($oSource->HasCall(ObjectSerializer::class.'::MayReadAttribute', 'OfLinkSet'), 'a row serves what the linked object\'s form hides');
		$sCode = $oSource->Code('OfLinkSet');
		$this->assertStringContainsString("if(\$sCode!=='finalclass'&&!ObjectSerializer::MayReadAttribute(\$oLink,\$sLinkClass,\$sCode,\$oInstanceSet)){continue;}", $sCode);
		$this->assertLessThan(strpos($sCode, '$oLink->Get('), strpos($sCode, 'MayReadAttribute'), 'asked before the value is read');
	}

	/** A 1-n list that would replace a child by a copy is refused before the rights on what it adds and removes are asked (doc/adr/0004, Amendment 4). */
	public function testAListIsAskedWhetherItReplacesAChild(): void
	{
		$oPolicy = SourceCalls::OfClass(EditPolicy::class);
		$this->assertTrue($oPolicy->CallsInOrder(['->GetDifferences', ChildRows::class.'::RefusalToReplace', 'UserRights::IsActionAllowed'], 'RefusalForLinkSet'));
		$this->assertTrue(SourceCalls::OfClass(WriteValues::class)->HasCall(ChildRows::class.'::HintForRefusedRows', 'Validated'));
	}

	/** A value in a row meets the rules of WriteValues::Validated(), and a rule added there is added to the rows (doc/adr/0004, Amendment 7). */
	public function testTheValuesInARowMeetTheRulesOfAWrite(): void
	{
		$oValidator = SourceCalls::OfClass(WriteValues::class);
		$this->assertTrue($oValidator->CallsInOrder([RowValues::class.'::RefusalForSent', RowValues::class.'::WithLinksTakenBack', EditPolicy::class.'::RefusalForLinkSet'], 'Validated'));
		$this->assertTrue(SourceCalls::OfClass(EditPolicy::class)->CallsInOrder(['->GetDifferences', RowValues::class.'::RefusalForChanged'], 'RefusalForLinkSet'));

		preg_match_all('/(\w+Policy)::RefusalFor\(/', $oValidator->Code('Validated'), $aAsked);
		$this->assertContains('FormulaPolicy', $aAsked[1], 'the premise');
		$sRows = SourceCalls::OfClass(RowValues::class)->Code();
		// ExternalKeyPolicy walks the rows itself.
		foreach (array_diff(array_unique($aAsked[1]), ['ExternalKeyPolicy']) as $sPolicy) {
			$this->assertStringContainsString($sPolicy.'::RefusalFor(', $sRows, "{$sPolicy} is asked of an attribute and not of the same attribute in a list's row");
		}
	}

	/** What a read left out of a row is kept when the set is written back, before what the write changes is judged. */
	public function testAWriteKeepsTheColumnsAReadLeavesOut(): void
	{
		$this->assertTrue(SourceCalls::OfClass(WriteValues::class)->CallsInOrder([UnservedColumns::class.'::Keep', EditPolicy::class.'::RefusalForLinkSet'], 'Validated'));
		$oSource = SourceCalls::OfClass(UnservedColumns::class);
		foreach ([ExclusionPolicy::class.'::ExcludesAttribute', ObjectSerializer::class.'::MayReadAttribute'] as $sCall) {
			$this->assertTrue($oSource->HasCall($sCall, 'unservedOn'), $sCall);
		}
	}

	public function testThePortalWithNothingToAskServesNoRow(): void
	{
		$oSource = SourceCalls::OfClass(LinkedRows::class);
		$this->assertTrue($oSource->HasCall(PortalMode::class.'::Current', 'Of'));
		$this->assertStringContainsString('if(PortalMode::Current()===null){returnnull;}', $oSource->Code('Of'));
		$this->assertStringContainsString('if(self::$fRows===null){return[[],0];}', $oSource->Code('Of'), 'portal mode with nobody to ask must serve no row, never every row');
	}

	public function testPortalModeIsGivenItsAnswerWhenEnteredAndLosesItWhenClosed(): void
	{
		$this->assertTrue(SourceCalls::OfClass(RequestScope::class)->HasCall(LinkedRows::class.'::Remember', 'EnterPortal'));
		$this->assertTrue(SourceCalls::OfClass(RequestScope::class)->HasCall(LinkedRows::class.'::Forget', 'Close'));
		$this->assertTrue(
			SourceCalls::OfClass(RequestScope::class)->HasCall(ObjectAccess::class.'::Current', 'EnterPortal'),
			'the rows are asked of the access of the request, which is built when asked'
		);
	}

	/**
	 * What decides a row, in the portal's access: the scope on the remote object (one query
	 * for many), the console's questions on it, the operator's exclusions, the form of the
	 * remote class, the portal's own list for the columns, and never a blob.
	 */
	public function testThePortalsRowsAreTheRemoteObjectsTheScopeHoldsWithTheColumnsThePortalLists(): void
	{
		$oAccess = SourceCalls::OfClass(PortalAccess::class);

		$this->assertTrue($oAccess->HasCallTo('ReadableObjects', 'linksOf'), 'a row is shown only when the portal\'s scope holds its remote object');
		$this->assertTrue($oAccess->HasCallTo('consoleReads', 'linksOf'));
		$this->assertTrue($oAccess->HasCall('UserRights::IsActionAllowed', 'consoleReads'));
		$this->assertTrue($oAccess->HasCall(ExclusionPolicy::class.'::ExcludesClass', 'consoleReads'));

		// The columns are chosen in one place for the row that is read and for the write that keeps the others (R35-3).
		foreach (['direct', 'indirect'] as $sKind) {
			$this->assertTrue($oAccess->HasCallTo($sKind.'Columns', $sKind.'Row'));
			$this->assertTrue($oAccess->HasCallTo($sKind.'Columns', 'ServedRowColumns'));
		}
		$this->assertTrue($oAccess->HasCallTo('ListColumns', 'directColumns'), 'a 1-n row carries the portal\'s list of the class, not every attribute');
		$this->assertTrue($oAccess->HasCallTo('ShownOf', 'directColumns'), 'and within the view form of the object');
		$this->assertTrue($oAccess->HasCallTo('ListColumns', 'indirectColumns'));
		$this->assertTrue($oAccess->HasCall(ExclusionPolicy::class.'::ExcludesAttribute', 'indirectRow'));

		$sColumn = $oAccess->Code('addColumn');
		$this->assertStringContainsString('instanceof\AttributeBlob', $sColumn, 'a blob is never inlined in a row');
		$this->assertTrue($oAccess->HasCall(ObjectSerializer::class.'::MayReadAttribute', 'addColumn'));
		$this->assertTrue($oAccess->HasCall(ObjectSerializer::class.'::IsSensitive', 'addColumn'));
		$this->assertTrue($oAccess->HasCall(ExclusionPolicy::class.'::ExcludesAttribute', 'addColumn'));

		// A row hidden is not in the total either: the count is of what is shown.
		$this->assertStringContainsString('if(!$aLink[\'shown\']){continue;}', $oAccess->Code('LinkedRows'));
	}

	public function testThePolicyAnswersForManyObjectsThroughItsOwnScopes(): void
	{
		$oPolicy = SourceCalls::OfClass(PortalPolicy::class);
		$this->assertTrue($oPolicy->HasCallTo('ReadSet', 'ReadableObjects'));
		// A child class can carry a narrower scope than its parent, as Readable() asks.
		$this->assertTrue($oPolicy->CallsInSequence(['->ReadSet', 'get_class', '->ReadSet'], 'ReadableObjects'));
	}

	/**
	 * A write replaces the rows the caller was shown: the rows the mode hides are
	 * added to the list they sent before it is compared with the current one, and
	 * before the values are Set(), so that no later check reads them as removed.
	 */
	public function testAWriteKeepsTheRowsTheCallerWasNeverShown(): void
	{
		$oValues = SourceCalls::OfClass(WriteValues::class);
		$this->assertTrue($oValues->HasCall('->KeepHiddenLinks', 'Validated'));
		$this->assertTrue(
			$oValues->CallsInOrder(['->KeepHiddenLinks', EditPolicy::class.'::RefusalForLinkSet'], 'Validated'),
			'the hidden rows are kept before the set is judged: judged without them, they read as removed'
		);

		$oAccess = SourceCalls::OfClass(PortalAccess::class);
		$this->assertTrue($oAccess->HasCallTo('linksOf', 'KeepHiddenLinks'));
		$this->assertTrue($oAccess->HasCall('->AddObject', 'KeepHiddenLinks'));
		$this->assertStringContainsString('if(!$aLink[\'shown\']&&!$aLink[\'link\']->IsNew())', $oAccess->Code('KeepHiddenLinks'));

		// The console leaves out the children whose form hides that they are in the set, and keeps those (doc/adr/0004, Amendment 5).
		$oBase = SourceCalls::OfClass(ObjectAccess::class);
		$this->assertStringContainsString('if(!StoredValue::IsListed($oAttDef,$oLink)){$oNewSet->AddObject($oLink);}', $oBase->Code('KeepHiddenLinks'));
		$this->assertTrue(SourceCalls::OfClass(StoredValue::class)->HasCall(StoredValue::class.'::IsListed', 'OfLinkSet'));
		$this->assertTrue($oAccess->HasCall(StoredValue::class.'::IsListed', 'linksOf'));
		$this->assertSame('returnnull;', $oBase->Code('LinkedRows'));
	}

	/** A row the set already held is not the caller's choice; one they added is held to what they could reach. */
	public function testARowTheSetAlreadyHeldIsNotRefusedAsOneTheCallerReached(): void
	{
		$sCode = SourceCalls::OfClass(PortalAccess::class)->Code('outOfReach');

		$this->assertStringContainsString('GetOriginalSet()', $sCode);
		$this->assertStringContainsString('!$oLink->IsNew()&&isset($aStored[(int)$oLink->GetKey()])', $sCode);
		$this->assertStringContainsString('$this->oPolicy->Readable(', $sCode, 'a row the caller added is still refused when the portal does not show it');
	}

	public function testTheWriteToolsSayWhatBecameOfTheRowsTheCallerCannotSee(): void
	{
		foreach ([ObjectUpdate::class, ObjectApplyStimulus::class] as $sTool) {
			$this->assertTrue(SourceCalls::OfClass($sTool)->HasCall(WriteOutcome::class.'::LinksKept', 'execute'), $sTool);
		}
		$this->assertTrue(SourceCalls::OfClass(WriteOutcome::class)->HasCall(PortalMode::class.'::Current', 'LinksKept'));
	}

	public function testALinkSetCutByTheCeilingCountsWhatThePortalShowsAndNothingMore(): void
	{
		$aRows = array_fill(0, ValueCeilings::MAX_LINKS, ['id' => 1]);

		$this->assertSame($aRows, ValueCeilings::firstLinks($aRows), 'a set that fits is served whole');
		$this->assertSame($aRows, ValueCeilings::firstLinks($aRows, ValueCeilings::MAX_LINKS), 'and so when the total says it fits');

		$aCut = ValueCeilings::firstLinks($aRows, ValueCeilings::MAX_LINKS + 30);
		$this->assertSame($aRows, $aCut['links']);
		$this->assertSame(ValueCeilings::MAX_LINKS + 30, $aCut['links_total']);
		$this->assertSame(30, $aCut['links_omitted']);

		$aMore = array_fill(0, ValueCeilings::MAX_LINKS + 5, ['id' => 1]);
		$aCut = ValueCeilings::firstLinks($aMore);
		$this->assertCount(ValueCeilings::MAX_LINKS, $aCut['links']);
		$this->assertSame(ValueCeilings::MAX_LINKS + 5, $aCut['links_total']);
	}
}
