<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Test\Support;

use Combodo\iTop\Form\Field\HiddenField;
use Combodo\iTop\Form\Field\PasswordField;
use Combodo\iTop\Form\Field\SubFormField;
use Combodo\iTop\Form\Field\StringField;
use Combodo\iTop\Form\Form;
use CustomFieldsHandler;
use DBObject;
use RuntimeException;

/**
 * A CustomFieldsHandler that exists only for tests.
 *
 * iTop Community declares no class with an `AttributeCustomFields`: the one extension that does is paid for (Combodo's
 * request templates, whose JSON "includes the fields that were hidden to the user"). This handler is built from nothing
 * but iTop's own interface: it keeps its values as a flat map, writes every one of them in `GetAsJSON()` as that extension is
 * documented to, and builds a form that shows two of them and hides the rest in the three ways the Form API has:
 *
 * - `shown`: a field the form shows;
 * - `hidden_flag`: a field on which `SetHidden(true)` was called;
 * - `hidden_type`: a `HiddenField`;
 * - `group`: a `SubFormField` that shows `group_shown` and holds `group_hidden`, which is hidden;
 * - `secret`: a `PasswordField`;
 * - `values['throw']`: the form cannot be built.
 *
 * What the sentinels say: a value that starts `SEEN-` may be served; one that starts `SECRET-` must never be.
 */
class StandInCustomFieldsHandler extends CustomFieldsHandler
{
	public function BuildForm(DBObject $oHostObject, $sFormId)
	{
		$aValues = is_array($this->aValues) ? $this->aValues : [];
		if (isset($aValues['throw'])) {
			throw new RuntimeException('SECRET-in-the-exception-message');
		}

		$this->oForm = new Form($sFormId);

		$this->oForm->AddField($this->text('shown', 'Shown', $aValues));

		$oHiddenByFlag = $this->text('hidden_flag', 'Hidden by flag', $aValues);
		$oHiddenByFlag->SetHidden(true);
		$this->oForm->AddField($oHiddenByFlag);

		$oHiddenByType = new HiddenField('hidden_type');
		$oHiddenByType->SetLabel('Hidden by type')->SetCurrentValue($aValues['hidden_type'] ?? null);
		$this->oForm->AddField($oHiddenByType);

		$oGroup = new SubFormField('group');
		$oGroup->SetLabel('Group');
		$oInner = new Form('group_form');
		$oInner->AddField($this->text('group_shown', 'Group shown', $aValues));
		$oInnerHidden = $this->text('group_hidden', 'Group hidden', $aValues);
		$oInnerHidden->SetHidden(true);
		$oInner->AddField($oInnerHidden);
		$oGroup->SetForm($oInner);
		$this->oForm->AddField($oGroup);

		$oSecret = new PasswordField('secret');
		$oSecret->SetLabel('Secret')->SetCurrentValue($aValues['secret'] ?? null);
		$this->oForm->AddField($oSecret);

		$this->oForm->Finalize();
	}

	/** @param array<string, mixed> $aValues */
	private function text(string $sId, string $sLabel, array $aValues): StringField
	{
		$oField = new StringField($sId);
		$oField->SetLabel($sLabel);
		$oField->SetCurrentValue($aValues[$sId] ?? null);

		return $oField;
	}

	/** Every value, hidden ones included: what the documented JSON of the extension this stands in for does. */
	public function GetAsJSON($aValues)
	{
		return $aValues;
	}

	public function GetForTemplate($aValues, $sVerb, $bLocalize = true)
	{
		return '';
	}

	public function GetAsHTML($aValues, $bLocalize = true)
	{
		return '';
	}

	public function GetAsXML($aValues, $bLocalize = true)
	{
		return '';
	}

	public function GetAsCSV($aValues, $sSeparator = ',', $sTextQualifier = '"', $bLocalize = true)
	{
		return '';
	}

	public function ReadValues(DBObject $oHostObject)
	{
		return [];
	}

	public function WriteValues(DBObject $oHostObject, $aValues)
	{
	}

	public function DeleteValues(DBObject $oHostObject)
	{
	}

	public function CompareValues($aValuesA, $aValuesB)
	{
		return $aValuesA == $aValuesB;
	}

	public function GetValueFingerprint()
	{
		return md5(json_encode($this->aValues) ?: '');
	}
}
