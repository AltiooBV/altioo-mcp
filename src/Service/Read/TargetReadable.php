<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use UserRights;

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
 * The answer is kept for the rest of the request ({@see Known()}): two fields
 * of one key, and one caller on a page of tickets, asked the same row once per
 * field per object, up to thousands of queries in one search (R30-RT-1, review
 * 2026-12-09). It is kept per account, and dropped as soon as the request
 * records a write, since a write can move an object out of what the account
 * reads; it is never kept across requests.
 *
 * @internal
 * @since 2.2.0
 */
final class TargetReadable
{
	/** @var (\Closure(string, int): bool)|null */
	private static ?\Closure $fReadable = null;

	/** @var array<string, bool> Whether each target was readable, by account, class and id. */
	private static array $aKnown = [];

	/** How many writes the request had recorded when {@see $aKnown} was filled. */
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
		self::$aKnown = [];
		self::$iWritesSeen = 0;
	}

	/**
	 * Whether the target is readable, asked once per account, class and id in a request.
	 *
	 * @param \Closure(): bool $fAsk The question, asked only when the answer is not already known.
	 */
	public static function Known(string $sTarget, int $iId, \Closure $fAsk): bool
	{
		$iWrites = count(WriteSummary::Operations());
		if ($iWrites !== self::$iWritesSeen) {
			self::$aKnown = [];
			self::$iWritesSeen = $iWrites;
		}
		$sKey = (PortalMode::Current() ?? '').'|'.(string)UserRights::GetUserId().'|'.$sTarget.'|'.$iId;

		return self::$aKnown[$sKey] ??= $fAsk();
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
