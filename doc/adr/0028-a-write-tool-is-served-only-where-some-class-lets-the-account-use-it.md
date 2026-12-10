# 0028 — A tool that writes an object is served only where some class lets the account use it

- Date: 2026-12-04
- Decided by: Guy Couronne, 2026-12-04 (on the profile pass's PF-9, then extended to delete and the bulk tools)
- Status: accepted, amended 2026-12-08 (the transition tool names the account's transitions) and 2026-12-09 (a read tool in portal mode)

**Context.** The profile pass of 2026-12-04, run on stock iTop 3.2.3 and 3.3.0 with one account per profile, found that an account is
served write tools no class lets it use (PF-9). iTop 3.3's *Configuration ReadOnly*, *Ticket ReadOnly* and *Service Catalog ReadOnly*
grant no create, no modify, no delete and no transition on any class, and were served `core_object_create`, `_update`, `_delete`, the
three bulk tools, `core_object_apply_stimulus` and `core_object_attach`, with a token of scope `MCP`. Every call was refused, so nothing
was reached (2,992 replays on 3.3, none through), but the assistant of someone who may write nothing was offered a way to try, and the
instructions told it how. The same holds in part for *Configuration Manager*, *Document author* and *Service Manager*, which may apply
no transition and were served `core_object_apply_stimulus`. The one lever, the token's scope (`MCP-read`), is not tied to the profile.
The precedent is on `main`: `core_object_bulk_delete` is not served when no class passes bulk delete, delete and read
(review 2026-11-23, C6), because the tool refuses every class and the answer is the same for the whole request.

**The decision.** In console mode, each of this module's own tools that writes an object is **served only when at least one class would
let the current account past the rights that tool asks of a class**, every profile the account holds counted together (`UserRights`
answers for them all, so a console account that also holds *Portal user* is granted `ev_close` and `ev_reopen` and keeps the transition
tool). Absent from `tools/list` and from the registry the SDK routes by, it is answered as an unknown tool when called by name, as every
element that is not served is. Decided where the served set is decided, `ServedElements::isHidden()` through
`cannotSucceedForThisCaller()`, and read from the tool's own source by `Service\Server\WriteReach`, class by class, skipping what every
tool skips (abstract, not served under [0012](0012-this-channel-can-exclude-classes-and-attributes.md), the change log):

| Tool | Served when some class is readable and… |
|---|---|
| `core_object_create` | may be created |
| `core_object_bulk_create` | may be created and modified in bulk (no bulk create right exists; the bulk modify one stands in, as the tool asks) |
| `core_object_update` | may be modified |
| `core_object_bulk_update` | may be modified, and in bulk |
| `core_object_delete` | may be deleted; **or**, by [0026](0026-whoever-may-edit-the-host-may-remove-its-attachment.md), the account reads `Attachment` and may modify a class the attachments module serves, since editing the host is what removes its attachment |
| `core_object_bulk_delete` | may be deleted, and in bulk (unchanged) |
| `core_object_apply_stimulus` | has a lifecycle the channel serves, may be modified, and has a transition `UserRights::IsStimulusAllowed()` lets the account apply |
| `core_object_attach` | may be modified, and either `Attachment` may be created on it and the attachments module serves the class, or it has a document attribute the account may write |

- **No fixed word, profile or class.** The rule asks iTop what the account is granted, not what a stock iTop grants: another iTop may
  have no transitions at all (the tool is then served to nobody), a custom profile is judged by its own grants, and a transition under
  a name nobody here has heard of counts.
- **Console mode only.** Portal mode already serves what the portal offers, and is not narrowed by console rights. The portal applies a
  transition only when `UserRights::IsStimulusAllowed()` allows it first (`itop-portal-base/portal/src/Helper/SecurityHelper.php:174-190`),
  so a console account that also uses the portal loses nothing: what it may not do in the console, the portal would not offer either.
- **Packs are not asked.** Only this module's own tools, found by their identifier and where their class is defined
  (`CoreElement::IsOwn()`), as for the rule it extends. `core_set_obsolete_data` is the person's own preference and stays served to every
  account.
- **Only what the account is granted.** What is not a grant stays the tool's, per call, in its own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)):
  the access-granting barrier, the exclusion of a required field, the write cap ([0019](0019-an-operator-can-cap-committed-writes-per-credential.md)),
  the object-level rights and every value. A database in read-only mode is asked first and the answer is "served": `UserRights` says no
  to every write while it lasts, so the rule would empty every account's list for as long as an instance is under maintenance, and a
  client that caches the list would not get the tools back; the tools say why on each call. This also settles the one case the
  previous rule got the other way round, `core_object_bulk_delete` under a read-only database. The rule only hides what no class can
  pass, so it never hides what could succeed.
- **Told, not left to be found out.** The instructions of an account served no tool that changes an object say so in their first lines,
  and why: its iTop profiles grant it no write (`ServedAccess::WRITES_BY_RIGHTS`), beside the scope and the settings. For that purpose
  `core_set_obsolete_data`, which is write-graded and still served, is not a tool that changes an object.
- **Fixed when the client connects.** The list is built per request and a client lists once, so a change to the account's profiles
  reaches a session only when it reconnects, as for a scope or a setting. The instructions already say that a tool that is expected and
  missing means the user must reconnect.

**Rejected.** Leaving it to the token's scope: nothing ties the scope to the profile, and an operator would issue `MCP-read` to every
account that may write nothing, by hand. Fixed words or profile names in a description or a rule ("no re-open here"): another iTop has
other transitions, and a description that names one is wrong there (PF-2). Deciding on the first profile, or on the profile the token was
minted for: iTop grants by the account's whole set. Asking the object-level right: it needs an object, and the answer is not the same for
the whole request.

**Operator-visible.** An account that reads and writes nothing, or may apply no transition, finds those tools gone from its client, and the
CHANGELOG says so. `core_current_user` reports what is served, so it no longer lists them. The cost is a pass over the classes per tool,
once per request, measured at under 5 ms for the account with the least (all classes asked, none passing).

Enforced by: `WriteToolsServedWhereUsableTest` (integration: every profile the running iTop ships is served exactly the writing tools its
grants let it use, and the cases it derives from them: no write, writes and no transition, no delete, no bulk right, a transition granted
by another profile of the same account, portal mode, a pack's tool, a read-only database; what is still served refuses per class as
before), `WriteReachContractTest` (unit: the rights each tool asks in its own source are the ones `WriteReach` mirrors), and
`NoWriteToolServedTest` (unit) for the instructions. The mirror is kept by hand: a tool whose own checks change changes `WriteReach`
with it, and the contract test fails until it does.

## Amendment 1 (2026-12-08): the transition tool names what the account may apply

- Decided by: Guy Couronne, 2026-12-08 (profile pass of 2026-12-04, PF-2)

**Context.** A person's words for a transition led to no tool: `core_object_apply_stimulus` is described as applying "a lifecycle
stimulus (state transition)", which is nobody's way of asking for one.

**The decision.** No fixed word in any description, because another iTop has other transitions; the instance's own labels instead.
In console mode the tool's description lists the labels (`ObjectStimulus::GetLabel()`, in the account's language) of the transitions
this account may apply, from the classes and rights the rule above walks: each label once, sorted, at most fifteen, then "…". The list ends the description, so the steps it gives (`core_class_schema` first, the dry run) come before it however long it is. A class
the channel does not serve and a state attribute that is excluded give none ([0012](0012-this-channel-can-exclude-classes-and-attributes.md)).
A stimulus iTop declares internal (`StimulusInternal`) is not listed: no person asks for one. Since 2026-12-10 it is not applied either, so it
does not make the tool served ([0004](0004-writes-follow-the-console-form.md), Amendment 6). Portal mode is unchanged, since
`core_class_list` gives the labels there. Like the tool list, it is fixed when the client connects.

**Cost.** One more pass over the classes per request, and on a stock iTop about 190 bytes of description for an administrator.

Enforced by: `TransitionDescriptionTest` (integration, labels read from the running iTop), `TransitionClauseTest` and
`ContextBudgetTest` (unit).

## Amendment 2 (2026-12-09): `core_object_allowed_values` in portal mode

- Decided by: Guy Couronne, 2026-12-09 (the go on the backlog of the live review of 2026-12-08, R28-3)

**Context.** On a portal connection with no create action and no edit form that lets the user set a key, every call of
`core_object_allowed_values` was refused (no `action` to prepare a new object, no key field on the edit form), and the refusal sent the
client to `core_class_list` for a create action that connection is never listed. The rule above is about tools that write; this one is
read grade, but it is a tool that is only a way to fill a field of a write.

**The decision.** In portal mode `core_object_allowed_values` is **not served when no call could succeed**: no create action is
listed for the connection (`core_class_list`'s `create_actions`), no offered class has an edit form that lets the user set an external
key, and no offered class has a transition to ask for one. Asked coarsely (a transition's own form is not read), so it is never hidden
where a call could succeed; decided in `ServedElements::isHidden()`, from `PortalDescription::OffersAKeyToFill()`. The console is
unchanged: the tool asks a read right only, and there every key can be asked about. A portal that cannot be read does not hide it.
The refusal for a missing create action says that the connection is offered none, instead of pointing at a list that has none.
Like the tool list, it is fixed when the client connects.

Enforced by: `AllowedValuesPortalServedTest` (unit, the decision in `ServedElements` and the helper it asks) and the integration
`ObjectAllowedValuesTest`.

