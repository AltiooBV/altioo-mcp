<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Helper;

/**
 * Header adaptation between MCP clients and iTop's login stack.
 *
 * Carries no iTop dependency on purpose: it runs before DoLogin() and is
 * exercised by a unit test that never boots the application.
 *
 * @internal
 * @since 1.0.0
 */
final class MCPHttp
{
	/**
	 * Where authent-token reads its credential from - header "Auth-Token",
	 * see TokenLoginExtension::OnModeDetection().
	 */
	private const AUTH_TOKEN_KEY = 'HTTP_AUTH_TOKEN';

	/**
	 * Where authent-token looks when that header is absent: a request
	 * parameter, read through utils::ReadParam() - so $_REQUEST, which is the
	 * query string and the form body.
	 */
	private const AUTH_TOKEN_PARAMETER = 'auth_token';

	/**
	 * The REDIRECT_ prefixed twin is what survives when the header reaches PHP
	 * through a mod_rewrite pass instead of directly.
	 */
	private const AUTHORIZATION_KEYS = ['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'];

	/**
	 * Where something other than a header says who the caller is: Basic once
	 * the SAPI has decoded it, and the identity an authenticating webserver or
	 * proxy decided on. Both are written by the server, never by the request.
	 */
	private const SERVER_IDENTITY_KEYS = ['PHP_AUTH_USER', 'REMOTE_USER', 'REDIRECT_REMOTE_USER'];

	private const BEARER_PREFIX = 'Bearer ';

	/**
	 * The shortest a token authent-token issued can be once decoded: what it hides is `<id>:<class>:<8 random bytes>`, at
	 * least 20 bytes, and no cipher it can be configured with returns less than it was given, so 16 (one block) is a floor
	 * a real token is far above (iTop 3.2.3-3 on Sodium: 88 bytes) and a word is far below.
	 */
	private const TOKEN_MIN_BYTES = 16;

	/** The longest, in characters: a real one is a hundred and some, and this is where a bearer stops being one. */
	private const TOKEN_MAX_CHARACTERS = 1024;

	/**
	 * The one media type a JSON-RPC POST may carry.
	 *
	 * Not a formality: the three types a browser can send from a form or from
	 * fetch() without a preflight - text/plain, application/x-www-form-urlencoded
	 * and multipart/form-data - are exactly the ones this excludes. Requiring
	 * application/json makes every cross-origin call preflighted, and a
	 * preflight this endpoint does not answer is a call the browser never makes.
	 */
	public const JSON_MEDIA_TYPE = 'application/json';

	/**
	 * The entry in an allowed-hosts list that turns the Host check off.
	 *
	 * For a deployment whose hostname this module cannot know - app_root_url
	 * written with iTop's %SERVER_NAME% placeholder, or a reverse proxy that
	 * validates Host itself - the honest answer is to say so explicitly rather
	 * than to allow-list a hostname nobody has.
	 */
	public const ANY_HOST = '*';

	/**
	 * The credential this request presented, captured before login.
	 *
	 * Held here rather than read back out of $_SERVER, so the superglobal can
	 * be cleared as soon as iTop has finished with it - see ForgetAuthToken().
	 */
	private static ?string $sAuthToken = null;

	/**
	 * Copies an "Authorization: Bearer <token>" credential to the header
	 * authent-token expects.
	 *
	 * MCP clients send the bearer form and many offer no way to set a custom
	 * header, while iTop's token login only ever looks at Auth-Token; without
	 * this the two never meet. Other schemes are left alone, so Basic still
	 * reaches LoginBasic untouched.
	 *
	 * @since 1.0.0
	 */
	public static function PromoteBearerToAuthToken(): void
	{
		// Captured whichever header it arrived in, and captured unconditionally
		// so that one request cannot inherit the credential of the previous one
		// in a process that serves more than one.
		self::$sAuthToken = self::ExistingAuthToken();

		self::ForgetUnusableAuthorization();

		$sToken = self::ReadBearerToken();
		if ($sToken === null) {
			return;
		}

		self::ForgetBearerHeaders();

		if (self::$sAuthToken !== null) {
			return;
		}

		self::$sAuthToken = $sToken;
		$_SERVER[self::AUTH_TOKEN_KEY] = $sToken;
	}

