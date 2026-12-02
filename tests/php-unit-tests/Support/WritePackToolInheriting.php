<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Support;

/**
 * A pack's tool that writes and replaces nothing of its parent's execute(), which says what it wrote: the parent is the pack's,
 * outside this module, so it counts.
 */
class WritePackToolInheriting extends WritePackToolSimulating
{
}
