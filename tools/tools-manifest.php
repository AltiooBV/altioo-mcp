#!/usr/bin/env php
<?php
/**
 * The MCP definition of every core tool this release carries, as one sorted
 * JSON document, each with its own SHA-256.
 *
 * What it is for: a client that pins the tool definitions it is served (MCP
 * "tool pinning", OWASP MCP03 "rug pull") needs something to pin against, and
 * an operator needs to tell what a release changed in what models are told.
 * Run it on two releases and diff the output; run it on a release and compare
 * the hash of a tool with the hash of what a connection returns.
 *
 * Each definition is the object `tools/list` serves, member for member: a key the server omits
 * (an `outputSchema` a tool does not declare) is omitted here, not stored as null, so the digest
 * of a tool taken exactly as a connection returns it, run through the `digest` recipe below, is
 * the digest printed here.
 *
 * Needs no iTop, no database and no network: the tools are plain classes and
 * the unit suite (ContextBudgetTest) instantiates them the same way. Needs
 * vendor/ (the MCP SDK's ToolAnnotations), so `composer install` first.
 *
 * What it is not: a copy of `tools/list` on a live connection. That list is a
 * subset, filtered per caller - token scope, toolsets, mcp_disabled_tools,
 * portal mode, excluded classes - and the descriptions of some tools differ in
 * portal mode. This is the console-mode definition, in English: titles are the
 * code's own literal, not a dictionary entry in the caller's language. The
 * README says the same where the release assets are listed.
 *
 * One definition is not the live one even in console mode:
 * core_object_apply_stimulus ends its description with the transition labels
 * the account may apply, in the instance's own words (ADR 0028, Amendment 1),
 * and this script has no instance to read them from. Every other description
 * is the same text on every instance, and its hash is the hash of what a
 * console connection returns.
 *
 * Deterministic on purpose: no timestamp, keys sorted at every depth (lists
 * keep their order), tools sorted by name, so the same tree produces the same
 * bytes and a diff means a definition changed.
 *
 * Usage: php tools/tools-manifest.php [> tools-manifest.json]
 *
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

use Mcp\Schema\Tool;

$sRoot = dirname(__DIR__);

if (!is_file($sRoot.'/vendor/autoload.php')) {
	fwrite(STDERR, "vendor/ is missing: run composer install first\n");
	exit(2);
}
require $sRoot.'/vendor/autoload.php';

/**
 * Keys sorted at every depth; a list (0..n-1 keys) keeps its order, since
 * "required" and "enum" are ordered by whoever wrote them and re-sorting would
 * hide a reordering a model could notice.
 */
function normalise(mixed $mValue): mixed
{
	if ($mValue instanceof JsonSerializable) {
		$mValue = $mValue->jsonSerialize();
	}
	if (!is_array($mValue)) {
		return $mValue;
	}
	$mValue = array_map('normalise', $mValue);
	if (!array_is_list($mValue)) {
		ksort($mValue, SORT_STRING);
	}

	return $mValue;
}

function canonical(mixed $mValue): string
{
	return json_encode(
		normalise($mValue),
		JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
	);
}

$sVersion = '';
if (preg_match('#<version>(.*?)</version>#', (string)file_get_contents($sRoot.'/extension.xml'), $aMatch) === 1) {
	$sVersion = $aMatch[1];
}

$aTools = [];
foreach (glob($sRoot.'/src/Core/Tools/*.php') ?: [] as $sFile) {
	$sShort = basename($sFile, '.php');
	if (str_starts_with($sShort, 'Abstract')) {
		continue;
	}
	$sClass = 'Altioo\\iTop\\Extension\\MCP\\Core\\Tools\\'.$sShort;
	$oTool = new $sClass();

	// The definition as tools/list serves it: the SDK's own Tool, built from the same arguments
	// MCPService::registerTools() hands the SDK, serialised by the SDK. A member that is null is
	// not there (an outputSchema, icons, _meta), and the schemas are the SDK's normalised ones.
	// Written by hand, the manifest stored "outputSchema": null for fourteen tools that the
	// server never sends, so the hash of a tool exactly as served matched none of them (R29-3).
	$aDefinition = normalise(new Tool(
		name: $oTool->getQualifiedName(),
		title: $oTool->getTitle(),
		inputSchema: $oTool->getInputSchema(),
		description: $oTool->getDescription(),
		annotations: $oTool->getAnnotations(),
		icons: $oTool->getIcons(),
		meta: $oTool->getMeta(),
		outputSchema: $oTool->getOutputSchema(),
	));

	$aTools[$aDefinition['name']] = [
		'sha256'     => hash('sha256', canonical($aDefinition)),
		'definition' => $aDefinition,
	];
}
ksort($aTools, SORT_STRING);

$aManifest = [
	'extension' => 'altioo-mcp',
	'version'   => $sVersion,
	'mode'      => 'console',
	// What the per-tool digests are over, so a client can recompute one.
	'digest'    => 'sha256 of the definition member, JSON-encoded with keys sorted at every depth (lists keep their order), unescaped slashes and unicode, no whitespace (decode as objects, not arrays: an empty object must stay {}). The definition is the tool as tools/list serves it: take the tool object from a connection, sort its keys the same way and the same digest comes out',
	'tools'     => $aTools,
];

echo json_encode(
	$aManifest,
	JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
), "\n";
