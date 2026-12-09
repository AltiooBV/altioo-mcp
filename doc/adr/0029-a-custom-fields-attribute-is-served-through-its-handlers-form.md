# 0029 — A custom-fields attribute is served only through its handler's form, for the current user

- Date: 2026-12-09
- Decided by: Guy Couronne, 2026-12-09 (fix it generically through iTop's own `CustomFieldsHandler` and Form API, in both modes; support for a
  particular extension is left to that extension or a pack; 2.2.0 only, no 1.x patch, no advisory)
- Status: accepted

**Context.** An `AttributeCustomFields` keeps a value that an extension's handler (`CustomFieldsHandler`) stores and renders. iTop Community's own
datamodel declares none. Combodo's *Customized request forms* (request templates, part of iTop Professional) declares one,
`UserRequest.service_details`, whose JSON, by its documentation, holds every field "including the one that were hidden to the user": fields of type
*Hidden*, withheld from an account that holds a profile of the template's `hidden_fields_profiles` (default *Portal user*). This module had no case for
the type, so `StoredValue::Of()` gave `AttributeCustomFields::GetForJSON()`, that is the handler's `GetAsJSON()`, and every route that returns a value
(a read, a search, a portal list, the history, what a write answers) served the hidden values to the portal user, and to a console user the form would
hide them from. iTop's portal never puts that value in a page: it renders the handler's *form*, built for the object and the user, and
`ApplicationHelper::GetAttDefClassesToExcludeFromMarkupMetadataRawValue()` lists `AttributeCustomFields` so that it is not in the page's markup either
(review 2026-12-08). Not reproduced live: the extension is not public and no test instance here has it.

**The decision.**

- **A custom-fields attribute is served only as its handler's form shows it to the current user**, in both modes, on every route that returns a value.
  `Service\Read\CustomFieldsView::Of()` builds the form as `AttributeCustomFields::GetForm()` does (`GetHandler()` over the object's values,
  `BuildForm()`, `GetForm()`) and walks it. A field is left out when `Field::GetHidden()` is true or it is a `HiddenField`, at any depth through
  `SubFormField`; a hidden sub-form goes whole. `ObjectSerializer::Value()` is the one place a value is rendered, and calls it before anything
  that would call `GetForJSON()`.
- **The shape is this module's own, because no handler's keys are assumed:**
  `{"fields": [{"code", "label", "value"}, {"code", "label", "fields": [...]}]}`, in the form's order. The labels are the form's. A password field's value is the
  mask, and a value that is no plain data (an object, a file) is `null`.
- **It fails closed.** A handler that throws, no value, no form, a form nested past eight levels: nothing is served for the attribute. A read gives `null`
  and lists the attribute in `_unreadable_attributes`; a write's answer says `null` for it in `changes` and `after.applied`, and leaves it out of `overridden`. The one exception
  thrown says only that, never a value or the handler's own message.
- **The history says that it changed, never what it held.** An entry of such an attribute keeps its attribute, its date and its author, and `from` and `to`
  are `null`, whatever operation recorded it (iTop's own `CMDBChangeOpSetAttributeCustomFields` keeps the old values whole in `prevdata`). A recorded value
  cannot be put through the form: the form decides by the object as it is now, and a field it shows today may not have been shown then.
- **It cannot be filtered, sorted, grouped or counted on**, in the words of a name the datamodel does not have, as a masked attribute cannot
  ([0012](0012-this-channel-can-exclude-classes-and-attributes.md), review 2026-11-18 RT-3): `ObjectSerializer::IsUnsearchable()`, asked in each tool's own
  source where it already asked `IsSensitive()` ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)). A condition reads the stored value,
  whatever the form shows. The attribute's value is marked as text others wrote.
- **Nothing here is specific to an extension.** No `template_id`, no `values`, no profile list. The write of such an attribute is as it was (iTop's
  `ormCustomFieldsValue`, the handler's own validation), and discovery of a template's fields, a request template's write shape and a misspelt field code that
  is silently dropped are for that extension or a pack to give. The deletion plan names objects and holds no attribute value.

**Rejected.**

- *Absent whenever the extension is installed, or for an account holding a profile in `hidden_fields_profiles`* (the review's option A). It names an
  extension's setting, loses what the form would have shown, and stops working the day another extension declares the type.
- *Filtering the handler's own JSON by its documented keys.* It assumes a shape this module cannot test against, and fails open when the shape changes.
- *Serving the history's old values through a form built for the current object.* The form's decision about a field is about now.

**Not covered.** Stated plainly. This was checked against iTop's own interface (`CustomFieldsHandler`, `Combodo\iTop\Form`) with a stand-in handler, and **not**
against Combodo's extension, which is not available here: whether its form marks every field its documentation calls hidden with `SetHidden()` or a
`HiddenField` (and builds from the current user) is that extension's, and is the one thing this rests on. A friendly name made of such a value is not
looked at. A notification the extension renders is Combodo's. A real handler on a real class is not tested: the integration suite puts a stand-in attribute
on `Organization` for the length of each test, and a CI that installs a datamodel declaring one could run the same assertions on it, with no datamodel in
the shipped module.

**Operator-visible.** A client that read a custom-fields value as the handler's JSON reads `{"fields": [...]}` instead (CHANGELOG, *Read before
upgrading*). Ships in 2.2.0 only; classified security because it served data the portal withholds, and handled like the other 2.2.0 fixes of the review
(SECURITY.md: almost no installs, no patch of 1.x, no advisory).

Enforced by: `CustomFieldsServedTest` (integration, on `tools/ci/never-skip.txt`: a read, a form that throws, what a write answers, the history, and
the filters, with a stand-in handler) and `CustomFieldsContractTest` (unit: the form is the one source,
the history step, and nothing else in `src/` calls `GetForJSON()` but `StoredValue`); `ConditionRoutesContractTest` (unit: every route that
builds a condition asks `IsUnsearchable()` or says why it need not, review 2026-12-09).
