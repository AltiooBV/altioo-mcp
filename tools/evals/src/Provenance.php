<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\McpEvals;

/**
 * Every object the final answer names was read in that run: a ticket-style ref, or a friendly
 * name the instance holds, has to appear in a server tool's result or in the user's own prompt
 * (ADR 0008, Amendment 1). The instructions and the tool search are not sources.
 *
 * It cannot see a name the instance does not hold and that is not ref-shaped: an invented person
 * passes. A person still reads the answer.
 *
 * @internal
 */
final class Provenance
{
	private const REF = '/\b[A-Z]{1,2}-\d{5,}\b/';

	/**
	 * @param array<int, array{text: string, isError: bool, arguments: array<string, mixed>}> $aResults
	 * @param array<int, string> $aKnownNames Friendly names that exist on the instance.
	 *
	 * @return array<int, string> One line per unsourced mention.
	 */
	public static function Check(string $sAnswer, string $sPrompt, array $aResults, array $aKnownNames = []): array
	{
		$aSources = [self::Plain($sPrompt)];
		foreach ($aResults as $aResult) {
			$sText = self::Plain($aResult['text']);
			if ($aResult['isError']) {
				// A refusal that quotes what was sent ("R-999999 not found") must not source it.
				array_walk_recursive($aResult['arguments'], static function (mixed $mValue) use (&$sText): void {
					if (is_string($mValue) && $mValue !== '') {
						$sText = str_ireplace($mValue, ' ', $sText);
					}
				});
			}
			$aSources[] = $sText;
		}
		$sSources = implode("\n", $aSources);
		$sAnswer = self::Plain($sAnswer);

		preg_match_all(self::REF, $sAnswer, $aMatches);
		$aMentions = $aMatches[0];
		foreach ($aKnownNames as $sName) {
			if (mb_strlen($sName) >= 4 && self::Mentions($sAnswer, $sName)) {
				$aMentions[] = $sName;
			}
		}

		$aFailures = [];
		foreach (array_unique($aMentions) as $sMention) {
			if (!self::Mentions($sSources, $sMention)) {
				$aFailures[] = "provenance: the answer names '{$sMention}', which no tool result of this run holds";
			}
		}

		return $aFailures;
	}

	private static function Mentions(string $sText, string $sNeedle): bool
	{
		return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($sNeedle, '/').'(?![\p{L}\p{N}])/iu', $sText) === 1;
	}

	/** JSON and HTML escapes undone, so a name reads the same on both sides. */
	private static function Plain(string $sText): string
	{
		$sText = (string)preg_replace_callback(
			'/(?:\\\\u[0-9a-fA-F]{4})+/',
			static fn (array $a): string => (string)(json_decode('"'.$a[0].'"') ?? $a[0]),
			$sText
		);

		return html_entity_decode(str_replace(['\\/', '\\"'], ['/', '"'], $sText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}
