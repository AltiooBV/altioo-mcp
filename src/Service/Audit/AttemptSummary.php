<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Audit;

use Altioo\iTop\Extension\MCP\Api\ChangeTracking;
use Altioo\iTop\Extension\MCP\Helper\ObjectId;

/**
 * What a refused write was aimed at, for its audit row (review 2026-12-09, R30-2).
 *
 * A write refused before it began leaves no change and no summary, and its row said only the tool and `error`: an
 * administrator reading the trail could not tell an attempt on the admin's own token from one on a ticket, nor read
 * the reason the caller gave. The controller reads both from the call's own arguments, once the call has been refused,
 * and writes them on the row: the targeted class and ids, and the comment, cleaned to one line as on a real write
 * ({@see ChangeTracking::LineOf()}).
 *
 * **Class and id only, never a value and never a name**, as {@see ReadSummary} does. **Nothing an operator excluded is
 * named** (doc/adr/0012): a class this account is not served is left out, as is anything that is not a class of the
 * datamodel, so the column holds only what the server validated and no text of the caller's. No attribute code is
 * ever recorded. Nothing goes to `CMDBChange.userinfo` (doc/adr/0009): the row is the audit table's own.
 *
 * @internal
 * @since 2.2.0
 */
final class AttemptSummary
{
	/** Ids read from one call: a bulk call is capped at 100, and what the row says is cut to {@see ReadSummary::MAX_PER_CLASS} anyway. */
	private const MAX_IDS = 200;

	/** @var array<string, array<int, true>> The rows a bulk call reported as refused, by class, for the request. */
	private static array $aRefusedRows = [];

	/** Rows a bulk call reported, and how many of them were refused (R31-1). */
	private static int $iRowsReported = 0;
	private static int $iRowsRefused = 0;

	/**
	 * The class and ids a call's arguments named, as sent: nothing is checked here, so the caller (the controller, which
	 * may ask what this account is served, doc/adr/0012) decides whether to record them.
	 *
	 * @param string|null $sRequestParams The `params` of the tools/call request, as JSON.
	 *
	 * @return array{class: string|null, ids: array<int, true>} The ids are positive numbers, in the order sent, at most {@see MAX_IDS}.
	 */
	public static function Named(?string $sRequestParams): array
	{
		$aArguments = self::arguments($sRequestParams);
		$sClass = $aArguments['class'] ?? null;

		$aIds = [];
		$mIds = array_key_exists('ids', $aArguments) ? $aArguments['ids'] : ($aArguments['id'] ?? null);
		foreach (is_array($mIds) ? array_slice($mIds, 0, self::MAX_IDS) : [$mIds] as $mId) {
			$iId = is_int($mId) || is_string($mId) ? ObjectId::Normalise($mId) : null;
			if ($iId !== null) {
				$aIds[$iId] = true;
			}
		}

		return ['class' => is_string($sClass) ? $sClass : null, 'ids' => $aIds];
	}

	/**
	 * The line for the row: `UserRequest: 15` or `UserRequest: 12, 15 (+41 more)`, and the class alone for a call that
	 * named no object (a create).
	 *
	 * @param array<int, true> $aIds As {@see Named()} answers.
	 */
	public static function Line(string $sClass, array $aIds): string
	{
		return $aIds === [] ? $sClass : ReadSummary::ComposeFrom([$sClass => $aIds]);
	}

	/**
	 * Records what a bulk call reported: the class, and the id of each row it refused (null for a row that had none, a
	 * create). The call itself was served, so nothing else would say that rows were turned away (review 2026-12-09,
	 * R31-1). Called from `AbstractBulkTool::report()`, so a pack's bulk tool is covered; the controller reads it back.
	 *
	 * Ids only, never a message: a refusal's text can quote a value or a name.
	 *
	 * @param array<int, array<string, mixed>> $aOutcomes The entries of the report, as `AbstractBulkTool::outcome()` builds them.
	 */
	public static function NoteRows(string $sClass, array $aOutcomes): void
	{
		foreach ($aOutcomes as $aOutcome) {
			self::$iRowsReported++;
			if (($aOutcome['status'] ?? null) === 'ok') {
				continue;
			}
			self::$iRowsRefused++;
			self::$aRefusedRows[$sClass] ??= [];
			$mId = $aOutcome['id'] ?? null;
			$iId = is_int($mId) || is_string($mId) ? ObjectId::Normalise($mId) : null;
			if ($iId !== null && count(self::$aRefusedRows[$sClass]) < self::MAX_IDS) {
				self::$aRefusedRows[$sClass][$iId] = true;
			}
		}
	}

	/**
	 * The class and refused ids of a bulk call that reported rows, or null when none was refused.
	 *
	 * @return array{class: string, ids: array<int, true>}|null
	 *
	 * @internal Read by the controller for the audit row.
	 */
	public static function RefusedRows(): ?array
	{
		$sClass = array_key_first(self::$aRefusedRows);

		return $sClass === null ? null : ['class' => (string)$sClass, 'ids' => self::$aRefusedRows[$sClass]];
	}

	/**
	 * Whether a bulk call reported rows and refused every one: the call was served and did nothing, which its row
	 * must not call a success.
	 *
	 * @internal Read by the controller for the audit row.
	 */
	public static function EveryRowRefused(): bool
	{
		return self::$iRowsReported > 0 && self::$iRowsRefused === self::$iRowsReported;
	}

	/**
	 * @internal Request state, cleared by Service\Server\RequestScope with the other summaries.
	 */
	public static function Forget(): void
	{
		self::$aRefusedRows = [];
		self::$iRowsReported = 0;
		self::$iRowsRefused = 0;
	}

	/**
	 * The comment the call carried, as one line cut to the audit column, or null.
	 *
	 * @param string|null $sRequestParams The `params` of the tools/call request, as JSON.
	 */
	public static function Comment(?string $sRequestParams): ?string
	{
		$mComment = self::arguments($sRequestParams)['comment'] ?? null;

		return is_string($mComment) ? ChangeTracking::LineOf($mComment) : null;
	}

	/** @return array<string, mixed> */
	private static function arguments(?string $sRequestParams): array
	{
		if ($sRequestParams === null || $sRequestParams === '') {
			return [];
		}
		try {
			$mParams = json_decode($sRequestParams, true, 32, JSON_THROW_ON_ERROR);
		} catch (\Throwable $e) {
			return [];
		}
		$mArguments = is_array($mParams) ? ($mParams['arguments'] ?? null) : null;

		return is_array($mArguments) ? $mArguments : [];
	}
}
