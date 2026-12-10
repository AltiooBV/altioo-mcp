<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Api\Testing;

use Altioo\iTop\Extension\MCP\Api\AbstractMCPPrompt;
use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;
use Altioo\iTop\Extension\MCP\Helper\CoreElement;
use Altioo\iTop\Extension\MCP\Service\Access\ObjectAccess;
use Altioo\iTop\Extension\MCP\Service\Audit\WriteSummary;
use Altioo\iTop\Extension\MCP\Service\Rights\AccessPolicy;
use Altioo\iTop\Extension\MCP\Service\Write\DeletionCascade;
use Altioo\iTop\Extension\MCP\Service\Write\DryRun;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Everything wrong with an element, for a pack to assert in its own suite.
 *
 * # Why this ships in the production autoload
 *
 * The obvious place for test support is `tests/`, under `autoload-dev`. That
 * is where this module's own contract tests live, and it is the wrong place
 * for the part a downstream pack needs: `autoload-dev` is absent from a
 * production dump, `tests/` is one of the paths iTop's discovery ignores, and
 * a pack that installed this module as an iTop module - which is how it is
 * installed - never ran `composer install --dev` against it and so has no
 * PHPUnit and no dev autoloader to reach into.
 *
 * So the rule this file keeps is narrower than "no tests in production": it is
 * that **nothing here may reference a dev dependency**. There is no PHPUnit
 * import, no assertion, no TestCase - failures are returned as strings and the
 * caller decides what to do with them. A pack asserts them through whatever
 * test framework it already has:
 *
 * ```php
 * self::assertSame([], ElementContract::Violations(new TicketAddLogEntry()));
 * ```
 *
 * That leaves no reason to hide this behind a mode, an environment flag or a
 * separate package. The class is not referenced by any code path that serves a
 * request, and the autoloader is a classmap, so an instance that never calls it
 * never reads the file: shipping it costs the few KB it occupies on disk and
 * nothing at runtime. A mode would cost more than that to build and would take
 * the checker away from the one audience it exists for.
 *
 * # What it reports
 *
 * Two kinds of finding, deliberately in one list because a pack author wants
 * one answer rather than a taxonomy:
 *
 *  - **Refusals** - what {@see MCPRegistry::Check()} throws on. The element
 *    would not register at all, and the endpoint would log it and move on
 *    without it. Same rules, same wording as at boot, because they *are* the
 *    boot rules rather than a copy.
 *  - **Warnings** - what registers cleanly and then disappoints. A tool with
 *    no annotations is the one that costs people an afternoon: it registers,
 *    it works for an administrator, and it is withheld from every scoped token
 *    and from any instance running with mcp_capabilities. The registry cannot
 *    refuse it - an unannotated tool is legal, and is merely graded at the
 *    harshest grade - so it is reported here instead. The portal check is
 *    one too, and for the same reason: an element declaring PortalAware whose
 *    source never calls ObjectAccess::Current() registers cleanly, and is
 *    served to portal users only if the operator lists it (ADR 0017), so it
 *    is the author who has to be told, not the registry that can refuse. Only
 *    this module's own elements, files under its src/Core/, are exempt from
 *    it; a class declared in the Core\ namespace by a pack is not.
 *
 * @api
 * @since 1.0.0
 */
final class ElementContract
{
	/**
	 * Named, not imported: Api\ may not import Service\Portal (ADR 0015), and
	 * both names are public contract, so they cannot move without a major.
	 */
	private const PORTAL_AWARE = 'Altioo\\iTop\\Extension\\MCP\\Service\\Portal\\PortalAware';

	/** Prefix marking a finding that stops the element registering. */
	public const REFUSAL = 'refused: ';

	/** Prefix marking a finding that registers but behaves surprisingly. */
	public const WARNING = 'warning: ';

