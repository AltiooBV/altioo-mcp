<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Integration;

use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectCount;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectHistory;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByClass;
use Altioo\iTop\Extension\MCP\Core\Tools\ObjectSearchByOQL;
use Altioo\iTop\Extension\MCP\Service\Read\ObjectSerializer;
use Altioo\iTop\Extension\MCP\Service\Write\WriteOutcome;
use Altioo\iTop\Extension\MCP\Service\Write\WritePlan;
use Altioo\iTop\Extension\MCP\Test\Support\ItopDataTestCaseAlias;
use Altioo\iTop\Extension\MCP\Test\Support\StandInCustomFieldsHandler;
use AttributeCustomFields;
use Mcp\Server\Exception\ToolCallException;
use MetaModel;
use ReflectionProperty;

require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-12-08: a custom-fields attribute was served whole, hidden fields included (doc/adr/0029).
 *
 * iTop Community declares no class with such an attribute; Combodo's request templates (iTop Professional, not available
 * here) keep `UserRequest.service_details` in one, and its JSON holds every field, including those hidden from the portal
 * user. So a stand-in handler built from iTop's own CustomFieldsHandler and Form classes, and the attribute on `Organization`
 * for the length of each test, stand for it. What these tests hold is that only what the handler's form shows is served,
 * on every route that returns a value, and that a form that cannot be built serves nothing.
 *
 * What they do not cover: a real handler, and a route of `UserRequest`. A CI that installs a datamodel declaring the
 * attribute could run the same assertions on it (doc/adr/0029, "Not covered").
 *
 * @group integration
 */
class CustomFieldsServedTest extends ItopDataTestCaseAlias
{
	private const CLASS_NAME = 'Organization';
	private const ATT = 'service_details';

	/** @var array<string, mixed>|null */
	private ?array $aDefsBefore = null;
	/** @var array<string, mixed>|null */
	private ?array $aOriginsBefore = null;

	private int $iOrg = 0;

	protected function setUp(): void
	{
		parent::setUp();
		// A persisted organisation first: its history is read from the database.
		$this->iOrg = (int)$this->CreateOrganization('CustomFields '.bin2hex(random_bytes(4)))->GetKey();

		$oDefs = new ReflectionProperty(MetaModel::class, 'm_aAttribDefs');
		$oOrigins = new ReflectionProperty(MetaModel::class, 'm_aAttribOrigins');
		$this->aDefsBefore = $oDefs->getValue();
		$this->aOriginsBefore = $oOrigins->getValue();

		$aDefs = $this->aDefsBefore;
		$aDefs[self::CLASS_NAME][self::ATT] = new AttributeCustomFields(self::ATT, [
			'handler_class'   => StandInCustomFieldsHandler::class,
			'allowed_values'  => null,
			'sql'             => self::ATT,
			'default_value'   => '',
			'is_null_allowed' => true,
			'depends_on'      => [],
		]);
		$aOrigins = $this->aOriginsBefore;
		$aOrigins[self::CLASS_NAME][self::ATT] = self::CLASS_NAME;
		$oDefs->setValue(null, $aDefs);
		$oOrigins->setValue(null, $aOrigins);
	}

