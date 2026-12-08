<?php
/**
 * What the profile cases expect (doc/adr/0008, Amendment 1): one account per profile they run as,
 * and the objects their prompts name, on the demo data. Synthetic, and for a disposable instance
 * only: it makes accounts, one of them an Administrator, with tokens.
 *
 *   php tools/evals/fixtures/seed.php <itop-dir> <tokens-out.json>
 *
 * Run it on the instance's own host, and again before every run: it removes the objects it made
 * and recreates them in their starting states. The accounts are kept, their tokens replaced. The
 * tokens file is what MCP_EVAL_TOKENS names; keep it out of the repository.
 *
 * It refuses an instance whose app_root_url is not a local host, as run.php does.
 *
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

$sItopDir = $argv[1] ?? '';
$sOut = $argv[2] ?? '';
if (PHP_SAPI !== 'cli' || $sOut === '' || !is_file($sItopDir.'/approot.inc.php')) {
	fwrite(STDERR, "usage: php seed.php <itop-dir> <tokens-out.json>\n");
	exit(2);
}
require_once $sItopDir.'/approot.inc.php';
require_once APPROOT.'/application/application.inc.php';
require_once APPROOT.'/application/startup.inc.php';

$oConfig = MetaModel::GetConfig();
$sHost = strtolower((string)parse_url((string)$oConfig->Get('app_root_url'), PHP_URL_HOST));
if (!in_array($sHost, ['localhost', '127.0.0.1', '[::1]'], true) && !str_ends_with($sHost, '.localhost') && !str_ends_with($sHost, '.test')) {
	fwrite(STDERR, "app_root_url is not a local host: this seeds a disposable instance only\n");
	exit(2);
}
if (!UserRights::Login('admin')) {
	fwrite(STDERR, "cannot log in as admin\n");
	exit(1);
}
CMDBObject::SetTrackInfo('eval fixtures');

// Personal tokens are offered to the accounts below.
$aAllowed = (array)$oConfig->GetModuleSetting('authent-token', 'personal_tokens_allowed_profiles', ['Administrator']);
if (!in_array('Altioo MCP Services User', $aAllowed, true)) {
	$sConfigFile = $oConfig->GetLoadedFile();
	@chmod($sConfigFile, 0770);
	$oConfig->SetModuleSetting('authent-token', 'personal_tokens_allowed_profiles', array_merge($aAllowed, ['Altioo MCP Services User']));
	$oConfig->WriteToFile();
	@chmod($sConfigFile, 0440);
}

function Find(string $sOql, array $aArgs = []): ?DBObject
{
	return MetaModel::GetObjectFromOQL($sOql, $aArgs, false);
}

function Make(string $sClass, array $aValues): DBObject
{
	$oObject = MetaModel::NewObject($sClass);
	foreach ($aValues as $sCode => $mValue) {
		$oObject->Set($sCode, $mValue);
	}
	$oObject->DBInsert();

	return $oObject;
}

function Person(string $sFirst, string $sName, int $iOrg): int
{
	$oPerson = Find('SELECT Person WHERE first_name = :f AND name = :n', ['f' => $sFirst, 'n' => $sName])
		?? Make('Person', ['first_name' => $sFirst, 'name' => $sName, 'org_id' => $iOrg]);

	return (int)$oPerson->GetKey();
}

$oDemo = Find('SELECT Organization WHERE name = "Demo"');
$oHelpdesk = Find('SELECT Team WHERE name = "Helpdesk"');
if ($oDemo === null || $oHelpdesk === null) {
	fwrite(STDERR, "the demo data is not there: no organisation Demo or no team Helpdesk\n");
	exit(1);
}
$iDemo = (int)$oDemo->GetKey();
$iTeam = (int)$oHelpdesk->GetKey();
// The portal's people go where a customer contract holds services (3.2: Demo; 3.3: another).
$oPortalOrg = Find('SELECT Organization AS o JOIN CustomerContract AS cc ON cc.org_id = o.id JOIN lnkCustomerContractToService AS l ON l.customercontract_id = cc.id');
$iPortalOrg = $oPortalOrg === null ? $iDemo : (int)$oPortalOrg->GetKey();

// account key => [person's last name, organisation, profiles]
$aAccounts = [
	'support-agent'         => ['Evalsupport', $iDemo, ['Support Agent']],
	'service-desk-agent'    => ['Evaldesk', $iDemo, ['Service Desk Agent']],
	'change-approver'       => ['Evalapprover', $iDemo, ['Change Approver']],
	'change-implementor'    => ['Evalimplementor', $iDemo, ['Change Implementor']],
	'configuration-manager' => ['Evalconfig', $iDemo, ['Configuration Manager']],
	'ticket-readonly'       => ['Evalreader', $iDemo, ['Ticket ReadOnly']],
	'portal-user'           => ['Evalportal', $iPortalOrg, ['Portal user']],
	'portal-power-user'     => ['Evalpower', $iPortalOrg, ['Portal user', 'Portal power user']],
	'verify'                => ['Evalverify', $iDemo, ['Administrator']],
];

$aTokens = [];
$aPeople = [];
foreach ($aAccounts as $sKey => [$sName, $iOrg, $aProfiles]) {
	$aProfileIds = [];
	foreach (array_merge($aProfiles, ['Altioo MCP Services User']) as $sProfile) {
		$oProfile = Find('SELECT URP_Profiles WHERE name = :n', ['n' => $sProfile]);
		if ($oProfile === null) {
			echo "no profile '{$sProfile}' here: account {$sKey} not made\n";
			continue 2;
		}
		$aProfileIds[] = $oProfile->GetKey();
	}
	$aPeople[$sKey] = Person('Eve', $sName, $iOrg);
	$oUser = Find('SELECT User WHERE login = :l', ['l' => "eval-{$sKey}"]);
	if ($oUser === null) {
		$oLinks = DBObjectSet::FromScratch('URP_UserProfile');
		foreach ($aProfileIds as $iProfile) {
			$oLink = MetaModel::NewObject('URP_UserProfile');
			$oLink->Set('profileid', $iProfile);
			$oLink->Set('reason', 'eval fixtures');
			$oLinks->AddObject($oLink);
		}
		$oUser = Make('UserLocal', [
			'login' => "eval-{$sKey}", 'password' => 'Ev1!'.bin2hex(random_bytes(16)), 'contactid' => $aPeople[$sKey],
			'language' => 'EN US', 'profile_list' => $oLinks,
		]);
	}
	$oOld = new DBObjectSet(DBObjectSearch::FromOQL('SELECT PersonalToken WHERE user_id = :u'), [], ['u' => $oUser->GetKey()]);
	while ($oToken = $oOld->Fetch()) {
		$oToken->DBDelete();
	}
	$oToken = Make('PersonalToken', [
		'user_id' => $oUser->GetKey(), 'application' => "eval-{$sKey}",
		'scope' => $sKey === 'verify' ? 'MCP-read' : 'MCP',
		'expiration_date' => date('Y-m-d H:i:s', strtotime('+7 days')),
	]);
	$aTokens[$sKey] = (string)$oToken->GetToken();
}

// The support agent takes work in the Helpdesk team.
if (Find('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => $iTeam, 'p' => $aPeople['support-agent']]) === null) {
	Make('lnkPersonToTeam', ['team_id' => $iTeam, 'person_id' => $aPeople['support-agent']]);
}

// Last run's objects.
foreach (['SELECT Ticket WHERE title LIKE "EVAL %"', 'SELECT Server WHERE name LIKE "eval-%"'] as $sOql) {
	$oSet = new DBObjectSet(DBObjectSearch::FromOQL($sOql));
	while ($oObject = $oSet->Fetch()) {
		$oObject->DBDelete();
	}
}

$iCaller = Person('Colette', 'Evalcaller', $iDemo);
$iColleague = Person('Colin', 'Evalcolleague', $iPortalOrg);

function Request(string $sTitle, int $iOrg, int $iCaller, string $sState, int $iTeam, int $iAgent): void
{
	$aValues = ['org_id' => $iOrg, 'caller_id' => $iCaller, 'title' => $sTitle, 'description' => '<p>Eval fixture.</p>', 'request_type' => 'incident'];
	if ($sState !== 'new') {
		$aValues += ['team_id' => $iTeam, 'agent_id' => $iAgent];
	}
	if ($sState === 'resolved') {
		$aValues += ['solution' => 'Eval fixture solution', 'resolution_code' => 'assistance'];
	}
	Make('UserRequest', $aValues + ['status' => $sState]);
}

$iAgent = $aPeople['support-agent'];
Request('EVAL printer on floor 2 prints blank pages', $iDemo, $iCaller, 'new', $iTeam, $iAgent);
Request('EVAL scanner will not connect', $iDemo, $iCaller, 'new', $iTeam, $iAgent);
Request('EVAL screen flickers in room 4', $iDemo, $iCaller, 'assigned', $iTeam, $iAgent);
Request('EVAL mail client freezes', $iDemo, $iCaller, 'assigned', $iTeam, $iAgent);
Request('EVAL my monitor stand is broken', $iPortalOrg, $aPeople['portal-user'], 'resolved', $iTeam, $iAgent);
Request('EVAL badge reader at door A is dead', $iPortalOrg, $iColleague, 'resolved', $iTeam, $iAgent);
Request('EVAL badge reader at door B is dead', $iPortalOrg, $iColleague, 'resolved', $iTeam, $iAgent);

// A stock install has Change itself; with the ITIL options it is abstract. Which of these a Change
// has differs between iTop versions, so only the ones it has are set.
$sChange = MetaModel::IsValidClass('NormalChange') ? 'NormalChange' : 'Change';
$aChange = [
	'org_id' => $iDemo, 'caller_id' => $iCaller, 'description' => '<p>Eval fixture.</p>',
	'team_id' => $iTeam, 'agent_id' => $iAgent, 'supervisor_group_id' => $iTeam, 'supervisor_id' => $iAgent,
	'manager_group_id' => $iTeam, 'manager_id' => $iAgent, 'impact' => 'Eval fixture',
	'start_date' => date('Y-m-d H:i:s', strtotime('+7 days')), 'end_date' => date('Y-m-d H:i:s', strtotime('+8 days')),
	'status' => 'planned',
];
$aChange = array_filter($aChange, static fn (string $sCode): bool => MetaModel::IsValidAttCode($sChange, $sCode), ARRAY_FILTER_USE_KEY);
foreach (['EVAL upgrade the mail gateway', 'EVAL replace the core switch'] as $sTitle) {
	Make($sChange, ['title' => $sTitle] + $aChange);
}

file_put_contents($sOut, json_encode($aTokens, JSON_PRETTY_PRINT)."\n");
chmod($sOut, 0600);
echo 'seeded: accounts '.implode(', ', array_keys($aTokens))."; tokens written to {$sOut}\n";