	/**
	 * Every contract failure of one element, most severe first.
	 *
	 * An empty list is the passing case, which is what makes this usable as a
	 * one-line assertion. A refusal is reported alone: the element does not
	 * register, so what its annotations would have graded it as is not yet a
	 * question worth answering.
	 *
	 * @return array<int, string>
	 *
	 * @since 1.0.0
	 */
	public static function Violations(object $oElement): array
	{
		try {
			MCPRegistry::Check($oElement);
		} catch (Throwable $e) {
			return [self::REFUSAL.$e->getMessage()];
		}

		return self::warnings($oElement);
	}

	/**
	 * The same, over everything a provider registers.
	 *
	 * Keyed by class name so a failing assertion names the element rather than
	 * an offset into a list. Elements that pass are dropped, so the passing
	 * case is again an empty array.
	 *
	 * @param iterable<object> $aElements
	 *
	 * @return array<string, array<int, string>>
	 *
	 * @since 1.0.0
	 */
	public static function ViolationsOfAll(iterable $aElements): array
	{
		$aFindings = [];

		foreach ($aElements as $oElement) {
			$aViolations = self::Violations($oElement);
			if (!empty($aViolations)) {
				$aFindings[get_class($oElement)] = $aViolations;
			}
		}

		return $aFindings;
	}

	/**
	 * What registers and then behaves in a way its author did not intend.
	 *
	 * @return array<int, string>
	 */
	private static function warnings(object $oElement): array
	{
		$aWarnings = [];

		if ($oElement instanceof AbstractMCPTool) {
			$aWarnings = array_merge($aWarnings, self::toolWarnings($oElement));
		}

		if (is_a($oElement, self::PORTAL_AWARE) && !CoreElement::IsOwn($oElement) && !self::asksStatic($oElement, ObjectAccess::class, 'Current')) {
			$aWarnings[] = self::WARNING.sprintf(
				'%s declares PortalAware but its own source (nor that of its parent classes outside this module) never calls ObjectAccess::Current(). In portal mode answer through ObjectAccess::Current() (Readable, Bounded, Hides, RefusalToSet and the other RefusalTo...) for every object read or written, never UserRights alone, which grants a portal user the whole CMDB. The operator must also list the element in mcp_portal_extensions before portal mode serves it.',
				get_class($oElement)
			);
		}

		if (!CoreElement::IsOwn($oElement)) {
			$aWarnings = array_merge($aWarnings, self::sdkNameWarnings($oElement));
		}

		$sDescription = method_exists($oElement, 'getDescription') ? $oElement->getDescription() : null;
		if (!$oElement instanceof AbstractMCPTool && (!is_string($sDescription) || trim($sDescription) === '')) {
			// Only tools have this refused outright, because only a tool is
			// chosen by a model off its description. It is still the text a
			// person reads in a client's resource list.
			$aWarnings[] = self::WARNING.'getDescription() is empty. It is what a client shows next to this element.';
		}

		return $aWarnings;
	}

