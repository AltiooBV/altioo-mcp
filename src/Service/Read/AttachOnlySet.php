<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use Altioo\iTop\Extension\MCP\Helper\PortalMode;
use Altioo\iTop\Extension\MCP\Service\Rights\ExclusionPolicy;
use AttributeLinkedSet;

/**
 * A 1-n set whose objects the console attaches and detaches and never creates (`add_remove`): the child requests of a
 * request, say. The schema's hint and a refused write say the same of it (doc/adr/0004, Amendment 4).
 *
 * @internal
 * @since 2.2.0
 */
final class AttachOnlySet
{
	public static function Is(AttributeLinkedSet $oAttDef): bool
	{
		return !$oAttDef->IsIndirect() && $oAttDef->GetEditMode() === LINKSET_EDITMODE_ADDREMOVE;
	}

	/** Whether the set is written from the object it belongs to at all. */
	public static function IsWritten(AttributeLinkedSet $oAttDef): bool
	{
		return in_array($oAttDef->GetEditWhen(), [LINKSET_EDITWHEN_ALWAYS, LINKSET_EDITWHEN_ON_HOST_EDITION], true)
			&& $oAttDef->GetEditMode() !== LINKSET_EDITMODE_NONE;
	}

	/** The key is not named to a portal user, whose form may hide it, nor when the operator excluded it. */
	public static function HowToAttach(AttributeLinkedSet $oAttDef): string
	{
		$sLinkedClass = $oAttDef->GetLinkedClass();
		$sKey = $oAttDef->GetExtKeyToMe();
		$sWhat = PortalMode::Current() !== null || ExclusionPolicy::ExcludesAttribute($sLinkedClass, $sKey)
			? 'its key to this object'
			: "its '{$sKey}'";

		return "To attach or detach a {$sLinkedClass}, set {$sWhat} with core_object_update on that {$sLinkedClass}.";
	}
}
