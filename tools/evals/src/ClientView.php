<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\McpEvals;

/**
 * What the model is given. "full" is every description, schema and the whole instructions.
 * "names-first" is what a client that defers tools shows (ADR 0008, Amendment 1): the tool
 * names, the instructions cut at 2,000 characters, and one search tool of the harness's own,
 * which answers the descriptions and schemas of what it finds. A tool found is declared in full
 * from the next turn on, as such a client does.
 *
 * @internal
 */
final class ClientView
{
	public const FULL = 'full';
	public const NAMES_FIRST = 'names-first';
	public const SEARCH_TOOL = 'search_tools';
	public const INSTRUCTIONS_LIMIT = 2000;

	/** @var array<string, true> */
	private array $aLoaded = [];

	/** @param array<int, array<string, mixed>> $aServed As tools/list answered. */
	public function __construct(private readonly string $sMode, private readonly array $aServed, private readonly string $sInstructions)
	{
	}

	public function namesFirst(): bool
	{
		return $this->sMode === self::NAMES_FIRST;
	}

	public function instructions(): string
	{
		return $this->namesFirst() ? mb_substr($this->sInstructions, 0, self::INSTRUCTIONS_LIMIT) : $this->sInstructions;
	}

	/** @return array<int, array<string, mixed>> What to declare to the model this turn. */
	public function tools(): array
	{
		if (!$this->namesFirst()) {
			return $this->aServed;
		}
		$aTools = [[
			'name'        => self::SEARCH_TOOL,
			'description' => 'Only the names of the other tools are known to you. This answers the description and input schema of the tools matching a query: keywords, or "select:name_a,name_b" for tools you can name.',
			'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
		]];
		foreach ($this->aServed as $aTool) {
			$aTools[] = isset($this->aLoaded[$aTool['name']]) ? $aTool : ['name' => $aTool['name'], 'inputSchema' => ['type' => 'object']];
		}

		return $aTools;
	}

	/** The search tool's answer; what it answers counts as loaded. */
	public function search(string $sQuery): string
	{
		$aByName = array_column($this->aServed, null, 'name');
		$aFound = [];
		foreach (ToolSearch::Find($this->aServed, $sQuery) as $sName) {
			$this->aLoaded[$sName] = true;
			$aFound[] = [
				'name'        => $sName,
				'description' => $aByName[$sName]['description'] ?? '',
				'inputSchema' => $aByName[$sName]['inputSchema'] ?? ['type' => 'object'],
			];
		}

		return $aFound === [] ? 'No tool matches.' : (string)json_encode($aFound, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/** True when the model has seen this tool's description (always, in full mode). */
	public function loaded(string $sName): bool
	{
		return !$this->namesFirst() || isset($this->aLoaded[$sName]);
	}
}