	/**
	 * @return array<int, string>
	 */
	private static function toolWarnings(AbstractMCPTool $oTool): array
	{
		$aWarnings = [];

		$oAnnotations = $oTool->getAnnotations();
		if ($oAnnotations === null) {
			$aWarnings[] = self::WARNING.sprintf(
				'getAnnotations() returns null, so "%s" is graded "%s" - the harshest grade. It will be withheld from every token scoped MCP-read or MCP-write, and from any instance running with mcp_capabilities. Declare ToolAnnotations with readOnlyHint / destructiveHint.',
				$oTool->getQualifiedName(),
				AccessPolicy::CAPABILITY_DELETE
			);
		}

		// The advisory scope is enforced by the tool, not around it: a token scoped MCP-advisory is served
		// every write tool its grade reaches, and what keeps it from writing is DryRun::Simulated() turning
		// the call into a rehearsal (review 2026-11-18, PA-1). A write-graded tool of a pack that never
		// calls it commits for an advisory credential whatever `simulate` says.
		if ($oAnnotations !== null && $oAnnotations->readOnlyHint !== true
			&& !CoreElement::IsOwn($oTool) && !self::asksStatic($oTool, DryRun::class, 'Simulated')) {
			$aWarnings[] = self::WARNING.sprintf(
				'"%s" writes (it is not read-only) but its own source - nor that of its parent classes outside this module - never calls DryRun::Simulated(). A token scoped MCP-advisory is served this tool and must only ever rehearse: DryRun::Simulated($simulate) is the one place that makes it so, so without it the tool commits for an advisory credential whatever the caller sent. Call it first in execute() and use its answer instead of the argument, and ask WriteCap::RefusalFor() before a real write.',
				$oTool->getQualifiedName()
			);
		}

		// A write iTop keeps no history of (Attachment, KeyValueStore, InlineImage, a user's preferences, an attribute it is told not
		// to track) is counted, listed and held to the write cap only when the tool says it committed it through WriteSummary
		// (ADR 0019, Amendment 1). Nothing static can tell which classes a tool writes, so every write tool says what it wrote, as
		// every core one does; for a class iTop does track it counts nothing twice. A tool that writes no iTop object at all
		// says so with WriteSummary::NoteNothing().
		if ($oAnnotations !== null && $oAnnotations->readOnlyHint !== true && !CoreElement::IsOwn($oTool) && !self::saysWhatItWrote($oTool)) {
			$aWarnings[] = self::WARNING.sprintf(
				'"%s" writes (it is not read-only) but its own source - nor that of its parent classes outside this module - never calls WriteSummary::Note(), NoteUpdate() or NoteDeletion() (or NoteNothing(), for a tool that writes no iTop object). iTop keeps no history of some writes (Attachment, KeyValueStore, InlineImage, a user\'s preferences, an attribute it is told not to track), so the audit row, core_my_activity and the mcp_max_writes_per_hour cap count them only when the tool says what it committed, once it has (never for a dry run). For a class iTop does track it counts nothing twice. See doc/extending.md, "What iTop keeps no history of".',
				$oTool->getQualifiedName()
			);
		}

		// iTop's attachments module removes the files of a host object that goes, outside the deletion plan. A tool that deletes
		// says so beside the plan and refuses when this channel cannot serve them, which both come from DeletionCascade::PlanAttachments()
		// asked before the write (ADR 0026, Amendment 3; review 2026-12-09, R31-PA-1). A tool graded as a delete that never asks reports
		// fewer files than iTop removes. One that deletes nothing hosted passes the plan it has, or null, to the same method.
		if ($oAnnotations !== null
			&& AccessPolicy::CapabilityOf($oAnnotations->readOnlyHint, $oAnnotations->destructiveHint) === AccessPolicy::CAPABILITY_DELETE
			&& !CoreElement::IsOwn($oTool) && !self::asksStatic($oTool, DeletionCascade::class, 'PlanAttachments')) {
			$aWarnings[] = self::WARNING.sprintf(
				'"%s" is graded as a delete but its own source - nor that of its parent classes outside this module - never calls DeletionCascade::PlanAttachments(). iTop removes the files of an object it deletes, outside the deletion plan, so a tool that never asks reports fewer files than are removed and does not refuse when Attachment is excluded on this channel. Call DeletionCascade::PlanAttachments($oPlan, "Class::id") after CheckDeletionRights() and before the write, pass its answer to SerializeDeletionPlan() and to NoteAttachmentsRemoved() after it (a tool that deletes nothing that can host a file passes its plan, or null). See doc/extending.md, "Attachments".',
				$oTool->getQualifiedName()
			);
		}

		// SDK 0.10 keeps the JSON types of the arguments: a nested object reaches a parameter typed array as an array at every
		// level, but one typed mixed, object, \stdClass or not at all as a \stdClass. A check written for 0.9, an is_array() on
		// the value or on anything inside it, then passes an object by instead of refusing it.
		$aLoose = self::parametersThatReceiveObjects($oTool);
		if ($aLoose !== []) {
			$aWarnings[] = self::WARNING.sprintf(
				'execute() of "%s" takes %s with no scalar or array type. A nested JSON object reaches such a parameter as a \stdClass, not as an array, so an is_array() check on it, or on anything inside it, lets the value through unexamined. Declare it array (the SDK then hands arrays at every level) or handle \stdClass as well.',
				$oTool->getQualifiedName(),
				implode(', ', array_map(static fn (string $sName): string => '$'.$sName, $aLoose))
			);
		}

		$aOutputSchema = $oTool->getOutputSchema();
		if ($aOutputSchema !== null && ($aOutputSchema['type'] ?? null) !== 'object') {
			$aWarnings[] = self::WARNING.'getOutputSchema() is not a JSON Schema of type "object", so a client validating structured content against it will reject every result.';
		}

		// getToolset() defaulting to the namespace is deliberately not reported.
		// It is the documented default and the right answer for a pack with
		// four tools in it, so warning about it would make the passing case
		// non-empty for a well-written pack - which would cost the one-line
		// assertion this class exists to support.

		return $aWarnings;
	}

