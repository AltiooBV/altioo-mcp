# 0027 — The objects an external key accepts are one tool, and a refusal over a key says the first of them

- Date: 2026-12-04
- Decided by: Guy Couronne, 2026-12-04 ("A console user would see a list of agents (allowed values oql), but an MCP cannot see it, so it should be able to see to propose list to the interactive user"; "Go with the generic tool plus choices in refusals? Yes, go"; portal mode required)
- Status: accepted

**Context.** The console offers, for a key field, the objects the datamodel's own filter allows for *this* object: the agents of the
ticket's team, the services of its organisation's contracts. `core_class_schema` reported the target class and `dependsOn`, and nothing
that answered "which agents?". A model could only guess an id and be refused, or search the whole target class and be refused.

**The decision.**

- **One tool, `core_object_allowed_values`** (`class`, `attribute`, `id` and/or `values`, `stimulus`, `contains`, `limit`), read grade, `objects`
  toolset, in both modes ([0006](0006-one-tool-surface-the-portal-is-a-policy.md)). It builds the object in memory (an existing one, a copy of
  it with pending fields, or a new one), holds the fields to what a write would accept (`WriteValues`), and asks iTop's own
  `GetAllowedValuesAsObjectSet()`. Nothing is written. iTop ignores the text of the console's autocomplete there, so `contains` is applied to
  the names here.
- **Every row is read again** as a direct read would be, because the datamodel can ask for the list with all data allowed. In portal mode the list
  is the portal's own computation: the datamodel's filter intersected with the portal's scope (`ObjectAccess::Bounded()`, AllowAllData when
  the scope allows it, as `ObjectFormManager` does), for a field the portal's edit form, or the transition form of `stimulus`, lets the user
  set. A new object is built as a portal create builds it (`action` and `from_id`, as `core_object_create` takes them: the portal's create action decides the
  class and presets `org_id`, `caller_id` and the service), and asked of the create form. Amended 2026-12-04, at the maintainer's request: the first
  version of this record required `id` in portal mode.
- **The exclusions apply unchanged, and the joins of an administrator's filter are not a caller's query.** An excluded class, attribute or key
  target answers as unknown ([0012](0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 3 included: a name made of an excluded
  part is not served, and `contains` is refused then); so does a field whose filter names an excluded class or attribute, or binds an excluded
  field of the object (`:this->x`), in the tool and, as no list at all, in a refusal. The class the key points at must be one the account reads
  and bulk-reads, in the words of a direct read. A class the filter only joins is not asked
  ([0023](0023-a-query-may-not-join-a-class-the-account-may-not-read.md), Amendment 1).
- **Values that bind `:this` are checked as a write checks them** before they reach the object in memory: writable, among the values the
  datamodel allows, readable, and in portal mode in the portal's form and scope. A list is never computed from a value the account could not write.
- **A refusal over a key says the first ten.** A create, an update, a bulk write or a stimulus (dry run included) refused because a key is mandatory
  and empty, or holds a value its filter does not allow, ends with `'agent_id' accepts: 3 (Name), ...` and names the tool for the rest. It is
  computed by the same code with the same checks, and is **empty whenever the tool would not answer for that field**, so a refusal reads the same
  whatever an excluded or unreadable field points at. At most three lists per request (a bulk call refuses a row at a time), then a plain sentence.
  Names are untrusted text and land in the audit row's `refusal_text`, which has the standing of the parameters. A refusal has no `untrusted_text` field, so one that lists a name ends with `UntrustedMarker::UNTRUSTED_NAMES_NOTICE` (review 2026-12-09, R30-HA-1; decided by Guy Couronne, 2026-12-09, "Add all three"), once and only when a name is listed.
- **Not where the list would tell a hidden field**, since 2026-12-10: decided in [0004](0004-writes-follow-the-console-form.md), Amendment 5. The
  tool, and every list in a refusal, also ask `AllowedValues::HiddenRefusal()` of a stored object.
- **The checks stay where ADR 0014 puts them.** The tool asks `AllowedValues::Refusal()` in its own source, and so does every list in a refusal;
  that one shared helper carries checks, so it is taught to the contract tests by name and a test pins its body
  (`AllowedValuesContractTest`).

Rejected: a `choices` option on the existing tools (a second reading surface for each); OQL through the search (a model would need the
datamodel's filter, which can name classes the account may not read, and `:this` has no meaning there).

Enforced by: `AllowedValuesContractTest` (unit), `AllowedValuesTest` and `ObjectAllowedValuesTest` (integration), the surface snapshots.
