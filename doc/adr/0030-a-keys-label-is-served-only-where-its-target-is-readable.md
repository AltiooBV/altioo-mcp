# 0030 — A key's label is served only where its target is readable

- Date: 2026-12-09
- Decided by: Guy Couronne, 2026-12-09 ("Hide it", on R28-4 of the live review of 2026-12-08)
- Status: accepted, amended 2026-12-09 (searches)

**Context.** The module stated two opposite rules. A search of `Attachment` returned `user_id_friendlyname: "claude"`, an iTop login,
to an account that is refused the class `User` as unknown everywhere else. `core_object_count` gave such a label as `null` ("the label
would be a read") and `core_object_history` asked `Readable()` before naming a target. iTop's own console does show that name, so it
was no reach beyond the account, but logins flowed to the model through one tool and not through the others.

**The decision.** One rule for every tool and both modes: **a field of an external key's target — its `_friendlyname`, and every other
external field through that key (`org_name`, `contact_email`) — is served only where the account may read the target.**

- Console: the class right (`UserRights`, read) and the object through the query a read by id runs, which is where iTop's silo applies.
- Portal: what the portal's scopes show this user (`ObjectAccess::Readable()`), never `UserRights` alone, which grants a portal user read
  on every class ([0006](0006-one-tool-surface-the-portal-is-a-policy.md)).
- A target of an excluded class, or the change log, is not readable here ([0012](0012-this-channel-can-exclude-classes-and-attributes.md)).
- An empty key names nothing and is served as it is. A name that cannot be shown to be readable is not shown.
- The field is **absent**, not `null`, in a read, a search row, a portal list and a write's `after.applied` and `changes` (it is
  decided in `ObjectSerializer::MayReadAttribute()`, which every route that serialises an object asks). The key's id stays.

**Narrower than iTop's console, on purpose.** An account that read a name in the console and no longer does here can ask
`core_object_get` on the target, which says whether it may read it.

**Cost.** One more query per key value on a read that names target fields, console mode.

Rejected: serving the name wherever iTop's console does, and documenting two rules. The count and the history already chose the
narrower one, and a login is what a steered agent would want.

Enforced by: `KeyTargetNameTest` (integration), `TargetReadableContractTest` (unit).

## Amendment 1 (2026-12-09): a field the read withholds is not searchable either

- Decided by: Guy Couronne, 2026-12-09 (live review, R29-1: not security, the same reasoning as R28-4).
- **Why.** A field the read withholds was still a field a condition could name: `user_id_friendlyname LIKE 'cl%'` on `Attachment`
  found rows and `'zzz%'` none, so a login was recovered a letter at a time from an account refused the class `User`. The same hole
  [0029](0029-a-custom-fields-attribute-is-served-through-its-handlers-form.md) closed for custom fields.
- **The rule.** A field of an external key's target whose class the account may not read (the class right in the console; an excluded
  class or the change log in both modes) is unknown to every filter, sort, group and OQL condition, in the words of a name the
  datamodel does not have, on every route. It is decided in `ObjectSerializer::IsUnsearchable()`, which each tool already asks in its
  own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)) and the OQL checker's reflection asks too, so a
  new route asks the one function.
- **Narrower than a read, in two places, on purpose.** A condition has no object to ask about, so what it can ask is the class.
  (a) In portal mode the scopes are per object and a join reaches target rows they never show, so **no** field of a key's target is
  searched there. (b) In the console, a class the account may read but whose objects a silo hides (an agent of another
  organisation) is still searchable: the read withholds that name, a filter on it is not stopped. That is a known limit, not a
  decision to serve it.
- **One exception, on purpose: `core_portal_list`'s search.** It keeps searching a key's name column (the caller's, the service's)
  as iTop's own portal searches the columns its lists show, including for a name a read withholds under this record. The portal
  itself shows and searches those names, which is also why R29-1 is not classed security. Decided by Guy Couronne, 2026-12-09
  ("Follow iTop's portal"). The exclusion filter ([0012](0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 3)
  still applies to it.

Enforced by: `KeyTargetNameTest::testAFieldOfAnUnreadableTargetIsUnknownToEveryFilterSortAndGroup` (integration), and
`ConditionRoutesContractTest::testEveryWayOfNamingAnAttributeInAConditionAsksWhetherItMayBeSearched` (unit), which holds that every way of naming an attribute in a condition asks
`IsUnsearchable()`.
