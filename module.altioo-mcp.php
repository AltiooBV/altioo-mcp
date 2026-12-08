<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */
//
// iTop module definition file
//

//
// What 2.2.0 renamed, carried over on upgrade: the profile "MCP Services User" is now
// "Altioo MCP Services User", the menus MCPActivity and MCPServiceCalls are now
// AltiooMCPActivity and AltiooMCPServiceCalls.
//
// The grants need nothing here: the setup matches a profile by its XML id and renames the
// row the accounts already point to. What it matches by name or by menu id does need it.
//
if (!class_exists('AltiooMCPInstaller')) {
	class AltiooMCPInstaller extends ModuleInstallerAPI
	{
		// Literals: the setup reads this file before the module's autoloader exists.
		// ProfileNamesTest compares them with Helper\ProfileNames.
		public const FORMER_PROFILE = 'MCP Services User';
		public const PROFILE = 'Altioo MCP Services User';

		/** The settings holding a list of profile names, this module's and authent-token's. */
		public const PROFILE_SETTINGS = array(
			'altioo-mcp' => array('mcp_allowed_profiles', 'mcp_exclusion_exempt_profiles'),
			// A portal account may only create a token if it holds a profile listed here.
			'authent-token' => array('personal_tokens_allowed_profiles'),
		);

		public const RENAMED_MENUS = array(
			'MCPActivity' => 'AltiooMCPActivity',
			'MCPServiceCalls' => 'AltiooMCPServiceCalls',
		);

		public static function BeforeWritingConfig(Config $oConfiguration)
		{
			foreach (self::PROFILE_SETTINGS as $sModule => $aSettings) {
				foreach ($aSettings as $sSetting) {
					// The configuration file only: the datamodel's own default already has the new name.
					$mProfiles = $oConfiguration->GetModuleSetting($sModule, $sSetting, null);
					if (!is_array($mProfiles) || !in_array(self::FORMER_PROFILE, $mProfiles, true)) {
						continue;
					}
					foreach ($mProfiles as $mKey => $mName) {
						if ($mName === self::FORMER_PROFILE) {
							$mProfiles[$mKey] = self::PROFILE;
						}
					}
					$oConfiguration->SetModuleSetting($sModule, $sSetting, $mProfiles);
					SetupLog::Info("altioo-mcp: $sModule/$sSetting now names the profile '".self::PROFILE."' instead of '".self::FORMER_PROFILE."'");
				}
			}

			return $oConfiguration;
		}

		public static function AfterDatabaseCreation(Config $oConfiguration, $sPreviousVersion, $sCurrentVersion)
		{
			if ($sPreviousVersion === '' || version_compare($sPreviousVersion, '2.2.0', '>=')) {
				return;
			}

			// What an administrator saved under a menu id: a customised dashboard...
			foreach (self::RENAMED_MENUS as $sFormer => $sNew) {
				$oSearch = new DBObjectSearch('UserDashboard');
				$oSearch->AddCondition('menu_code', $sFormer, '=');
				$oSet = new DBObjectSet($oSearch);
				while ($oDashboard = $oSet->Fetch()) {
					$oDashboard->Set('menu_code', $sNew);
					$oDashboard->DBUpdate();
				}
			}

			// ...and the columns and page size chosen for the list of calls.
			$oSet = new DBObjectSet(new DBObjectSearch('appUserPreferences'));
			while ($oPreferences = $oSet->Fetch()) {
				$aPreferences = $oPreferences->Get('preferences');
				$aRenamed = array();
				foreach ($aPreferences as $sKey => $mValue) {
					$aRenamed[preg_replace('/\|Menu_(MCPActivity|MCPServiceCalls)$/', '|Menu_Altioo$1', (string)$sKey)] = $mValue;
				}
				if (array_keys($aRenamed) !== array_keys($aPreferences)) {
					$oPreferences->Set('preferences', $aRenamed);
					$oPreferences->DBUpdate();
				}
			}
		}
	}
}

// The version below, the one in extension.xml and MCPModule::VERSION are the
// same string. This file is read by the setup before the module's autoloader
// exists, so it cannot reference the constant; ModuleMetadataTest fails if the
// three ever drift apart. MCPModule::VERSION documents the semver policy.
SetupWebPage::AddModule(
	__FILE__, // Path to the current file, all other file names are relative to the directory containing this file
	'altioo-mcp/2.1.0',
	array(
		// Identification
		//
		'label' => 'Altioo MCP iTop Extension',
		'category' => 'Application management',

		// Setup
		//
		'dependencies' => array(
			// The iTop floor, stated the only way the setup can enforce it:
			// extension.xml has no itop_version_min, so the branch is declared
			// through a core module that carries it. itop-structure is
			// mandatory in every installation, and a dependency with no
			// operator means ">=", so this reads "iTop 3.2 or later" and stops
			// the install on 3.1 with a legible message rather than a fatal
			// error somewhere inside a tool.
			'itop-structure/3.2.0',
			'authent-token/2.2.1',
			// altioo-oauth-server, optional. iTop has no optional
			// dependency; this is the nearest it comes. The expression is
			// always true - itop-structure is in every installation - so it
			// never stops an install, but a module named in it that is being
			// installed is set up first (doc/itop-branch-notes.md, section 4).
			// The runtime half is OAuthResource::MetadataUrl().
			// See doc/adr/0003.
			'itop-structure/3.2.0 || altioo-oauth-server/0.1.0',
		),
		'installer' => 'AltiooMCPInstaller',
		'mandatory' => false,
		'visible' => true,

		// Components
		//
		'datamodel' => array(
			'vendor/autoload.php',
			'model.altioo-mcp.php', // Contains the PHP code generated by the "compilation" of datamodel.altioo-mcp.xml
			'register.php', // Contains the PHP code generated by the "compilation" of datamodel.altioo-mcp.xml
		),
		'webservice' => array (

		),
		'data.struct' => array(
			// add your 'structure' definition XML files here,
		),
		'data.sample' => array(
			// add your sample data XML files here,
		),

		// Documentation
		//
		// These two are the only links iTop shows next to the module once it is
		// installed, so an administrator who inherits the instance has
		// somewhere to go. The same documentation ships in the archive
		// (README.md and doc/), which is what answers the question offline.
		'doc.manual_setup' => 'https://github.com/AltiooBV/altioo-mcp/blob/main/README.md#installation',
		'doc.more_information' => 'https://github.com/AltiooBV/altioo-mcp/blob/main/README.md',

		// Default settings
		//
		'settings' => array(
			// Module specific settings go here, if any
		),
	)
);
