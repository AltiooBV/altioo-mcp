<?php
/**
 * Writes a copy of an iTop release's installation.xml whose default ticket and change choices are the ITIL ones: user
 * requests, incidents and the portal, and the ITIL change management, in place of the simple ones. install-itop.sh passes it to the unattended setup
 * when ITOP_PROFILE=itil.
 *
 * The defaults are changed, rather than the choices named in the response file: the setup treats an extension in
 * extensions/ as selectable only when no choice is named there (doc/ci-itop-matrix.md, "The trap in the response
 * file").
 *
 *   php tools/ci/itil-installation.php <installation.xml> <out.xml>
 *
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

/** The choice => whether it is installed by default in the copy. */
const CHOICES = [
	'itop-ticket-mgmt-simple-ticket'          => false,
	'itop-ticket-mgmt-itil'                   => true,
	'itop-ticket-mgmt-itil-user-request'      => true,
	'itop-ticket-mgmt-itil-incident'          => true,
	'itop-ticket-mgmt-itil-enhanced-portal'   => true,
	'itop-change-mgmt-simple'                 => false,
	'itop-change-mgmt-itil'                   => true,
];

[$sSource, $sTarget] = [$argv[1] ?? '', $argv[2] ?? ''];
$oXml = new DOMDocument();
if ($sTarget === '' || !is_readable($sSource) || $oXml->load($sSource) !== true) {
	fwrite(STDERR, "::error::usage: php tools/ci/itil-installation.php <installation.xml> <out.xml>\n");
	exit(1);
}
$oXPath = new DOMXPath($oXml);

foreach (CHOICES as $sCode => $bDefault) {
	$oChoices = $oXPath->query("//choice[extension_code='{$sCode}']");
	// A choice Combodo renamed would leave this install the simple one, and its tests skipping.
	if ($oChoices === false || $oChoices->length !== 1) {
		fwrite(STDERR, "::error::{$sSource} does not have exactly one choice '{$sCode}'\n");
		exit(1);
	}
	$oChoice = $oChoices->item(0);
	foreach (iterator_to_array($oXPath->query('default', $oChoice)) as $oDefault) {
		$oChoice->removeChild($oDefault);
	}
	if ($bDefault) {
		$oChoice->appendChild($oXml->createElement('default', 'true'));
	}
}

if ($oXml->save($sTarget) === false) {
	fwrite(STDERR, "::error::cannot write {$sTarget}\n");
	exit(1);
}
