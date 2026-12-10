<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Controller;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Api\MCPModule;
use Altioo\iTop\Extension\MCP\Helper\ErrorReport;
use Altioo\iTop\Extension\MCP\Helper\LineControls;
use Altioo\iTop\Extension\MCP\Helper\MCPMethod;
use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Helper\Settings;
use Altioo\iTop\Extension\MCP\Model\MCPResult;
use Altioo\iTop\Extension\MCP\Service\Audit\AttemptSummary;
use Altioo\iTop\Extension\MCP\Service\Audit\ChangeSummary;
use Altioo\iTop\Extension\MCP\Service\Audit\ReadSummary;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use Altioo\iTop\Extension\MCP\Service\Rights\TokenScopes;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use AltiooEventMCPService;
use CMDBChange;
use CMDBSource;
use CMDBObject;
use MetaModel;
use Throwable;
use UserRights;
use utils;

/**
 * The audit row a call leaves, written once the call is answered.
 *
 * Whether a call is logged at all, what the row says of the credential, the
 * account, the objects read and the change made, and how caller-supplied text
 * is made fit to store. What the request said is CallRequest's; what the call
 * answered is MCPResponse's.
 *
 * @internal
 * @since 2.0.0
 */
final class CallLog
{
	/** What a TEXT column holds, in bytes. */
	private const TEXT_BYTES = 65535;

	/**
	 * Per attribute of the audit class: whether its column takes characters of four bytes.
	 *
	 * @var array<string, bool>
	 */
	private static array $aFourByteColumns = [];

	public static function LogIfConfigured(MCPResult $oResult): void
	{
		if (!Settings::LogsCalls()) {
			return;
		}

		// Only log actual MCP method calls, skip the rest of the handshake
		// (notifications/initialized, tools/list, etc.)
		$sMethod = $oResult->mcpMethod;
		if (utils::IsNullOrEmptyString($sMethod)) {
			return;
		}

		if ($sMethod !== MCPMethod::BATCH && !in_array($sMethod, Settings::GetAuditedMethods(), true)) {
			return;
		}
		// If the response is successful and the log level is set to error, skip logging to avoid filling the logs with successful calls
		if (self::servedAsSuccess($oResult)
			&& !self::isConnection($sMethod)
			&& MetaModel::GetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_LOG_LEVEL) === Settings::LOG_LEVEL_ERROR) {
			return;
		}

		try {
			self::row($oResult, false)->DBInsertNoReload();

			return;
		} catch (Throwable $e) {
			// Never let audit logging take down a request that already succeeded. The class and the
			// code only: the message of a failed INSERT is the statement, and its values are text the
			// caller chose - which is where retention and anonymisation do not reach (the log file).
			ErrorReport::Log('Failed to log AltiooEventMCPService: '.get_class($e).' (code '.$e->getCode().'); retrying with what the server built');
		}

