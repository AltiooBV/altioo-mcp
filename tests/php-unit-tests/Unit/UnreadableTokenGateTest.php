<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Unit;

use Altioo\iTop\Extension\MCP\Controller\Gate\CredentialPresentedGate;
use Altioo\iTop\Extension\MCP\Exception\MCPAuthException;
use Altioo\iTop\Extension\MCP\Helper\MCPHttp;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use PHPUnit\Framework\TestCase;

// iTop's own runner bootstraps with unittestautoload.php, which cannot
// autoload this module's test Support classes; this fills that gap and is a
// no-op when phpunit.xml.dist already loaded it.
require_once __DIR__.'/../bootstrap.php';

/**
 * Review 2026-11-27, R27-RT-1: a bearer that is no token at all reached authent-token's hex2bin(), whose warning was the
 * answer (a 200 in HTML naming iTop's install path, and a session cookie) wherever display_errors is on, and a line in the
 * PHP log per request where it is off. The credential gate refuses it first, as it refuses a request with none.
 */
class UnreadableTokenGateTest extends TestCase
{
	/** @var array<string, mixed> */
	private array $aServerBackup = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->aServerBackup = $_SERVER;
		unset($_SERVER['HTTP_AUTH_TOKEN'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
		if (!class_exists('ExecutionKPI', false)) {
			eval('class ExecutionKPI {}');
		}
	}

	protected function tearDown(): void
	{
		MCPHttp::ForgetAuthToken();
		$_SERVER = $this->aServerBackup;
		parent::tearDown();
	}

	public function testABearerNoTokenLoginCanReadIsAnsweredTheUnknownTokenRefusal(): void
	{
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer nope';

		try {
			(new CredentialPresentedGate())->Check(new \ExecutionKPI());
			$this->fail('a bearer that is not a token was let through to the login');
		} catch (MCPAuthException $e) {
			$this->assertSame(MCPResult::UNAUTHORIZED, $e->getCode());
			$this->assertStringContainsString('The token was not accepted', $e->getMessage());
			$this->assertStringNotContainsString('nope', $e->getMessage(), 'the value is not repeated');
		}
	}

	public function testTheSameInAnAuthTokenHeader(): void
	{
		$_SERVER['HTTP_AUTH_TOKEN'] = 'not-a-token';

		$this->expectException(MCPAuthException::class);
		(new CredentialPresentedGate())->Check(new \ExecutionKPI());
	}

	public function testATokenOfTheRightFormIsLetThrough(): void
	{
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.base64_encode(str_repeat('k', 88));

		$this->assertTrue((new CredentialPresentedGate())->Check(new \ExecutionKPI()));
	}

	public function testNothingIsAskedOfARequestThatBroughtNone(): void
	{
		try {
			(new CredentialPresentedGate())->Check(new \ExecutionKPI());
			$this->fail('a request with no credential was let through');
		} catch (MCPAuthException $e) {
			$this->assertStringContainsString('No credential was sent', $e->getMessage());
		}
	}
}
