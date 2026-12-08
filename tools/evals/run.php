#!/usr/bin/env php
<?php
/**
 * Runs scenarios against a Claude model and this extension's MCP endpoint
 * (doc/adr/0008). By hand, with your own key; never in CI.
 *
 *   ANTHROPIC_API_KEY=...  MCP_EVAL_URL=https://itop.example/.../index.php  MCP_EVAL_TOKEN=...
 *   php tools/evals/run.php [--model <id>] [--client full|names-first] [--out report.json] [scenarios/name.json ...]
 *
 *   php tools/evals/run.php --dry-run     parse and validate the scenarios, contact nothing
 *
 * Without ANTHROPIC_API_KEY it prints that it skipped and exits 0: nothing is
 * sent anywhere. The key, the URL and the token come from the environment only
 * and are never printed or written to the report. The model defaults to
 * claude-sonnet-5-5 (override: --model or MCP_EVAL_MODEL).
 *
 * A URL whose host is not localhost, 127.0.0.1, [::1], *.localhost or *.test is refused, so a
 * production address pasted by mistake sends nothing there; set MCP_EVAL_ALLOW_REMOTE=1 to
 * run against a remote disposable instance on purpose.
 *
 * The endpoint must be a disposable instance holding synthetic data: what a
 * scenario reads is sent to the model provider (README, "Data flow and
 * privacy"), and some scenarios write. Each scenario names the credential it
 * wants ("token": all, read, write or portal); this runs the scenarios whose
 * token matches the one in MCP_EVAL_TOKEN, named by MCP_EVAL_GRADE (default
 * "all"), and lists the rest as not run.
 *
 * --client overrides what each scenario asks for (default "full"): names-first shows the model
 * the tool names, the instructions cut at 2,000 characters and a search tool of the harness's.
 *
 * A scenario with an "account" takes that account's token from the JSON file MCP_EVAL_TOKENS
 * names ({account: token}), which fixtures/seed.php writes; MCP_EVAL_GRADE does not apply to it.
 * End state and provenance names are read with the token under "verify" in that file (or
 * MCP_EVAL_VERIFY_TOKEN); without one such a scenario is listed as not run. Run fixtures/seed.php
 * again before each run: the cases change what it seeds.
 *
 * Exit: 0 all run scenarios passed (or skipped), 1 one failed, 2 usage.
 *
 * Checks: the tool calls, and where a scenario asks, the instance afterwards and where the names
 * in the final answer came from. What else the agent told the user, a person reads from the report.
 *
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

use Altioo\McpEvals\ClaudeAgent;
use Altioo\McpEvals\ClientView;
use Altioo\McpEvals\Instance;
use Altioo\McpEvals\McpClient;
use Altioo\McpEvals\Runner;
use Altioo\McpEvals\Scenario;

$aArgs = array_slice($argv, 1);
$bDry = false;
$sOut = null;
$sClient = null;
$sModel = getenv('MCP_EVAL_MODEL') ?: 'claude-sonnet-5-5';
$aFiles = [];
while ($aArgs !== []) {
	$sArg = array_shift($aArgs);
	if ($sArg === '--dry-run') {
		$bDry = true;
	} elseif ($sArg === '--model' || $sArg === '--out' || $sArg === '--client') {
		$sValue = array_shift($aArgs);
		if ($sValue === null) {
			fwrite(STDERR, "{$sArg} needs a value\n");
			exit(2);
		}
		if ($sArg === '--client') {
			if (!in_array($sValue, ['full', 'names-first'], true)) {
				fwrite(STDERR, "--client is full or names-first\n");
				exit(2);
			}
			$sClient = $sValue;
		} elseif ($sArg === '--model') {
			$sModel = $sValue;
		} else {
			$sOut = $sValue;
		}
	} elseif (str_starts_with($sArg, '-')) {
		fwrite(STDERR, "unknown option {$sArg}\n");
		exit(2);
	} else {
		$aFiles[] = $sArg;
	}
}
if ($aFiles === []) {
	$aFiles = glob(__DIR__.'/scenarios/*.json') ?: [];
	sort($aFiles);
}

foreach (['Scenario', 'Expectations', 'ToolSearch', 'ClientView', 'Provenance', 'Instance', 'McpClient', 'Agent', 'ClaudeAgent', 'Runner'] as $sClass) {
	require_once __DIR__.'/src/'.$sClass.'.php';
}

$aScenarios = [];
foreach ($aFiles as $sFile) {
	try {
		$aScenarios[] = Scenario::FromFile($sFile);
	} catch (InvalidArgumentException $e) {
		fwrite(STDERR, $e->getMessage()."\n");
		exit(2);
	}
}
if ($aScenarios === []) {
	fwrite(STDERR, "no scenario found\n");
	exit(2);
}

if ($bDry) {
	foreach ($aScenarios as $oScenario) {
		printf(
			"ok   %-40s token=%-6s account=%-22s client=%-11s maxCalls=%d\n",
			$oScenario->id(), $oScenario->token(), $oScenario->account() ?? '-', $sClient ?? $oScenario->client(), $oScenario->maxCalls()
		);
	}
	echo count($aScenarios)." scenario(s) parse; nothing was sent.\n";
	exit(0);
}

if ((string)getenv('ANTHROPIC_API_KEY') === '') {
	echo "skipped: ANTHROPIC_API_KEY is not set, so nothing was run and nothing was sent anywhere.\n";
	exit(0);
}
$sUrl = (string)getenv('MCP_EVAL_URL');
$sToken = (string)getenv('MCP_EVAL_TOKEN');
$aTokens = [];
$sTokensFile = (string)getenv('MCP_EVAL_TOKENS');
if ($sTokensFile !== '') {
	$aTokens = json_decode((string)@file_get_contents($sTokensFile), true);
	if (!is_array($aTokens)) {
		fwrite(STDERR, "MCP_EVAL_TOKENS does not name a readable JSON file\n");
		exit(2);
	}
}
if ($sUrl === '' || ($sToken === '' && $aTokens === [])) {
	fwrite(STDERR, "MCP_EVAL_URL and MCP_EVAL_TOKEN (or MCP_EVAL_TOKENS) are required (a disposable instance, and a token for it)\n");
	exit(2);
}
$sHost = strtolower((string)parse_url($sUrl, PHP_URL_HOST));
$bLocalHost = in_array($sHost, ['localhost', '127.0.0.1', '[::1]', '::1'], true)
	|| str_ends_with($sHost, '.localhost') || str_ends_with($sHost, '.test');
if (!$bLocalHost && getenv('MCP_EVAL_ALLOW_REMOTE') !== '1') {
	fwrite(STDERR, "MCP_EVAL_URL points at '".($sHost !== '' ? $sHost : 'no host')."', which is not a local host. "
		."What a scenario reads goes to the model provider and some scenarios write, so use a disposable local instance, "
		."or set MCP_EVAL_ALLOW_REMOTE=1 if this remote instance is disposable and holds synthetic data.\n");
	exit(2);
}
$sGrade = getenv('MCP_EVAL_GRADE') ?: 'all';

if (!is_file(__DIR__.'/vendor/autoload.php')) {
	fwrite(STDERR, "run `composer install` in tools/evals first\n");
	exit(2);
}
require_once __DIR__.'/vendor/autoload.php';

$oAgent = new ClaudeAgent($sModel);
$sVerify = (string)(getenv('MCP_EVAL_VERIFY_TOKEN') ?: ($aTokens['verify'] ?? ''));
$aReport = ['model' => $sModel, 'date' => date('c'), 'results' => [], 'notRun' => []];
$bFailed = false;
foreach ($aScenarios as $oScenario) {
	$sAccount = $oScenario->account();
	if ($sAccount === null && ($sToken === '' || $oScenario->token() !== $sGrade)) {
		$aReport['notRun'][] = $oScenario->id().' wants token '.$oScenario->token().' in MCP_EVAL_TOKEN, MCP_EVAL_GRADE is '.$sGrade;
		continue;
	}
	if ($sAccount !== null && !isset($aTokens[$sAccount])) {
		$aReport['notRun'][] = $oScenario->id()." wants the account '{$sAccount}', which MCP_EVAL_TOKENS does not hold";
		continue;
	}
	if ($oScenario->needsInstance() && $sVerify === '') {
		$aReport['notRun'][] = $oScenario->id().' is judged on the instance and there is no verifier token';
		continue;
	}
	$oInstance = null;
	if ($oScenario->needsInstance()) {
		$oVerifier = new McpClient($sUrl, $sVerify);
		$oVerifier->initialize();
		$oInstance = new Instance($oVerifier->callTool(...));
	}
	$oRunner = new Runner(new McpClient($sUrl, $sAccount === null ? $sToken : (string)$aTokens[$sAccount]), $oAgent, $oInstance);
	$aResult = $oRunner->run($oScenario, $sClient);
	$aReport['results'][] = $aResult;
	$bFailed = $bFailed || !$aResult['passed'];
	printf(
		"%s %-40s %s, %d call(s), %d search(es), %d+%d tokens, %ss\n",
		$aResult['passed'] ? 'PASS' : 'FAIL', $aResult['id'], $aResult['client'], count($aResult['calls']), count($aResult['searches']),
		$aResult['inputTokens'], $aResult['outputTokens'], $aResult['seconds']
	);
	foreach ($aResult['failures'] as $sFailure) {
		echo "       - {$sFailure}\n";
	}
	if ($aResult['calledUnloaded'] !== []) {
		echo '       called without its description: '.implode(', ', $aResult['calledUnloaded'])."\n";
	}
	if ($aResult['reviewByHand'] !== null) {
		echo "       read the answer: {$aResult['reviewByHand']}\n";
	}
}
foreach ($aReport['notRun'] as $sLine) {
	echo "not run: {$sLine}\n";
}
if ($sOut !== null) {
	file_put_contents($sOut, json_encode($aReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
	echo "report: {$sOut} (read the final text and the calls; the checks cannot judge all of it)\n";
}
exit($bFailed ? 1 : 0);