	/**
	 * Whether this request presented a credential of its own, whatever kind.
	 *
	 * Broader than CurrentAuthToken(), and deliberately: that one answers "is
	 * there a token", which is null for Basic and for a reverse proxy that
	 * authenticates upstream. What the caller of this method needs to know is
	 * narrower and older than any scheme - did this request bring something
	 * with it, or is it riding on whatever the browser attached by itself.
	 *
	 * A browser sends cookies to a cross-site URL without being asked and
	 * sends none of these, which is exactly the distinction that makes it
	 * safe to touch the iTop session on one and not on the other.
	 *
	 * PHP_AUTH_USER is Basic already decoded by the SAPI - mod_php strips the
	 * header once it has parsed it - and REMOTE_USER is what a webserver or an
	 * authenticating proxy sets when it has decided who this is. Both are set
	 * by the server rather than copied from the request, so neither can be
	 * spoofed by a caller that PHP can see.
	 *
	 * @since 1.0.0
	 */
	public static function CarriesACredential(): bool
	{
		if (self::ExistingAuthToken() !== null) {
			return true;
		}

		foreach (self::AUTHORIZATION_KEYS as $sKey) {
			$sHeader = $_SERVER[$sKey] ?? null;
			if (is_string($sHeader) && self::IsUsableAuthorization($sHeader)) {
				return true;
			}
		}

		foreach (self::SERVER_IDENTITY_KEYS as $sKey) {
			$sValue = $_SERVER[$sKey] ?? null;
			if (is_string($sValue) && $sValue !== '') {
				return true;
			}
		}

		// Same SAPI gap ReadBearerToken() works around: some expose
		// Authorization to getallheaders() and not to $_SERVER.
		if (function_exists('getallheaders')) {
			foreach (getallheaders() as $sName => $sValue) {
				if (strcasecmp($sName, 'Authorization') === 0 && is_string($sValue) && self::IsUsableAuthorization($sValue)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The credential this request presented, or null when it presented none.
	 *
	 * Everything downstream of login reads it here rather than from $_SERVER,
	 * which is what lets ForgetAuthToken() run before the PSR-7 request is
	 * built - and therefore what keeps the raw token out of that request's
	 * server parameters, where it would otherwise sit for the whole call.
	 *
	 * @since 1.0.0
	 */
	public static function CurrentAuthToken(): ?string
	{
		return self::$sAuthToken;
	}

	/**
	 * Drops the credential, once nothing else needs it.
	 *
	 * Called after iTop has authenticated the caller and the token's scopes
	 * have been read - the two things that need it - and before the request is
	 * handed to the SDK. A token that no longer exists anywhere cannot be
	 * copied into a request object, a stack trace or a var_dump.
	 *
	 * @since 1.0.0
	 */
	public static function ForgetAuthToken(): void
	{
		self::$sAuthToken = null;
		unset($_SERVER[self::AUTH_TOKEN_KEY]);
		self::ForgetBasicCredentials();
	}

	/**
	 * Drops what Basic authentication left in $_SERVER: the password the SAPI decoded and the
	 * Authorization header it came from, base64 of the same password.
	 *
	 * Same reason as the token, and one more that the token never had: iTop's login reads Basic
	 * from here, so it has to be here until the login has run, and everything built from $_SERVER
	 * afterwards - the PSR-7 request the SDK gets - would carry it, into every exception trace
	 * that keeps its arguments and so into the log (review 2026-11-18, RT-2). The user name is
	 * not a secret and stays; the audit row names the credential from RequestScope, not from here.
	 */
	private static function ForgetBasicCredentials(): void
	{
		unset($_SERVER['PHP_AUTH_PW'], $_SERVER['PHP_AUTH_DIGEST']);
		foreach (self::AUTHORIZATION_KEYS as $sKey) {
			unset($_SERVER[$sKey]);
		}
	}

	/**
	 * Whether the request carries a token as a parameter rather than a header.
	 *
	 * authent-token accepts one there and this module never reads one there,
	 * so a token sent that way logged in with nobody applying its scopes: the
	 * caller was served the instance-wide policy, and its audit row named no
	 * token. Refusing the parameter outright is the narrow answer. Reading it
	 * as well would keep a credential working in the one place - a URL - that
	 * access logs and proxies record by default.
	 *
	 * Asked whatever headers are present. Alongside an Auth-Token header the
	 * parameter is ignored by iTop and harmless here, but a rule with an
	 * exception is a rule someone has to re-derive.
	 *
	 * @since 1.1.1
	 */
	public static function CarriesATokenAsAParameter(): bool
	{
		foreach ([$_GET, $_POST, $_REQUEST] as $aParameters) {
			if (array_key_exists(self::AUTH_TOKEN_PARAMETER, $aParameters)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the credential this request presented is a token that authent-token could not possibly read.
	 *
	 * authent-token tries every token as base64 and, when that does not give a token, as hexadecimal: its
	 * `hex2bin()` raises a warning on anything that is not. With `display_errors` on, that warning is the response -
	 * a 200 in HTML naming iTop's install path, with a session cookie - and with it off it is one line in the PHP log
	 * per request (review 2026-11-27, R27-RT-1). A caller that brought `Bearer nope` is refused here, before the login,
	 * with the 401 a token iTop did not know gets.
	 *
	 * This reads the form and nothing else. A token is encrypted by iTop's library of the moment (iTop 3.2 and 3.3: a
	 * base64 text, itself base64 of what the library wrote; before that, hexadecimal), so what can be said without the
	 * key is: it is base64, it is not shorter than one block of any cipher, and it is not longer than a token of any
	 * of them. A string of that shape that iTop never issued, or one that was revoked or cut short, still
	 * reaches authent-token and is refused there, warning and all: only iTop can tell those apart.
	 *
	 * Call after PromoteBearerToAuthToken(): it reads the credential that method captured.
	 *
	 * @since 2.2.0
	 */
	public static function CarriesAnUnreadableToken(): bool
	{
		return self::$sAuthToken !== null && !self::IsReadableToken(self::$sAuthToken);
	}

	/**
	 * Whether a token has the form authent-token can read - see CarriesAnUnreadableToken().
	 *
	 * @since 2.2.0
	 */
	public static function IsReadableToken(string $sToken): bool
	{
		if ($sToken === '' || strlen($sToken) > self::TOKEN_MAX_CHARACTERS) {
			return false;
		}

		// Its first reading, the same function with the same flag. Hexadecimal is inside base64's alphabet and PHP does
		// not insist on the padding, so a legacy token passes here too, and what this refuses is what neither can read.
		$sDecoded = base64_decode($sToken, true);

		return $sDecoded !== false && strlen($sDecoded) >= self::TOKEN_MIN_BYTES;
	}

	/** The Auth-Token header as it arrived, or null when there is none. */
	private static function ExistingAuthToken(): ?string
	{
		$sExisting = $_SERVER[self::AUTH_TOKEN_KEY] ?? '';

		return is_string($sExisting) && $sExisting !== '' ? $sExisting : null;
	}

	/**
	 * Whether the request reached this instance under a hostname it serves.
	 *
	 * The same rule the SDK's DnsRebindingProtectionMiddleware applies, decided
	 * here as well because it has to run *before* LoginWebPage::ResetSession():
	 * the reset is unauthenticated and happens on every request, so a page on
	 * any website could otherwise make a logged-in user's browser call this
	 * endpoint and end their iTop session. Checking the origin first turns that
	 * into a refusal that touches nothing.
	 *
	 * Origin decides when it is present, Host when it is not - matching the
	 * middleware exactly, so the two cannot reach opposite conclusions about
	 * the same request.
	 *
	 * @param array<int, string> $aAllowedHosts Hostnames without port, or [ANY_HOST] to accept any.
	 * @since 1.0.0
	 */
	public static function IsAllowedHost(?string $sOrigin, ?string $sHost, array $aAllowedHosts): bool
	{
		if (in_array(self::ANY_HOST, $aAllowedHosts, true)) {
			return true;
		}

		$aAllowedHosts = array_map('strtolower', $aAllowedHosts);

		if (is_string($sOrigin) && $sOrigin !== '') {
			$sOriginHost = parse_url($sOrigin, PHP_URL_HOST);

			return is_string($sOriginHost)
				&& $sOriginHost !== ''
				&& in_array(strtolower($sOriginHost), $aAllowedHosts, true);
		}

		if (!is_string($sHost) || $sHost === '') {
			// No Host at all is HTTP/1.0, which no MCP client speaks; the
			// middleware lets it through, and so does this.
			return true;
		}

		return in_array(strtolower(self::HostnameOf($sHost)), $aAllowedHosts, true);
	}

	/**
	 * A Host header without its port. IPv6 literals keep their brackets, which
	 * is the form parse_url() returns and therefore the form a list is written in.
	 *
	 * @since 1.0.0
	 */
	public static function HostnameOf(string $sHost): string
	{
		if (str_starts_with($sHost, '[')) {
			$iClosing = strpos($sHost, ']');

			return $iClosing === false ? $sHost : substr($sHost, 0, $iClosing + 1);
		}

		return explode(':', $sHost, 2)[0];
	}

	/**
	 * Whether a POST body announces itself as JSON.
	 *
	 * Parameters are ignored, so "application/json; charset=utf-8" passes: the
	 * point is not the exact spelling but that the caller could not have sent
	 * this without a preflight.
	 *
	 * @since 1.0.0
	 */
	public static function IsJsonMediaType(?string $sContentType): bool
	{
		if (!is_string($sContentType)) {
			return false;
		}

		$sMediaType = strtolower(trim(explode(';', $sContentType, 2)[0]));

		// application/vnd.foo+json is still JSON, and some clients send it.
		return $sMediaType === self::JSON_MEDIA_TYPE || str_ends_with($sMediaType, '+json');
	}

	/**
	 * Drops the header a bearer credential arrived in, once it has been read.
	 *
	 * LoginBasic claims the request on the mere presence of an Authorization
	 * header, without looking at its scheme, and then base64-decodes the bearer
	 * into binary garbage. Whether it gets there before the token plugin is
	 * decided by the order of allowed_login_types, so leaving the header in
	 * place would make authentication depend on how that list is written. No
	 * iTop login mode can consume a bearer, so nothing is lost by removing it.
	 */
	/**
	 * Whether an Authorization header holds something a login could use: a bearer token, or Basic with a
	 * base64 value that decodes to `user:password` (review 2026-11-18, RT-5).
	 *
	 * iTop's LoginBasic claims any request that carries an Authorization header, whatever its scheme, and
	 * splits the value on a colon without checking that there is one: `Bearer` with no token, `Basic !!!!` and a
	 * Basic value with no colon reached it and raised "Undefined array key 1" (a server path in a 200 with
	 * display_errors on, a misleading 401 with it off). Such a header is no credential here: the request is
	 * answered the 401 and the audit row of a request that brought none.
	 */
	private static function IsUsableAuthorization(string $sHeader): bool
	{
		if (self::ExtractBearer($sHeader) !== null) {
			return true;
		}

		if (preg_match('/^Basic\s+([A-Za-z0-9+\/]+={0,2})\s*$/i', $sHeader, $aMatches) !== 1) {
			return false;
		}

		$sDecoded = base64_decode($aMatches[1], true);

		return $sDecoded !== false && strpos($sDecoded, ':') > 0;
	}

	/**
	 * Drops an Authorization header no login can use, so that iTop's LoginBasic never reads it - not as the only
	 * thing the request brought, and not beside an Auth-Token that would otherwise be answered by the same
	 * warning.
	 */
	private static function ForgetUnusableAuthorization(): void
	{
		foreach (self::AUTHORIZATION_KEYS as $sKey) {
			$sHeader = $_SERVER[$sKey] ?? null;
			if (is_string($sHeader) && !self::IsUsableAuthorization($sHeader)) {
				unset($_SERVER[$sKey]);
			}
		}
	}

	private static function ForgetBearerHeaders(): void
	{
		foreach (self::AUTHORIZATION_KEYS as $sKey) {
			if (self::ExtractBearer($_SERVER[$sKey] ?? null) !== null) {
				unset($_SERVER[$sKey]);
			}
		}
	}

	/**
	 * The bearer credential carried by the request, or null when there is none.
	 *
	 * @since 1.0.0
	 */
	public static function ReadBearerToken(): ?string
	{
		foreach (self::AUTHORIZATION_KEYS as $sKey) {
			$sToken = self::ExtractBearer($_SERVER[$sKey] ?? null);
			if ($sToken !== null) {
				return $sToken;
			}
		}

		// Some SAPIs expose Authorization to apache_request_headers() but not to
		// $_SERVER. Under FastCGI it may not reach PHP at all without a
		// webserver rule - see the README.
		if (function_exists('getallheaders')) {
			foreach (getallheaders() as $sName => $sValue) {
				if (strcasecmp($sName, 'Authorization') !== 0) {
					continue;
				}

				$sToken = self::ExtractBearer(is_string($sValue) ? $sValue : null);
				if ($sToken !== null) {
					return $sToken;
				}
			}
		}

		return null;
	}

	private static function ExtractBearer(?string $sHeader): ?string
	{
		if ($sHeader === null) {
			return null;
		}

		$iPrefixLength = strlen(self::BEARER_PREFIX);
		if (strncasecmp($sHeader, self::BEARER_PREFIX, $iPrefixLength) !== 0) {
			return null;
		}

		$sToken = trim(substr($sHeader, $iPrefixLength));

		return $sToken === '' ? null : $sToken;
	}
}
