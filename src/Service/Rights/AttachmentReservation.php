<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Rights;

/**
 * An attachment is not written as an object (ADR 0026, Amendment 1).
 *
 * A rights rule, asked by every tool that writes an object as an object, in its own source (ADR 0014): whether a
 * class holds the files attached to objects. The console never edits an attachment: a file reaches an object through
 * that object's edit form and leaves it the same way, and a frozen object freezes both. core_object_attach and the
 * delete tools ask of the object what its form asks. A write of the `Attachment` class itself asks nothing of it: its
 * `item_class`, `item_id` and `item_org_id` are a string, an object key and an integer, which no rule about external
 * keys sees, so an account could put a file on an object of another organisation, move a file off a closed ticket,
 * or overwrite it where it was (review 2026-11-27, R27-RT-2).
 *
 * Reading is not concerned: an attachment is searched, read and fetched like any object the account may read.
 *
 * @api
 * @since 2.2.0
 */
final class AttachmentReservation
{
	/** iTop's own attachment class, from the module that may or may not be installed. Its subclasses are covered. */
	private const ROOT = 'Attachment';

	/**
	 * Whether $sClass holds attached files, and so is not created or changed by a tool that writes objects.
	 *
	 * @since 2.2.0
	 */
	public static function IsReserved(string $sClass): bool
	{
		return strcasecmp($sClass, self::ROOT) === 0 || is_a($sClass, self::ROOT, true);
	}

	/**
	 * The refusal, naming how a file is added and removed, and only the ways this connection serves (a text that sends a
	 * model to a tool it was not given sends it nowhere). The check that decides the refusal stays in each tool's own
	 * source (ADR 0014); this words it.
	 *
	 * @since 2.2.0
	 */
	public static function Refusal(string $sClass): string
	{
		$aWays = [];
		if (ServedAccess::Serves('core_object_attach')) {
			$aWays[] = 'add a file to an object with core_object_attach (leave att_code out)';
		}
		if (ServedAccess::Serves('core_object_delete')) {
			$aWays[] = 'remove one with core_object_delete';
		}

		return sprintf('Class \'%s\' holds the files attached to objects, and an attachment is not created or changed as an object', $sClass)
			.($aWays === [] ? '.' : ': '.implode(', and ', $aWays).'.');
	}
}