	/** Whether the tool's own code, or a parent's outside this module, calls one of the ways to say what a write committed, or that it wrote no object. */
	private static function saysWhatItWrote(AbstractMCPTool $oTool): bool
	{
		foreach (['Note', 'NoteUpdate', 'NoteDeletion', 'NoteNothing'] as $sMethod) {
			if (self::asksStatic($oTool, WriteSummary::class, $sMethod)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What a pack's source says about the SDK's exceptions: the names `mcp/sdk` 0.9 gave them, which are aliases until
	 * 3.0, and a `new` of the SDK's own class where the module's `ToolRefusal::Because()` is the way
	 * (doc/adr/0024-the-pack-contract-names-this-modules-exceptions.md). Only the pack's code counts: the element's class and
	 * the parents of it that are not this module's. Read from the PHP tokens, so a comment or a string naming one does not.
	 *
	 * @return array<int, string>
	 */
	private static function sdkNameWarnings(object $oElement): array
	{
		$aOld = [];
		$aThrown = [];
		for ($oClass = new ReflectionClass($oElement); $oClass !== false; $oClass = $oClass->getParentClass()) {
			$sFile = $oClass->getFileName();
			if ($sFile === false || CoreElement::IsOwn($oClass->getName())) {
				continue;
			}
			$sCode = @file_get_contents($sFile);
			if ($sCode === false) {
				continue;
			}
			[$aFoundOld, $aFoundThrown] = self::sdkExceptionNames($sCode);
			$aOld = array_merge($aOld, $aFoundOld);
			$aThrown = array_merge($aThrown, $aFoundThrown);
		}

		$aWarnings = [];
		if ($aOld !== []) {
			$aWarnings[] = self::WARNING.sprintf(
				'%s names the SDK\'s 0.9 exception %s. SDK 0.10 moved them to Mcp\\Server\\Exception\\ and the module keeps the old names working as aliases, until 3.0. Throw ToolRefusal::Because() or ResourceRefusal::Because() (Api\\), and where a catch is needed ask ToolRefusal::Is().',
				get_class($oElement),
				implode(', ', array_map(static fn (string $sName): string => '"'.$sName.'"', array_values(array_unique($aOld))))
			);
		}
		if ($aThrown !== []) {
			$aWarnings[] = self::WARNING.sprintf(
				'%s throws the SDK\'s own %s directly. The SDK has moved that class once already and says it is being split into packages: throw ToolRefusal::Because() (or ResourceRefusal::Because()) from Api\\, which returns the same exception and is the one place that names it.',
				get_class($oElement),
				implode(', ', array_map(static fn (string $sName): string => '"'.$sName.'"', array_values(array_unique($aThrown))))
			);
		}

		return $aWarnings;
	}

	/**
	 * @internal Reads one source text.
	 *
	 * @return array{0: array<int, string>, 1: array<int, string>} The 0.9 names it mentions, and the SDK classes it `new`s.
	 */
	private static function sdkExceptionNames(string $sCode): array
	{
		try {
			$aAll = PhpToken::tokenize($sCode, TOKEN_PARSE);
		} catch (Throwable) {
			return [[], []];
		}

		$aTokens = array_values(array_filter(
			$aAll,
			static fn (PhpToken $oToken): bool => !in_array($oToken->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG], true)
		));
		$aOld = [];
		$aImports = [];
		$iCount = count($aTokens);

		for ($i = 0; $i < $iCount; $i++) {
			$oToken = $aTokens[$i];

			if (in_array($oToken->id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
				$sName = ltrim($oToken->text, '\\');
				if ($sName === 'Mcp\\Exception' || str_starts_with($sName, 'Mcp\\Exception\\')) {
					$aOld[] = $sName;
				}
			}

			// use A\B\C [as D]; - the simple form, which is how a pack imports a class.
			if ($oToken->id === T_USE && isset($aTokens[$i + 1]) && $aTokens[$i + 1]->id === T_NAME_QUALIFIED) {
				$sFull = $aTokens[$i + 1]->text;
				$sShort = substr($sFull, (int)strrpos($sFull, '\\') + 1);
				if (isset($aTokens[$i + 2]) && $aTokens[$i + 2]->id === T_AS && isset($aTokens[$i + 3])) {
					$sShort = $aTokens[$i + 3]->text;
				}
				$aImports[$sShort] = $sFull;
			}
		}

		$aThrown = [];
		for ($i = 0; $i + 1 < $iCount; $i++) {
			if ($aTokens[$i]->id !== T_NEW) {
				continue;
			}
			$oName = $aTokens[$i + 1];
			if ($oName->id === T_NAME_FULLY_QUALIFIED) {
				$sResolved = ltrim($oName->text, '\\');
			} else {
				$sResolved = $aImports[$oName->text] ?? '';
			}
			if (in_array($sResolved, ['Mcp\\Server\\Exception\\ToolCallException', 'Mcp\\Server\\Exception\\ResourceReadException'], true)) {
				$aThrown[] = $sResolved;
			}
		}

		return [$aOld, $aThrown];
	}

	/**
	 * The parameters of a tool's execute() that are not typed as a scalar or an array: untyped, mixed, object, \stdClass, or a
	 * union that holds one of them. An execute() that cannot be read is not this check's to report.
	 *
	 * @return array<int, string> Their names.
	 */
	private static function parametersThatReceiveObjects(AbstractMCPTool $oTool): array
	{
		try {
			$aParameters = (new ReflectionMethod($oTool, 'execute'))->getParameters();
		} catch (\ReflectionException) {
			return [];
		}

		$aLoose = [];
		foreach ($aParameters as $oParameter) {
			$oType = $oParameter->getType();
			$aMembers = $oType instanceof \ReflectionUnionType ? $oType->getTypes() : [$oType];
			foreach ($aMembers as $oMember) {
				$sName = $oMember instanceof \ReflectionNamedType ? ltrim($oMember->getName(), '\\') : null;
				if ($oMember === null || in_array($sName, ['mixed', 'object', 'stdClass'], true)) {
					$aLoose[] = $oParameter->getName();
					break;
				}
			}
		}

		return $aLoose;
	}

	/**
	 * Whether the pack's own source calls ObjectAccess::Current() in code: the
	 * element's class and those of its parents that are not this module's.
	 *
	 * A core parent is skipped, so a subclass of a core tool is not satisfied by
	 * what its parent does (every core portal tool asks): only the pack's code
	 * counts. The one exception is the subclass that does not replace the
	 * method that answers (execute(), read() or get()): it runs core's code,
	 * which asks, so it passes.
	 *
	 * Read from the PHP tokens, so a comment, docblock or string naming the
	 * call does not count, and the class is resolved through the file's `use`
	 * lines. Necessary, not sufficient: it catches the element that never
	 * asks, not the one that asks and ignores the answer.
	 */
	private static function asksStatic(object $oElement, string $sTargetClass, string $sTargetMethod): bool
	{
		$sHandler = $oElement instanceof AbstractMCPTool ? 'execute' : ($oElement instanceof AbstractMCPPrompt ? 'get' : 'read');
		if (method_exists($oElement, $sHandler)
			&& CoreElement::IsOwn((new ReflectionMethod($oElement, $sHandler))->getDeclaringClass()->getName())) {
			return true;
		}

		for ($oClass = new ReflectionClass($oElement); $oClass !== false; $oClass = $oClass->getParentClass()) {
			$sFile = $oClass->getFileName();
			if ($sFile === false || CoreElement::IsOwn($oClass->getName())) {
				continue;
			}
			$sCode = @file_get_contents($sFile);
			if ($sCode !== false && self::callsStatic($sCode, $sTargetClass, $sTargetMethod)) {
				return true;
			}
		}

		return false;
	}

	/** @internal Reads one source text: whether it calls `Class::Method()` for the class and method given. */
	private static function callsStatic(string $sCode, string $sTargetClass, string $sTargetMethod): bool
	{
		try {
			$aAll = PhpToken::tokenize($sCode, TOKEN_PARSE);
		} catch (Throwable) {
			return false;
		}

		$aTokens = array_values(array_filter(
			$aAll,
			static fn (PhpToken $oToken): bool => !in_array($oToken->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG], true)
		));
		$aNames = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
		$sNamespace = '';
		$aImports = [];
		$iCount = count($aTokens);

		for ($i = 0; $i < $iCount; $i++) {
			$oToken = $aTokens[$i];

			if ($oToken->id === T_NAMESPACE && isset($aTokens[$i + 1]) && in_array($aTokens[$i + 1]->id, $aNames, true)) {
				$sNamespace = $aTokens[$i + 1]->text;
				continue;
			}

			if (in_array($oToken->id, [T_CLASS, T_TRAIT, T_INTERFACE], true) && ($i === 0 || $aTokens[$i - 1]->id !== T_DOUBLE_COLON)) {
				break;
			}

			if ($oToken->id !== T_USE) {
				continue;
			}

			// use A\B [as C], D\E; and the group form use A\{B, C as D};
			$sPrefix = '';
			$sName = '';
			for ($i++; $i < $iCount && $aTokens[$i]->text !== ';'; $i++) {
				$sText = $aTokens[$i]->text;
				if ($aTokens[$i]->id === T_FUNCTION || $aTokens[$i]->id === T_CONST) {
					$sName = '';
					while ($i < $iCount && $aTokens[$i]->text !== ';') {
						$i++;
					}
					break;
				}
				if (in_array($aTokens[$i]->id, $aNames, true)) {
					$sName = ltrim($sText, '\\');
					$sAlias = substr($sName, (int)strrpos('\\'.$sName, '\\'));
					if (isset($aTokens[$i + 1]) && $aTokens[$i + 1]->id === T_AS && isset($aTokens[$i + 2])) {
						$sAlias = $aTokens[$i + 2]->text;
						$i += 2;
					}
					$aImports[strtolower($sAlias)] = $sPrefix.$sName;
				} elseif ($sText === '{') {
					$sPrefix = $sName.'\\';
					if (str_ends_with($sPrefix, '\\\\')) {
						$sPrefix = substr($sPrefix, 0, -1);
					}
				}
			}
		}

		$sTarget = strtolower($sTargetClass);
		for ($i = 0; $i + 3 < $iCount; $i++) {
			$oName = $aTokens[$i];
			if (!in_array($oName->id, $aNames, true) || $aTokens[$i + 1]->id !== T_DOUBLE_COLON || strtolower($aTokens[$i + 2]->text) !== strtolower($sTargetMethod) || $aTokens[$i + 3]->text !== '(') {
				continue;
			}
			if ($i > 0 && in_array($aTokens[$i - 1]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_NEW], true)) {
				continue;
			}

			$sText = $oName->text;
			if ($oName->id === T_NAME_FULLY_QUALIFIED) {
				$sResolved = ltrim($sText, '\\');
			} else {
				$iSlash = strpos($sText, '\\');
				$sFirst = strtolower($iSlash === false ? $sText : substr($sText, 0, $iSlash));
				$sResolved = isset($aImports[$sFirst])
					? $aImports[$sFirst].($iSlash === false ? '' : substr($sText, $iSlash))
					: ($sNamespace === '' ? '' : $sNamespace.'\\').$sText;
			}

			if (strtolower($sResolved) === $sTarget) {
				return true;
			}
		}

		return false;
	}
}
