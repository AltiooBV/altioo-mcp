<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;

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
