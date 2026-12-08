<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Controller\Gate;

use Altioo\iTop\Extension\MCP\Exception\MCPAuthException;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\MCPHttp;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use ExecutionKPI;

/**
 * The request brought a credential of its own.
 *
 * It first promotes an Authorization bearer to the header authent-token reads,
 * and the check reads the headers that promotion writes, so it cannot run
 * before it: a bearer that has not been promoted yet is still only an
 * Authorization header, and the two must agree on what counts.
 *
 * @internal
 * @since 2.0.0
 */
final class CredentialPresentedGate implements iGate
{
	/**
	 * Refuses a request that brought no credential of its own.
	 *
	 * This is the guard that lets ResetSession() be conditional, and both
	 * halves of it matter.
	 *
	 * The reset destroys whatever iTop session the browser is holding. It is
	 * unauthenticated, so without this an <img src> on any website is a logout
	 * for every console user who loads that page - a side effect no MCP client
	 * ever asked for, on a request that was never going to be served.
	 *
	 * Skipping the reset alone would be worse than leaving it: a credential-less
	 * request would then reach DoLogin() with the browser's iTop cookie intact
	 * and be authenticated by it, which is the whole endpoint reachable on
	 * ambient authority. So the answer is not to reset later but to refuse
	 * earlier - the outcome for such a request is the 401 it already got, minus
	 * the collateral damage.
	 *
	 * What counts as a credential is anything the caller or the webserver put
	 * there deliberately - see MCPHttp::CarriesACredential(). A cookie is not
	 * one: the browser attaches it without being asked, which is precisely what
	 * makes it useless as evidence that this request was meant.
	 *
	 * @throws MCPAuthException
	 */
	#[\Override]
	public function Check(ExecutionKPI $oKPI): bool
	{
		MCPHttp::PromoteBearerToAuthToken();

		// A token no token login can read is refused here, in the words of one iTop did not know, so that the
		// warning authent-token raises on it never runs (review 2026-11-27, R27-RT-1). Neither value is logged.
		if (MCPHttp::CarriesAnUnreadableToken()) {
			ErrorReport::Log('Refused an MCP request whose token is not in a form authent-token can read, before the login.');

			throw new MCPAuthException(
				'The token was not accepted: it is not in the form this instance issues. Refresh it, or connect again.',
				MCPResult::UNAUTHORIZED,
				'invalid_token'
			);
		}

		if (MCPHttp::CarriesACredential()) {
			return true;
		}

		// A token in the URL is not a credential here, and saying "none was sent" to a caller that did send one
		// sends it looking for a lost header (review 2026-11-23, C11). The token itself is not echoed.
		if (MCPHttp::CarriesATokenAsAParameter()) {
			throw new MCPAuthException(
				'No credential was sent in a header. A token passed as the auth_token request parameter is not accepted: '
				.'a URL is written to access logs. Send it in the Authorization header (Bearer) or the Auth-Token header.',
				MCPResult::UNAUTHORIZED
			);
		}

		throw new MCPAuthException(
			'No credential was sent. The MCP endpoint needs one on every request: a bearer token in the '
			.'Authorization header, an Auth-Token header, or a login. A browser session does not count.',
			MCPResult::UNAUTHORIZED
		);

		return true;
	}
}
