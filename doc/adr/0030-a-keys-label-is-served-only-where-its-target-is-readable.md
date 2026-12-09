# 0030 — A key's label is served only where its target is readable

- Date: 2026-12-09
- Decided by: Guy Couronne, 2026-12-09 ("Hide it", on R28-4 of the live review of 2026-12-08)
- Status: accepted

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
