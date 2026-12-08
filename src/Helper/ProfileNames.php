<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Helper;

/**
 * The name of this module's profile, and the one it had before 2.2.0.
 *
 * The setup renames the profile and rewrites the old name in the configuration
 * (AltiooMCPInstaller, in module.altioo-mcp.php). A list written afterwards with
 * the old name - by a configuration tool, by hand, or in a pack's
 * requiredProfiles() - is read as the new one. The old name is replaced, never
 * added to: another extension's profile of that name grants nothing here.
 *
 * @internal
 * @since 2.2.0
 */
final class ProfileNames
{
	public const SERVICES_USER = 'Altioo MCP Services User';

	/** The name up to 2.1. To be dropped in 3.0. */
	public const FORMER_SERVICES_USER = 'MCP Services User';

	/**
	 * The same list, the former name replaced by the current one.
	 *
	 * @param array<array-key, mixed> $aProfiles
	 *
	 * @return array<array-key, mixed>
	 */
	public static function Current(array $aProfiles): array
	{
		return array_map(
			static fn (mixed $mName): mixed => is_string($mName) && trim($mName) === self::FORMER_SERVICES_USER ? self::SERVICES_USER : $mName,
			$aProfiles
		);
	}
}