	protected function tearDown(): void
	{
		(new ReflectionProperty(MetaModel::class, 'm_aAttribDefs'))->setValue(null, $this->aDefsBefore);
		(new ReflectionProperty(MetaModel::class, 'm_aAttribOrigins'))->setValue(null, $this->aOriginsBefore);
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $aValues
	 */
	private function organisation(array $aValues): \DBObject
	{
		$oOrg = MetaModel::NewObject(self::CLASS_NAME);
		$oOrg->Set('name', 'CustomFields new '.bin2hex(random_bytes(3)));
		$oOrg->Set(self::ATT, $aValues);

		return $oOrg;
	}

	/** @return array<string, mixed> Every value the stand-in handler keeps: three of them must never leave. */
	private static function values(): array
	{
		return [
			'shown'         => 'SEEN-shown',
			'hidden_flag'   => 'SECRET-flag',
			'hidden_type'   => 'SECRET-type',
			'group_shown'   => 'SEEN-group',
			'group_hidden'  => 'SECRET-group',
			'secret'        => 'SECRET-password',
		];
	}

	private function assertNothingSecret(mixed $mServed, string $sWhere): void
	{
		$sJson = (string)json_encode($mServed);
		$this->assertStringNotContainsString('SECRET', $sJson, "{$sWhere} served a value the form hides");
	}

	public function testTheControlTheHandlersOwnJsonGivesEveryValue(): void
	{
		// What the module used to serve: the handler's own JSON, hidden fields and all. This test proves the others are not vacuous.
		$oAttDef = MetaModel::GetAttributeDef(self::CLASS_NAME, self::ATT);
		$sJson = (string)json_encode($oAttDef->GetForJSON($this->organisation(self::values())->Get(self::ATT)));
		$this->assertStringContainsString('SECRET-flag', $sJson);
		$this->assertStringContainsString('SECRET-group', $sJson);
	}

	public function testAReadServesOnlyWhatTheFormShows(): void
	{
		$aObject = ObjectSerializer::Serialize($this->organisation(self::values()), self::CLASS_NAME, [self::ATT]);

		$this->assertSame([
			'fields' => [
				['code' => 'shown', 'label' => 'Shown', 'value' => 'SEEN-shown'],
				['code' => 'group', 'label' => 'Group', 'fields' => [
					['code' => 'group_shown', 'label' => 'Group shown', 'value' => 'SEEN-group'],
				]],
				['code' => 'secret', 'label' => 'Secret', 'value' => ObjectSerializer::MASK],
			],
		], $aObject[self::ATT]);
		$this->assertNothingSecret($aObject, 'a read');
	}

	public function testAReadOfEveryAttributeServesTheSame(): void
	{
		$aObject = ObjectSerializer::Serialize($this->organisation(self::values()), self::CLASS_NAME);

		$this->assertArrayHasKey(self::ATT, $aObject);
		$this->assertNothingSecret($aObject[self::ATT], 'a read of every attribute');
	}

	public function testAFormThatCannotBeBuiltServesNothing(): void
	{
		$aObject = ObjectSerializer::Serialize($this->organisation(self::values() + ['throw' => 1]), self::CLASS_NAME, [self::ATT]);

		$this->assertNull($aObject[self::ATT]);
		$this->assertSame([self::ATT], $aObject['_unreadable_attributes']);
		$this->assertNothingSecret($aObject, 'a form that throws');
	}

	public function testAWritesAnswerIsFilteredToo(): void
	{
		$oOrg = $this->organisation(self::values());

		$aChanges = WriteOutcome::Changes($oOrg, self::CLASS_NAME);
		$this->assertArrayHasKey(self::ATT, $aChanges, 'the change is reported');
		$this->assertNothingSecret($aChanges[self::ATT], 'the changes of a write');

		$aRequested = WritePlan::Requested($oOrg, self::CLASS_NAME, [self::ATT]);
		$this->assertArrayHasKey(self::ATT, $aRequested);
		$this->assertNothingSecret($aRequested[self::ATT]['shown'], 'what a write says it was asked');
		$this->assertStringContainsString('SEEN-shown', (string)json_encode($aRequested[self::ATT]['shown']), 'the control: what the form shows is served');

		$oOrg->Set(self::ATT, ['shown' => 'SEEN-other'] + self::values());
		$aOverridden = WritePlan::Overridden($oOrg, self::CLASS_NAME, $aRequested);
		$this->assertNothingSecret($aOverridden, 'the overridden values of a write');
	}

	public function testAFailingFormIsNotSpokenOfInAWritesAnswer(): void
	{
		$oOrg = $this->organisation(self::values() + ['throw' => 1]);

		$this->assertNothingSecret(WriteOutcome::Changes($oOrg, self::CLASS_NAME), 'the changes of a write');
		$this->assertNothingSecret(WritePlan::Requested($oOrg, self::CLASS_NAME, [self::ATT]), 'what a write says it was asked');
	}

	public function testTheHistoryNeverServesAValueOfIt(): void
	{
		$oChange = MetaModel::NewObject('CMDBChange');
		$oChange->Set('date', date('Y-m-d H:i:s'));
		$oChange->Set('userinfo', 'CustomFields test');
		$iChange = (int)$oChange->DBInsert();

		// As iTop itself records one (the old values, whole, in prevdata) and as a handler's own change operation might (old and new).
		$oOwn = MetaModel::NewObject('CMDBChangeOpSetAttributeCustomFields');
		$oOwn->Set('change', $iChange);
		$oOwn->Set('objclass', self::CLASS_NAME);
		$oOwn->Set('objkey', $this->iOrg);
		$oOwn->Set('attcode', self::ATT);
		$oOwn->Set('prevdata', (string)json_encode(self::values()));
		$oOwn->DBInsert();

		$oScalar = MetaModel::NewObject('CMDBChangeOpSetAttributeScalar');
		$oScalar->Set('change', $iChange);
		$oScalar->Set('objclass', self::CLASS_NAME);
		$oScalar->Set('objkey', $this->iOrg);
		$oScalar->Set('attcode', self::ATT);
		$oScalar->Set('oldvalue', 'SECRET-old');
		$oScalar->Set('newvalue', 'SECRET-new');
		$oScalar->DBInsert();

		$aHistory = ToolOutput::Decode(ObjectHistory::execute(self::CLASS_NAME, $this->iOrg));
		$aRows = array_values(array_filter($aHistory['entries'], static fn (array $a): bool => $a['attribute'] === self::ATT));

		$this->assertCount(2, $aRows, 'the change itself is still said: which attribute, when and by whom');
		foreach ($aRows as $aRow) {
			$this->assertNull($aRow['from']);
			$this->assertNull($aRow['to']);
		}
		$this->assertNothingSecret($aHistory, 'the history');
	}

	public function testItCannotBeFilteredSortedOrGroupedOnAndIsUnknownLikeAnyOtherName(): void
	{
		$sUnknown = self::ATT.'zz';
		$aRoutes = [
			'search, filter' => fn (string $a) => ObjectSearchByClass::execute(self::CLASS_NAME, [$a => 'x']),
			'search, order'  => fn (string $a) => ObjectSearchByClass::execute(self::CLASS_NAME, [], 50, 0, $a),
			'oql, where'     => fn (string $a) => ObjectSearchByOQL::execute('SELECT '.self::CLASS_NAME." WHERE {$a} = 'x'"),
			'oql, order'     => fn (string $a) => ObjectSearchByOQL::execute('SELECT '.self::CLASS_NAME, 50, 0, $a),
			'count, filter'  => fn (string $a) => ObjectCount::execute(self::CLASS_NAME, [$a => 'x']),
			'count, oql'     => fn (string $a) => ObjectCount::execute('', [], 'SELECT '.self::CLASS_NAME." WHERE {$a} = 'x'"),
		];
		foreach ($aRoutes as $sRoute => $fRoute) {
			$sAbsent = str_replace($sUnknown, '#', $this->outcome($fRoute, $sUnknown));
			$sSeen = $this->outcome($fRoute, self::ATT);
			$this->assertStringStartsWith('refused', $sSeen, "{$sRoute}: the custom-fields attribute was usable");
			$this->assertSame($sAbsent, $sSeen, "{$sRoute}: the attribute was told apart from a name the datamodel does not have");
		}
	}

	private function outcome(callable $fCall, string $sName): string
	{
		try {
			$fCall($sName);
			$sOut = 'ok';
		} catch (ToolCallException $e) {
			$sOut = 'refused '.$e->getMessage();
		}

		return str_replace($sName, '#', $sOut);
	}
}
