<?php
/**
 * Fails when a test on tools/ci/never-skip.txt skipped, did not run or did not pass, as the JUnit log of a PHPUnit run
 * tells it (review 2026-11-27, R27-AR-2). The integration step runs it after the suite, in the workflows and in
 * tools/ci/local/run.sh.
 *
 *   php tools/ci/check-never-skip.php <junit.xml> <profile> <iTop branch> [<list>]
 *
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

const PROFILES = ['default', 'itil'];

$fFail = static function (string $sWhy): never {
	fwrite(STDERR, "::error::never-skip: {$sWhy}\n");
	exit(1);
};

if ($argc < 4) {
	$fFail('usage: php tools/ci/check-never-skip.php <junit.xml> <profile> <iTop branch> [<list>]');
}
[, $sLog, $sProfile, $sBranch] = $argv;
$sList = $argv[4] ?? __DIR__.'/never-skip.txt';
if (!in_array($sProfile, PROFILES, true)) {
	$fFail("unknown profile '{$sProfile}'");
}
if (preg_match('/^\d+\.\d+$/', $sBranch) !== 1) {
	$fFail("'{$sBranch}' is not an iTop branch such as 3.2");
}

$aLines = is_readable($sList) ? file($sList, FILE_IGNORE_NEW_LINES) : false;
if ($aLines === false) {
	$fFail("cannot read the list {$sList}");
}
$aWanted = [];
foreach ($aLines as $iLine => $sLine) {
	$sLine = trim($sLine);
	if ($sLine === '' || $sLine[0] === '#') {
		continue;
	}
	$aFields = preg_split('/\s+/', $sLine);
	// A line that cannot be read is a test nobody is holding: it fails rather than being passed over.
	if (count($aFields) !== 3 || !in_array($aFields[0], PROFILES, true)
		|| preg_match('/^(\*|\d+\.\d+)$/', $aFields[1]) !== 1 || preg_match('/^\w+(::\w+)?$/', $aFields[2]) !== 1) {
		$fFail('line '.($iLine + 1)." of {$sList} is not '<profile> <branch or *> <TestClass>[::<testMethod>]': {$sLine}");
	}
	if ($aFields[0] === $sProfile && ($aFields[1] === '*' || $aFields[1] === $sBranch)) {
		$aWanted[] = $aFields[2];
	}
}
if ($aWanted === []) {
	$fFail("the list asks for nothing on profile {$sProfile}, iTop {$sBranch}");
}

if (!is_readable($sLog)) {
	$fFail("there is no JUnit log at {$sLog}: the suite did not run to its end");
}
$oLog = new DOMDocument();
if (@$oLog->load($sLog) !== true) {
	$fFail("the JUnit log at {$sLog} cannot be parsed");
}

// 'Class::method' and 'Class' => the worst of what its cases came to.
$aRan = [];
$aCases = [];
foreach ($oLog->getElementsByTagName('testcase') as $oCase) {
	$sClass = (string)substr((string)strrchr('\\'.$oCase->getAttribute('class'), '\\'), 1);
	$sMethod = (string)preg_replace('/ with data set .*$/s', '', $oCase->getAttribute('name'));
	$sCame = 'passed';
	foreach ($oCase->childNodes as $oChild) {
		if (in_array($oChild->nodeName, ['failure', 'error'], true)) {
			$sCame = 'failed';
		} elseif (in_array($oChild->nodeName, ['skipped', 'incomplete', 'warning'], true) && $sCame === 'passed') {
			$sCame = 'skipped';
		}
	}
	foreach ([$sClass, "{$sClass}::{$sMethod}"] as $sKey) {
		$aCases[$sKey] = ($aCases[$sKey] ?? 0) + 1;
		if (($aRan[$sKey] ?? 'passed') === 'passed' || $sCame === 'failed') {
			$aRan[$sKey] = $sCame;
		}
	}
}

$iBad = 0;
$iCases = 0;
foreach ($aWanted as $sTest) {
	$sCame = $aRan[$sTest] ?? 'did not run';
	if ($sCame !== 'passed') {
		fwrite(STDERR, "::error::never-skip: {$sTest} {$sCame} (profile {$sProfile}, iTop {$sBranch})\n");
		$iBad++;
		continue;
	}
	$iCases += $aCases[$sTest];
}
if ($iBad > 0) {
	fwrite(STDERR, "never-skip: {$iBad} of ".count($aWanted)." listed tests did not run and pass; see {$sList}\n");
	exit(1);
}
echo 'never-skip: all '.count($aWanted)." listed entries ran and passed ({$iCases} test cases; profile {$sProfile}, iTop {$sBranch})\n";
