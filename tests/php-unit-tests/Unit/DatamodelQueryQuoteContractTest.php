<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionSearches;
use Altioo\iTop\Extension\MCP\Service\Write\EditPolicy;
use Altioo\iTop\Extension\MCP\Test\Support\SourceCalls;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, found while fixing R27-HA-1 (doc/adr/0012): the refusal of an external key's value quoted the
 * datamodel's query, `JOIN Team ... WHERE t.id = :this->team_id` with `Team` excluded. What the query names needs a
 * datamodel (ExternalKeyRefusalExclusionTest); what is held here is that the one quote is behind that question, that no
 * second one appears unasked, and which parameters leave a class unsaid.
 */
class DatamodelQueryQuoteContractTest extends TestCase
{
	// tests/php-unit-tests/Unit -> module root
	private const ROOT = __DIR__.'/../../..';

	/**
	 * The sources that read a datamodel's query. One added here quotes it to nobody, or asks
	 * ExclusionSearches::QueryNamesExcluded() before it does, or only decides from it, as ExclusionPolicy does when it
	 * asks whether a key's accepted values follow what is excluded (doc/adr/0012, Amendment 6), and says nothing of it.
	 * AllowedValues is the last kind: it reads the query to refuse a key whose filter names an excluded class or binds an
	 * excluded field, and answers no word of it (doc/adr/0027).
	 */
	private const READERS = ['src/Service/Access/AllowedValues.php', 'src/Service/Rights/ExclusionPolicy.php', 'src/Service/Write/EditPolicy.php'];

	public function testNoOtherSourceReadsADatamodelsQuery(): void
	{
		$aReaders = [];
		$iRoot = strlen((string)realpath(self::ROOT)) + 1;
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator((string)realpath(self::ROOT.'/src'), RecursiveDirectoryIterator::SKIP_DOTS)) as $oFile) {
			$oSource = SourceCalls::OfFile($oFile->getPathname());
			if ($oSource->HasCallTo('GetFilterExpression') || $oSource->HasCallTo('GetValuesDescription')) {
				$aReaders[] = substr($oFile->getPathname(), $iRoot);
			}
		}
		sort($aReaders);

		$this->assertSame(self::READERS, $aReaders);
	}

	public function testAKeyRefusalAsksWhatTheQueryNamesBeforeItQuotesIt(): void
	{
		$oSource = SourceCalls::OfClass(EditPolicy::class);

		$this->assertTrue(
			$oSource->CallsInOrder(['->GetFilterExpression', ExclusionSearches::class.'::QueryNamesExcluded'], 'RefusalsForExternalKeys'),
			'the refusal of a key no longer asks what its query names'
		);
		$sCode = $oSource->Code('RefusalsForExternalKeys');
		$iAsked = strpos($sCode, 'QueryNamesExcluded($sFilter,$sClass)');
		$this->assertIsInt($iAsked, 'the question is not asked about the query and the class being written');
		// The query goes into one answer, past the question, and into the log's line before it.
		$this->assertSame(2, substr_count($sCode, '.$sFilter'));
		$this->assertGreaterThan($iAsked, (int)strrpos($sCode, '.$sFilter'));
		$this->assertStringContainsString('$aRefusals[$sAttCode]=$sRefusal;continue;', $sCode);
	}

	/** Decided by the query, the datamodel and the setting alone: it is given no object to look at. */
	public function testTheQuestionIsGivenNoObject(): void
	{
		$aTypes = array_map(
			static fn (\ReflectionParameter $oParameter): string => (string)$oParameter->getType(),
			(new ReflectionMethod(ExclusionSearches::class, 'QueryNamesExcluded'))->getParameters()
		);

		$this->assertSame(['string', 'string'], $aTypes);
		$this->assertFalse(SourceCalls::OfClass(ExclusionSearches::class)->HasCallTo('Get', 'QueryNamesExcluded'));
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function queries(): array
	{
		return [
			'no parameter'                  => ['SELECT Person', false],
			'one attribute of this'         => ['SELECT Person WHERE org_id = :this->org_id', false],
			'two of them'                   => ['SELECT Contact WHERE org_id IN (:this->customer_id, :this->provider_id)', false],
			'inside a function'             => ['SELECT ServiceSubcategory WHERE ISNULL(:this->request_type)', false],
			'the key of this'               => ['SELECT Change WHERE id != :this->id', false],
			'the current contact'           => ['SELECT Person WHERE id = :current_contact_id', true],
			'an attribute of somebody else' => ['SELECT Person WHERE org_id = :current_contact->org_id', true],
			'a chain'                       => ['SELECT Person WHERE org_id = :this->caller_id->org_id', true],
			'this itself'                   => ['SELECT Person WHERE id = :this', true],
			'one of each'                   => ['SELECT Person WHERE org_id = :this->org_id AND id != :current_contact_id', true],
		];
	}

	/**
	 * @dataProvider queries
	 */
	public function testAParameterThatIsNotAnAttributeOfThisLeavesAClassUnsaid(string $sOql, bool $bUnsaid): void
	{
		$oMethod = new ReflectionMethod(ExclusionSearches::class, 'readsAnUnsaidClass');
		$oMethod->setAccessible(true);

		$this->assertSame($bUnsaid, $oMethod->invoke(null, $sOql));
	}
}
