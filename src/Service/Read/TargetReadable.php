<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;

/**
 * Whether the object an external key points at is one this request may read,
 * in portal mode, where only the portal's scopes can say.
 *
 * {@see ObjectSerializer::MayReadAttribute()} serves a field of a key's target
 * (its friendlyname, its login) only where the target is readable, in both
 * modes and on every route (R28-1..4, review 2026-12-08). The console asks the
 * class right; the portal's answer is the access of the request, which sits in
 * a layer above this one, so Service\Server\RequestScope::EnterPortal()
 * remembers how to ask it and Close() forgets, as for {@see LinkedRows}.
 * Portal mode with nothing remembered serves no name, never every name.
 *
 * @internal
 * @since 2.2.0
 */
final class TargetReadable
{
	/** @var (\Closure(string, int): bool)|null */
	private static ?\Closure $fReadable = null;

	/** @var array<string, bool> What the query for a target answered, by account, mode, class and id, for the request (R30-RT-1). */
	private static array $aFound = [];

	/** How many writes the request had recorded when {@see $aFound} was filled. */
	private static int $iWritesSeen = 0;

	/**
	 * @param \Closure(string, int): bool $fReadable Target class and id, to whether the portal shows the object.
	 *
	 * @internal Request state, set and cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Remember(\Closure $fReadable): void
	{
		self::$fReadable = $fReadable;
	}

	/**
	 * For tests, and for a runner that serves more than one request.
	 *
	 * @internal Request state, set and cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Forget(): void
	{
		self::$fReadable = null;
		self::$aFound = [];
		self::$iWritesSeen = 0;
	}

	/**
	 * Whether the query a read by id runs returns the target, asked once per request for each account, mode, class and id: two
	 * labels of one key, or many rows sharing a target, were one query each (review 2026-12-09, R30-RT-1).
	 *
	 * The account and the portal are part of the key, so what one was told is never what another is, and the memo is cleared with the
	 * rest of the request's state ({@see Forget()}) and so never crosses requests. It is dropped as soon as the request records a
	 * write, which can move a target out of what the account reads: the next row of a bulk update asks again.
	 *
	 * @param int|string  $mAccount The account the request runs as.
	 * @param string|null $sPortal  The portal served, null on the console.
	 * @param \Closure(): bool $fAsk Runs the query; called at most once for a given key.
	 *
	 * @internal Request state, cleared by Service\Server\RequestScope; a pack never calls it.
	 */
	public static function Found(int|string $mAccount, ?string $sPortal, string $sTarget, int $iId, \Closure $fAsk): bool
	{
		$iWrites = count(WriteSummary::Operations());
		if ($iWrites !== self::$iWritesSeen) {
			self::$aFound = [];
			self::$iWritesSeen = $iWrites;
		}
		$sKey = $mAccount."\0".($sPortal ?? '')."\0".$sTarget."\0".$iId;

		return self::$aFound[$sKey] ??= $fAsk();
	}

	/** Null when the mode asks the class right instead (the console). */
	public static function InPortal(string $sTarget, int $iId): ?bool
	{
		if (PortalMode::Current() === null) {
			return null;
		}

		return self::$fReadable !== null && (self::$fReadable)($sTarget, $iId);
	}
}