		// The row is the trail, and what the write cap counts from (ADR 0019): a caller must not be able
		// to lose it by choosing text the table will not hold. Once more, with only what the server built.
		try {
			self::row($oResult, true)->DBInsertNoReload();
		} catch (Throwable $e) {
			ErrorReport::Log('Failed to log AltiooEventMCPService, reduced: '.get_class($e).' (code '.$e->getCode().')');
		}
	}

	/**
	 * The audit row for a call, not yet written.
	 *
	 * @param bool $bReduced Only what the server itself built: the credential, the account, the method,
	 *                       the status, the change and the counts. Nothing the caller wrote - not its name
	 *                       for a tool or for itself, its comment, its parameters, a refusal's text or the
	 *                       message that may quote any of them - since one of those is what made the first
	 *                       attempt fail. A tool name is kept when it is an identifier the server could have issued.
	 */
	private static function row(MCPResult $oResult, bool $bReduced): AltiooEventMCPService
	{
		$sMethod = (string)$oResult->mcpMethod;

		$oLog = new AltiooEventMCPService();
		$oLog->SetTrim('userinfo', UserRights::GetUser());
		$oLog->Set('message', $bReduced
			? 'The text of this call could not be stored; what the server recorded of it is in the other columns.'
			: (self::text('message', self::AuditLabel($oResult->message, null), self::TEXT_BYTES) ?? ''));
		$oLog->Set('mcp_method', $sMethod);
		$sName = $oResult->mcpName ?? '';
		$oLog->Set('mcp_name', $bReduced
			? (preg_match('/^[A-Za-z0-9_.:\/-]{1,128}$/', $sName) === 1 ? $sName : '')
			: (self::text('mcp_name', $sName) ?? ''));
		$oLog->Set('client', $bReduced ? '' : (self::text('client', $oResult->client ?? '') ?? ''));
		// Which portal served the call: empty for the console's. A portal
		// user allowed into two is served one per connection, and the row
		// is where an administrator learns which (doc/adr/0007).
		$oLog->Set('portal', PortalMode::Current() ?? '');
		$oLog->Set('status', self::servedAsSuccess($oResult) ? 'success' : 'error');
		// Whether this was a rehearsal. The parameters themselves are kept
		// only at debug level, so without this a later review of this log -
		// which is the log such a review reads first - cannot tell a dry
		// run from a write that happened.
		$oLog->Set('simulate', self::effectiveSimulate(self::simulateGrade($oResult->requestParams)));
		// Which credential, and what it changed. The row named neither: it
		// said a write by "claude" succeeded, where "claude" is a login
		// string and the write had no subject. Both halves are links, so a
		// reviewer gets from the row to the token and to the change in one
		// click each, and `changed_objects` keeps the readable answer for
		// after the change rows are purged.
		self::describeCredential($oLog);
		self::describeUser($oLog);
		// Whether the exclusions were lifted for this account (doc/adr/0013): every exempt call is listable.
		$oLog->Set('exempt', ExclusionPolicy::IsExempt() ? 'yes' : 'no');
		self::describeChange($oLog, $bReduced);
		self::describeReads($oLog);
		$oLog->Set('change_comment', $bReduced ? '' : (self::text('change_comment', ChangeTracking::Comment() ?? '') ?? ''));
		self::describeAttempt($oLog, $oResult, $bReduced);
		// What the row could not answer before: how long the call took, how
		// much it sent back - the two numbers that tell a slow instance from
		// a client filling its context - and which log entry explains it.
		if ($oResult->durationMs !== null) {
			$oLog->Set('duration_ms', $oResult->durationMs);
		}
		if ($oResult->responseBytes !== null) {
			$oLog->Set('response_bytes', $oResult->responseBytes);
		}
		// The controller's own reference first, then every one a tool minted
		// on the way - which used to reach the iTop log and nothing else,
		// leaving this column empty on every error row and the identifier
		// the caller was told to quote resolvable by nobody.
		$aReferences = ErrorReport::MintedReferences();
		if ($oResult->errorReference !== null && $oResult->errorReference !== '') {
			array_unshift($aReferences, $oResult->errorReference);
		}
		$oLog->Set('error_ref', self::truncate(implode(' ', array_unique($aReferences)), 255));
		// Log request parameters only for debug level to avoid filling the logs with too much data in case of errors
		if (!$bReduced && MetaModel::GetModuleSetting(MCPModule::MODULE_NAME, Settings::MODULE_SETTING_LOG_LEVEL, Settings::DEFAULT_LOG_LEVEL) === Settings::LOG_LEVEL_DEBUG) {
			$oLog->Set('request_params', self::text('request_params', $oResult->requestParams, self::TEXT_BYTES));
			// And what the tool said when it refused, which can quote the value it
			// refused: the same standing as the parameters, and cleared with them
			// when the person is anonymised.
			$oLog->Set('refusal_text', self::text('refusal_text', self::AuditLabel($oResult->toolText, null), self::TEXT_BYTES) ?? '');
		}

		return $oLog;
	}

	/**
	 * A row for a portal-only user turned away at login, which otherwise left
	 * error.log and nothing an administrator reads in the audit table.
	 *
	 * Only the refusal's own code is recorded, never text from the request.
	 * Written whatever the log level, an error row like any other, unless the
	 * instance does not log calls at all. This is reached after the login, so
	 * there is always a user to name.
	 */
	public static function AuditAdmissionRefusal(string $sRefusal): void
	{
		if (!Settings::LogsCalls()) {
			return;
		}

		try {
			$oLog = new AltiooEventMCPService();
			$oLog->SetTrim('userinfo', UserRights::GetUser());
			$oLog->Set('message', 'Refused at login in portal mode: '.$sRefusal);
			$oLog->Set('mcp_method', 'login');
			$oLog->Set('mcp_name', 'portal_admission');
			$oLog->Set('status', 'error');
			// Nothing has remembered the token yet: the refusal comes first.
			TokenScopes::RememberIdentity();
			self::describeCredential($oLog);
			self::describeUser($oLog);
			$oLog->DBInsertNoReload();
		} catch (Throwable $e) {
			ErrorReport::Log('Failed to log a portal admission refusal: '.get_class($e).' (code '.$e->getCode().')');
		}
	}

	/**
	 * Names the credential on the audit row, in the field that says which kind.
	 *
	 * iTop's two token classes are siblings - `PersonalToken` and `UserToken`
	 * both descend from `cmdbAbstractObject` - so there is no one external key
	 * that could point at either, and the populated field is what answers
	 * "personal or application". Neither set means the request authenticated
	 * some other way, which is itself worth being able to search for.
	 *
	 * The inherited `userinfo` string is set regardless and is not replaced by
	 * this: the keys are reset when a token is deleted, and a rotated
	 * credential must not take the record of what it did with it.
	 *
	 * @since 1.0.0
	 */
	private static function describeCredential(AltiooEventMCPService $oLog): void
	{
		// Remembered during the request, not resolved now. The raw token is
		// dropped by ForgetAuthToken() as soon as the scopes have been read -
		// long before this row is written - so asking for it here answers null
		// however well the request authenticated. That is what shipped first:
		// two external keys that were always empty.
		$aIdentity = TokenScopes::RememberedIdentity();
		if ($aIdentity === null) {
			return;
		}

		$sField = match ($aIdentity['class']) {
			'UserToken'     => 'user_token_id',
			'PersonalToken' => 'personal_token_id',
			default         => null,
		};
		if ($sField === null) {
			// A token class this module has not met. The scopes still gated the
			// call; only the link is missing, and userinfo still names it.
			return;
		}

		$oLog->Set($sField, $aIdentity['key']);
	}

	/**
	 * Links the row to the account the call ran as.
	 *
	 * The real user under impersonation, as `CMDBChange` records it
	 * (`CMDBChange::GetCurrentUserId()`): the account that acted, not the one
	 * it acted as. Left empty when no account is known - the row then has
	 * only `userinfo`, which is the case for a refusal before login.
	 *
	 * @since 1.3.0
	 */
	private static function describeUser(AltiooEventMCPService $oLog): void
	{
		$iUserId = (int)CMDBChange::GetCurrentUserId();
		if ($iUserId > 0) {
			$oLog->Set('user_id', $iUserId);
		}
	}

	/**
	 * Says what a refused write was aimed at: the class and ids it named, and the comment it carried (review 2026-12-09,
	 * R30-2). A write refused before it began has no change and no summary, so the row said only the tool and `error`.
	 *
	 * Read from the call's own arguments, for a tool graded as a write or a delete (the grade the access policy gives it
	 * from its annotations, so a pack's tool is covered), and only when the call was refused. The comment is kept when the
	 * tool already said it (a call refused after it explained itself). What is recorded is what the server validated: a
	 * class of the datamodel this account is served, ids as numbers ({@see AttemptSummary}); the reduced row keeps those and
	 * not the comment, which is the caller's text.
	 */
	private static function describeAttempt(AltiooEventMCPService $oLog, MCPResult $oResult, bool $bReduced): void
	{
		if ($oResult->mcpMethod !== MCPMethod::TOOLS_CALL || !self::isWriteTool((string)$oResult->mcpName)) {
			return;
		}

		// A refused call names what it was aimed at in its own arguments. A served bulk call that turned rows away says
		// them itself, once, from its report (R31-1): the refused rows, not the ones that went through.
		$aNamed = $oResult->isSuccess() ? AttemptSummary::RefusedRows() : AttemptSummary::Named($oResult->requestParams);
		if ($aNamed === null) {
			return;
		}

		// A class of the datamodel that this account is served, and nothing else: an excluded class is not named
		// (doc/adr/0012) and a string that is no class is the caller's text, which is not what this column holds.
		if ($aNamed['class'] !== null && ExclusionPolicy::Serves($aNamed['class'])) {
			$oLog->Set('attempted_objects', self::truncate(AttemptSummary::Line($aNamed['class'], $aNamed['ids']), self::TEXT_BYTES));
		}
		if (!$bReduced && (string)$oLog->Get('change_comment') === '') {
			$sComment = AttemptSummary::Comment($oResult->requestParams);
			if ($sComment !== null) {
				$oLog->Set('change_comment', self::text('change_comment', $sComment) ?? '');
			}
		}
	}

	/**
	 * Whether the row says `success`: the call was served, and it did not turn away every row it was given. A bulk call
	 * whose rows were all refused is served (its result is not an error, each row says why) and did nothing, so the
	 * trail calls it an error, as the single-object tool's refusal is (R31-1). One that went through for some rows stays a
	 * success.
	 */
	private static function servedAsSuccess(MCPResult $oResult): bool
	{
		return $oResult->isSuccess() && !($oResult->mcpMethod === MCPMethod::TOOLS_CALL && AttemptSummary::EveryRowRefused());
	}

	/** Whether the tool is registered and graded as one that writes or deletes. */
	private static function isWriteTool(string $sName): bool
	{
		$oTool = MCPRegistry::GetTools()[$sName] ?? null;
		if (!$oTool instanceof AbstractMCPTool) {
			return false;
		}
		$oAnnotations = $oTool->getAnnotations();

		return AccessPolicy::CapabilityOf($oAnnotations?->readOnlyHint, $oAnnotations?->destructiveHint) !== AccessPolicy::CAPABILITY_READ;
	}

	/**
	 * Names the objects the call returned, as class and id.
	 *
	 * Cut to a TEXT column like `changed_objects`; {@see ReadSummary} has
	 * already capped what it lists, so the cut is a backstop.
	 *
	 * @since 1.3.0
	 */
	private static function describeReads(AltiooEventMCPService $oLog): void
	{
		$sReads = ReadSummary::Compose();
		if ($sReads !== '') {
			$oLog->Set('read_objects', self::truncate($sReads, self::TEXT_BYTES));
		}
	}

	/**
	 * Names what the call changed, when it changed anything.
	 *
	 * `GetCurrentChange(false)` - the argument is load-bearing. The default is
	 * `true`, which *creates* a change when there is none, so reading it
	 * without the flag would mint an empty `CMDBChange` on every read this
	 * endpoint serves and make the audit trail claim a write per search.
	 *
	 * No change and nothing said by a tool is the honest answer for a read and
	 * for a dry run, and it is checkable against `simulate`: a row grading `yes`
	 * with a change attached would be the finding. A write of a class iTop keeps
	 * no history of makes no change, and is what the tool said it committed
	 * ({@see WriteSummary}).
	 *
	 * @since 1.0.0
	 */
	private static function describeChange(AltiooEventMCPService $oLog, bool $bReduced = false): void
	{
		$oChange = CMDBObject::GetCurrentChange(false);
		$iChangeId = $oChange === null ? 0 : (int)$oChange->GetKey();
		$aNoted = WriteSummary::Operations();
		if ($iChangeId <= 0 && $aNoted === []) {
			return;
		}

		if ($iChangeId > 0) {
			$oLog->Set('change_id', $iChangeId);
		}
		$oLog->Set('written_objects', ChangeSummary::ObjectsOfChange($iChangeId, $aNoted));
		if (!$bReduced) {
			// The readable answer names the objects, and so carries their text: what the reduced row leaves out.
			$oLog->Set('changed_objects', self::text('changed_objects', ChangeSummary::OfChange($iChangeId, $aNoted), self::TEXT_BYTES));
		}
	}

	 /**
	  * Truncate a string to fit in a TEXT column (max 65535 bytes).
	  *
	  * Bytes throughout. Deciding in bytes and then cutting in characters is
	  * the bug this avoids: request_params is JSON holding whatever the caller
	  * sent, so one accented or CJK character is two or three bytes, and a cut
	  * to 65532 *characters* can still be three times the column. MySQL then
	  * truncates it itself, or refuses the insert under a strict SQL mode -
	  * and the audit row is either wrong or missing.
	  *
	  * mb_strcut cuts to a byte count without splitting a codepoint, which is
	  * the one thing a plain substr() would get wrong.
	  */
	private static function truncate(?string $sValue, int $iMaxBytes): ?string
	{
		if ($sValue === null) {
			return null;
		}

		if (strlen($sValue) <= $iMaxBytes) {
			return $sValue;
		}

		$sEllipsis = '...';

		return mb_strcut($sValue, 0, $iMaxBytes - strlen($sEllipsis)).$sEllipsis;
	}

	/**
	 * Caller text made to fit the column it is stored in, so the insert cannot fail on it.
	 *
	 * Two things make an INSERT fail on text the caller chose: more bytes than a TEXT column holds, and a
	 * character outside the column's character set. The second is the one that is easy to miss: a table
	 * still in 3-byte utf8 (an instance upgraded from before iTop 3.1 can have one) refuses any character
	 * outside the Basic Multilingual Plane - an emoji - under a strict SQL mode, and the row, which the
	 * write cap counts from, is lost with it. On such a column the character is replaced by U+FFFD; on a
	 * utf8mb4 one the text is stored as it came.
	 *
	 * @param int|null $iMaxBytes The column's size when it is a TEXT column; null for a short column,
	 *                            which AuditLabel() has already cut in characters.
	 */
	private static function text(string $sAttCode, ?string $sValue, ?int $iMaxBytes = null): ?string
	{
		if ($sValue === null) {
			return null;
		}

		if (!self::columnStoresFourByteCharacters($sAttCode)) {
			$sValue = preg_replace('/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", mb_scrub($sValue, 'UTF-8')) ?? '';
		}

		return $iMaxBytes === null ? $sValue : self::truncate($sValue, $iMaxBytes);
	}

	/**
	 * Whether the column an attribute of the audit class is stored in takes characters of four bytes.
	 *
	 * Read from the database once per attribute, and answered "no" when it cannot be read: replacing
	 * a character that would have been stored is a smaller loss than the row.
	 */
	private static function columnStoresFourByteCharacters(string $sAttCode): bool
	{
		if (array_key_exists($sAttCode, self::$aFourByteColumns)) {
			return self::$aFourByteColumns[$sAttCode];
		}

		try {
			$oAttDef = MetaModel::GetAttributeDef(AltiooEventMCPService::class, $sAttCode);
			$aColumns = $oAttDef->GetSQLColumns();
			$sColumn = (string)array_key_first($aColumns);
			$sTable = MetaModel::DBGetTable(AltiooEventMCPService::class, $sAttCode);
			$aInfo = CMDBSource::GetTableInfo($sTable);
			$sCharset = strtolower((string)($aInfo['Fields'][$sColumn]['Charset'] ?? ''));
			self::$aFourByteColumns[$sAttCode] = $sCharset === 'utf8mb4' || $sCharset === 'utf32' || $sCharset === 'utf16';
		} catch (Throwable) {
			self::$aFourByteColumns[$sAttCode] = false;
		}

		return self::$aFourByteColumns[$sAttCode];
	}

	/**
	 * Forgets what was read of the columns' character sets, for a test that changes one.
	 *
	 * @internal
	 */
	public static function ForgetColumnCharsets(): void
	{
		self::$aFourByteColumns = [];
	}

	/**
	 * Whether this row is the record that a client connected.
	 *
	 * Kept out of the "successes are not worth a row" rule that the default log
	 * level applies, and deliberately: a successful connection is precisely the
	 * one success an operator needs. Without it the trail answers what was
	 * called and never who arrived - so a token quietly in use by something
	 * nobody remembers issuing it to leaves no trace until it does something,
	 * and an integration that stopped connecting looks exactly like one that
	 * connected and had nothing to do.
	 *
	 * There is one of these per session rather than per call, so it costs a row
	 * per connection.
	 */
	private static function isConnection(string $sMethod): bool
	{
		return $sMethod === MCPMethod::INITIALIZE;
	}

	/**
	 * The grade of what the call did rather than of what it asked: once a write tool has decided,
	 * `yes` when it rehearsed - the caller asked, left `simulate` out so the default applied, or the
	 * credential forced it (the advisory scope) - and `no` when it went on to write.
	 *
	 * When no tool decided (a read, a handshake, a call refused first, a pack's tool that does not
	 * ask DryRun) the grade is the request's own, `n/a` where it carries no `simulate`.
	 */
	private static function effectiveSimulate(string $sRequested): string
	{
		$bDecided = DryRun::Decided();

		return $bDecided === null ? $sRequested : ($bDecided ? 'yes' : 'no');
	}

	/**
	 * Whether the call being logged was a dry run, as its own parameters say.
	 *
	 * Three answers, because there are three cases and collapsing them loses
	 * the one that matters. "yes" and "no" are a write tool that was asked to
	 * rehearse or to proceed; "n/a" is everything with no dry run to speak
	 * of - a read, a handshake, a tool that takes no simulate argument - and
	 * is not the same statement as "no".
	 *
	 * Read from the parameters rather than carried down from the tool, so it
	 * stays true for a pack's tool this module has never heard of: any tool
	 * spelling the argument the way the write tools spell it is graded by it.
	 * This is what the call asked; {@see effectiveSimulate()} replaces it with what
	 * a write tool decided, which is what makes an omitted argument (the tool
	 * defaults to a rehearsal) read "yes" rather than "n/a".
	 */
	private static function simulateGrade(?string $sRequestParams): string
	{
		if ($sRequestParams === null || $sRequestParams === '') {
			return 'n/a';
		}

		try {
			$mParams = json_decode($sRequestParams, true, 32, JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			return 'n/a';
		}

		if (!is_array($mParams)) {
			return 'n/a';
		}

		// tools/call carries the tool's own arguments one level down.
		$aArguments = $mParams['arguments'] ?? $mParams;
		if (!is_array($aArguments) || !array_key_exists('simulate', $aArguments)) {
			return 'n/a';
		}

		$mSimulate = $aArguments['simulate'];

		// A string "false" is false here: a client that sends the flag as text
		// is still saying which of the two it meant, and reading it as truthy
		// would report a real write as a rehearsal.
		if (is_string($mSimulate)) {
			return in_array(strtolower(trim($mSimulate)), ['false', '0', 'no', ''], true) ? 'no' : 'yes';
		}

		return $mSimulate ? 'yes' : 'no';
	}

	/**
	 * Caller-supplied text as one line, fit for an audit row.
	 *
	 * Every source of mcp_name is the caller's own text - a client's
	 * self-description, a tool or prompt name that may match nothing, a
	 * resource URI - and it is recorded before anything checks it. It is also
	 * the class's naming attribute, so it is what every list of those rows
	 * shows. The row's message can carry the same text back: the SDK answers
	 * an unknown tool with its name quoted in the error. A control character
	 * in either is someone making one row read as two, or planting text for
	 * whoever (or whatever model) reviews the trail later; a non-string is a
	 * malformed request, and is recorded as nothing.
	 *
	 * @param int|null $iMaxChars What the column holds, or null for a text
	 *                            column with no limit worth cutting to.
	 */
	public static function AuditLabel(mixed $mValue, ?int $iMaxChars = 255): ?string
	{
		if (!is_string($mValue)) {
			return null;
		}

		// Invalid UTF-8 would make the /u pattern fail outright; what is left
		// after scrubbing still shows the reviewer that something odd arrived.
		$sValue = trim(LineControls::Replace(mb_scrub($mValue, 'UTF-8')) ?? '');
		if ($sValue === '') {
			return null;
		}

		return $iMaxChars === null ? $sValue : mb_substr($sValue, 0, $iMaxChars);
	}
}
