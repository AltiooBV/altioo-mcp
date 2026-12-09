<?php
/**
 * @copyright   Copyright (C) 2026 Altioo
 * @license     https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Altioo\iTop\Extension\MCP\Service\Read;

use AttributeCustomFields;
use AttributeDefinition;
use Combodo\iTop\Form\Field\Field;
use Combodo\iTop\Form\Field\HiddenField;
use Combodo\iTop\Form\Field\PasswordField;
use Combodo\iTop\Form\Field\SubFormField;
use Combodo\iTop\Form\Form;
use DBObject;
use RuntimeException;
use Throwable;

/**
 * What a custom-fields attribute shows this user, and nothing the form behind it does not show.
 *
 * An `AttributeCustomFields` is a value that an extension's handler (`CustomFieldsHandler`) stores and renders:
 * iTop's own datamodel declares none, but an extension can, and Combodo's request templates keep a request's
 * "service details" in one. What `AttributeCustomFields::GetForJSON()` gives is whatever the handler's `GetAsJSON()`
 * writes, and for a handler that keeps fields a user must not see (a field of type Hidden, withheld from the portal user),
 * that is every field. iTop's portal never puts that value in a page: it renders the handler's *form*, built for the
 * object and the user, and a form says for each field whether it is shown.
 *
 * So the value is read from the form and from nothing else. The form is built the way `AttributeCustomFields::GetForm()`
 * builds it (`GetHandler()` over the object's current values, `BuildForm()`, `GetForm()`), but its failure is not swallowed
 * into a label as GetForm() does: a form that cannot be built serves nothing, by throwing.
 *
 * The shape is this module's own, because no handler's keys are assumed (doc/adr/0029):
 *
 *     {"fields": [{"code": "...", "label": "...", "value": ...}, {"code": "...", "label": "...", "fields": [...]}]}
 *
 * A field a sub-form holds is a `fields` list under the sub-form's own entry. A field is left out when
 * its `GetHidden()` is true or it is a `HiddenField`, at any depth; a hidden sub-form is left out whole. A password field's value is
 * the mask, and a value that is no plain data (an object, a file) is `null`. Nothing here is specific to an extension.
 *
 * @internal
 * @since 2.2.0
 */
final class CustomFieldsView
{
	/** Sub-forms nested deeper than this are not walked: a form that deep, or one that holds itself, is refused whole. */
	private const MAX_DEPTH = 8;

	/** Whether the attribute is one whose value only its handler's form may describe. */
	public static function Is(AttributeDefinition $oAttDef): bool
	{
		return $oAttDef instanceof AttributeCustomFields;
	}

	/**
	 * The value of $oAttDef on $oHost, as the current user's form shows it.
	 *
	 * @return array{fields: array<int, array<string, mixed>>}
	 *
	 * @throws RuntimeException When the form cannot be built or read, whatever the cause: nothing is served then, and the
	 *                          message says only that, never a value or the handler's own text.
	 */
	public static function Of(DBObject $oHost, AttributeCustomFields $oAttDef): array
	{
		try {
			$sCode = $oAttDef->GetCode();
			$oValue = $oHost->Get($sCode);
			if (!is_object($oValue) || !method_exists($oValue, 'GetValues')) {
				throw new RuntimeException('no value');
			}

			// As AttributeCustomFields::GetForm() does it, so that a handler that decides by the object and by the
			// user (UserRights) decides here as it does for the portal and the console.
			$oHandler = $oAttDef->GetHandler($oValue->GetValues());
			$oHandler->BuildForm($oHost, 'cf_'.$sCode);
			$oForm = $oHandler->GetForm();
			if (!$oForm instanceof Form) {
				throw new RuntimeException('no form');
			}

			return ['fields' => self::fieldsOf($oForm, 0)];
		} catch (Throwable $e) {
			throw new RuntimeException('The form of this custom-fields attribute could not be built, so none of its value is served.', 0, $e);
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 *
	 * @psalm-suppress TypeDoesNotContainType Psalm runs without iTop and cannot see its field hierarchy.
	 * @psalm-suppress RedundantCondition
	 */
	private static function fieldsOf(Form $oForm, int $iDepth): array
	{
		if ($iDepth > self::MAX_DEPTH) {
			throw new RuntimeException('form too deep');
		}

		$aFields = [];
		foreach ($oForm->GetFields() as $oField) {
			if (!$oField instanceof Field || $oField->GetHidden() || $oField instanceof HiddenField) {
				continue;
			}

			$aEntry = ['code' => (string)$oField->GetId(), 'label' => (string)$oField->GetLabel()];
			if ($oField instanceof SubFormField) {
				$aEntry['fields'] = self::fieldsOf($oField->GetForm(), $iDepth + 1);
			} elseif ($oField instanceof PasswordField) {
				$aEntry['value'] = ObjectSerializer::MASK;
			} else {
				$aEntry['value'] = self::plain($oField->GetCurrentValue(), 0);
			}
			$aFields[] = $aEntry;
		}

		return $aFields;
	}

	/** A scalar, or a list or map of them; null for anything else (an object, a file, a resource). */
	private static function plain(mixed $mValue, int $iDepth): mixed
	{
		if ($mValue === null || is_scalar($mValue)) {
			return $mValue;
		}
		if (is_array($mValue) && $iDepth <= self::MAX_DEPTH) {
			return array_map(static fn ($mItem) => self::plain($mItem, $iDepth + 1), $mValue);
		}

		return null;
	}
}
