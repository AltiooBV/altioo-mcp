# 0026 — In console mode, whoever may edit the host object may remove its attachment

- Date: 2026-11-24
- Decided by: Guy Couronne, 2026-11-24 ("for the attachment, won't it be better to check the object associated to and check if the user has right to edit this object linked, then has the right to remove attachment ?"; "Yes, record it")
- Status: accepted
- Amended: 2026-11-28, the tools that write objects do not write an attachment (Amendment 1); 2026-12-03, a removal is refused when the frozen-object check is gone (Amendment 2); 2026-12-09, the files that go with a deleted object are listed beside the plan (Amendment 3); 2026-12-09, a pack's delete tool says them too (Amendment 4); 2026-12-10, no file is added to a frozen object (Amendment 5).

Relates to [0011](0011-portal-mode-reads-and-adds-attachments.md), which stays as it is: **portal mode never deletes an attachment**. This
record is about the console's tools only.

**Context.** A person removes an attachment in the iTop console from the **edit form of the object it belongs to**. Read in iTop 3.2.3-3
(`itop-attachments/main.itop-attachments.php`): the form draws its removable list only when `$bEditMode && !IsReadonlyState($oObject,
$oObject->GetState(), ENUM_GUI_BACKOFFICE)`, and the removal is carried out when the host is saved, by `UpdateAttachments()`, which fires
`EVENT_REMOVE_ATTACHMENT_FROM_OBJECT` on the host, deletes the `Attachment` and writes a `CMDBChangeOpAttachmentRemoved` in the host's
history. Nothing in that path asks `UR_ACTION_DELETE` on `Attachment`; what gates it is the right to edit the host and the module's
read-only states (closed tickets, by default). `IsReadonlyState()` has no user condition, so an administrator is refused for a closed ticket
as well. This module's `core_object_delete` asked the delete right on the class and on the object, which refused a non-administrator who
could do it in the console (review 2026-11-23, B8), and, once the cascade check was narrowed for that, asked nothing about the host.

**The decision.** For `core_object_delete`, when the object is an `Attachment` (or a subclass), **the check on the host object replaces
`UR_ACTION_DELETE` on the class and on the object**. The host must exist, be readable and not excluded, be modifiable by this account (the
class right *and* a set of that one object, `UR_ALLOWED_YES`), and not be read-only for the back office. Every other class is as it was.
The check lives in the tool's own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)), for the dry run and the
real call. What is implemented, for each case:

- **The attachment's own `DEL_SILENT` change rows.** The cascade check exempts the "attachment added" row, and only it: the object deleted
  is an `Attachment`, the row is a `CMDBChangeOp`, every key the plan resets on it is a `DEL_SILENT` key to `Attachment`, and the row *as
  stored* points at this attachment (`DeletionCascade::WithoutItsOwnBookkeeping()`). iTop plans it as an update, not a deletion, because
  the key is nullable. Anything else the plan reaches is judged and refused as before.
- **The plan's root.** The plan lists the `Attachment` itself under deletions, which would be judged by `UR_ACTION_DELETE`. That one
  entry (root class and id, root an Attachment) is skipped, and only when the tool says its host check passed
  (`CheckDeletionRights(..., $bHostChecked)`); the rest of the plan is judged.
- **An unreadable or excluded host** (its class unknown, excluded under [0012](0012-this-channel-can-exclude-classes-and-attributes.md),
  not readable, or the object not visible) is answered "The object this attachment belongs to was not found." and names nothing.
- **An attachment with no saved host** (a draft upload: no `item_class`, or `item_id` below 1) is **refused**, the safe default.
- **An administrator** is not special: the same host check, and a closed ticket refuses them too, as the edit form does.
- **`core_object_bulk_delete`** keeps its own right, `UR_ACTION_BULK_DELETE`, and `checkBulkAllowed()` still asks `UR_ACTION_DELETE` on the
  class (shared plumbing, left as it is), so bulk deletion of attachments still needs the delete right on `Attachment`; **per row, the host
  check replaces the per-object delete right**. Bulk is therefore stricter than the single tool.
- **The host's history.** A real removal fires `EVENT_REMOVE_ATTACHMENT_FROM_OBJECT` on the host and writes the "attachment removed" line
  (`DeletionCascade::AttachmentRemoving()` / `AttachmentRemoved()`), as the console does. A listener of another extension can **veto** the removal as it can in the form: `EventService::FireEvent()` (iTop 3.2.3-3) rethrows what a listener throws, at once for an `EventException` and after the other listeners for any other, so the event is fired before the delete and a throw refuses it (the single tool answers a refusal, the bulk tool that row's outcome) without repeating the listener's message; the reason is in the instance log. A failure to write the line afterwards is logged and does not
  turn a deletion that happened into a failure.

**Consequences, honestly.** An operator who withholds the delete right on `Attachment` from a profile **no longer prevents** that profile
from removing attachments through `core_object_delete`, wherever it may edit the host; the console never asked that right either. To stop
removal, take away the edit right on the host, or the `objects` toolset or `core_object_delete` through `mcp_disabled_tools`. Conversely the
delete right on `Attachment` alone removes nothing from an object the account may not edit. A token's own grade, `AccessGrants`, the
read-only database check, the write cap and the exclusions are untouched. `core_object_attach` is **not** changed and stays stricter than
this: in console mode it asks modify on the host *and* create on `Attachment`. The two tools therefore answer differently for an account
that may edit tickets and cannot create attachments (it can remove one, not add one).

**Rejected.** Both rights together (delete on `Attachment` and edit on the host): stricter than the form it follows, and it is what refused
the console's own users. The delete right on `Attachment` alone: it lets an account remove files from objects it may not edit. A detach tool:
a second tool for one operation, against [0006](0006-one-tool-surface-the-portal-is-a-policy.md)'s one surface.

Enforced by (integration, `AttachmentAndDeletionPlanTest`): `testTheHostRightReplacesTheDeleteRightOnTheAttachment` (a `Portal user` edits
tickets and holds no delete right on `Attachment`, and removes the file; a `Change Approver` holds it and may not edit the host, and is
refused), `testAnAttachmentIsRemovedOnlyWhereItsHostAllowsIt` (modifiable host, read-only host, unreadable host, closed ticket, no host;
dry run and real; the history line), `testTheBulkToolAsksTheSameOfTheHost` and `testTheExemptionIsNarrow` (the plans a red pass asks about).

## Amendment 1 (2026-11-28): the tools that write objects do not write an attachment

- Decided by: Guy Couronne, 2026-11-28 ("D1 refuse"); the attach tool's refusal, 2026-11-30 ("Yes, keep it")

**Context.** The check above is asked by the tools that remove an attachment, and `core_object_attach` asks its own of the object it adds
to. The generic write tools wrote an `Attachment` as any other object and asked nothing of the object it belongs to. iTop types that object
as `item_class` (a string), `item_id` (an object key) and `item_org_id` (an integer), none an external key, so no rule about keys saw them,
and the account's rights on the class said create and modify. The review of 2026-11-27 (R27-RT-2) did this live, as a Support Agent
limited to one organisation: put a file on another organisation's ticket, which the same account reads as "not found"; moved a closed
ticket's file onto an open ticket and then deleted it; overwrote a closed ticket's file where it was. Neither ticket's history recorded
any of it, and the write cap counted none of it ([0019](0019-an-operator-can-cap-committed-writes-per-credential.md), Amendment 1). The
write into another organisation has been possible since 1.0.0; the way around a frozen object since 2.2.0, which introduced it. The 1.x
lines are not changed (2026-11-28, "D3 no").

**The console never edits an attachment as an object.** A file reaches an object through that object's edit form and leaves it the same way.

**The decision.** `core_object_create`, `core_object_update`, `core_object_bulk_create` and `core_object_bulk_update` refuse `Attachment`
and every subclass, for a dry run and for the real call, in both modes. The refusal names the two ways that ask the object:
`core_object_attach` to add a file and `core_object_delete` to remove one, each only where the connection serves it. Each tool asks
`AttachmentReservation::IsReserved()` in its own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)), before it
reads or writes the object. Reading, searching and fetching attachments are as they were.

**The attach tool's `att_code`.** Found while this was being fixed, and not in the review: `core_object_attach` with `class: Attachment`
and `att_code: contents` replaced the file of an existing attachment, asking the right to modify the `Attachment` and nothing of its
object, and so overwrote a closed ticket's file as well. It now refuses an `Attachment` as its object, with or without `att_code`. The
decision of 2026-11-28 named the four generic tools; this fifth refusal follows from the same rule and was confirmed on 2026-11-30.

**Consequences, honestly.** No tool of this module changes a stored attachment's file, name or object: to replace a file, remove it and
add one, which leaves both lines in the object's history. A client that moved or rewrote attachments through the generic tools is now
refused; iTop's REST/JSON `core/update` is not this module's and is unchanged. `core_class_list` and `core_class_schema` still report the
account's rights on `Attachment`, which `core_object_attach` and the delete tools use. `core_object_apply_stimulus` asks nothing more: an
`Attachment` has no lifecycle, so there is no transition to apply to one, which a test holds. A pack's tool that writes a class its caller
names asks the same ([doc/extending.md](../extending.md)). The rule on removal above is unchanged.

**Rejected.** Letting the generic tools write an attachment under the object check, on `item_class`, `item_id` and `item_org_id` at create
and on every field at update: a second implementation of one rule, for an operation the console does not offer. For the same reason,
letting `att_code` replace a stored file after asking the object it belongs to (2026-11-30).

Enforced by: `WriteRoutesContractTest` (unit: every tool that writes either refuses an attachment or asks its object) and
`AttachmentRoutesTest` (integration).

## Amendment 2 (2026-12-03): a removal is refused when the frozen-object check is gone

- Decided by: Guy Couronne, 2026-12-03 ("Yes, both"), taking the recommendation of session C on review 2026-11-27, R27-CF-1.

**Context.** The removal asks `AttachmentPlugIn::IsReadonlyState()` of the object the file is on, as the console's edit form does, so that a
closed ticket's files stay (`readonly_states`, closed tickets by default). That method is the module's own public helper, in no catalogue of
extension points, and the call was guarded with `method_exists()` so that a missing module is not fatal. The guard also meant that a release of
`itop-attachments` that removed or renamed the method turned the freeze off without a word: every closed ticket's files became removable
(`doc/itop-branch-notes.md` in the repository, section 13: the archive does not ship it).

**The decision.** `core_object_delete` and `core_object_bulk_delete` (per row) refuse to remove an attachment when `AttachmentPlugIn` exists
and `IsReadonlyState()` does not. The refusal says, in operator terms, that this iTop's attachments module no longer offers the check that
freezes the files of a closed object, and to remove the file in the console or update this extension; it names no attribute and nothing the
account may not read. Where the module is absent there is no attachment to remove and nothing changes. The three other internals that
section 13 lists are left as they are: a missing history line and a hygiene check on `core_object_attach` are not rights, and a removed event
fails loudly. Asked in each tool's own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).

Enforced by: `WriteRoutesContractTest::testTheDeletingToolsAskTheObjectAnAttachmentBelongsTo` (unit: the guard refuses, is ordered before the
question, and no longer lets the removal through), and `ItopAttachmentsInternalsTest` (integration: the method, the constant and the class are
there on the iTop the matrix installs).

## Amendment 3 (2026-12-09): the files that go with a deleted object are listed beside the plan

- Decided by: Guy Couronne, 2026-12-09 ("Own list"), on live review finding R30-1.

**Context.** Deleting a ticket removes its files, and the deletion plan does not say so. Read in iTop 3.2.2 (`itop-attachments`,
`OnDBDelete()` of its `iApplicationObjectExtension`) and in 3.3 (a listener of `EVENT_DB_AFTER_DELETE`): for **each object a deletion
removes**, the cascade's included, whose class is one of the module's `allowed_classes` setting (`Ticket` by default, subclasses too), the
module runs `SELECT Attachment WHERE item_class = <the object's class> AND item_id = <its id>`, as the current user, and deletes every row. It is outside
`DeletionPlan`, so `core_object_delete` answered `deleted: []` for a ticket whose two files went with it, an answer an assistant reads as "nothing else
goes", and files the host's frozen state forbids removing one by one (above) went with the ticket.

**The decision.** `deletionPlan.attachments` is a list of its own, not mixed into `deleted`: one entry per deleted object that has any, with
`class`, `id`, `count`, `files` (`id` and `filename`, up to 20, of those this account may read: the class and the one attachment, and `contents`
for the name) and `not_listed` (the rest, **counted and never named**). It is the same list on a dry run and on the real call, in both tools, asked
before the write by `DeletionCascade::PlanAttachments()` (in each tool's own source, above the simulate branch,
[0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)); the query is the module's own, asked as the caller, so what is listed is what is
removed. The names are text others wrote and carry the untrusted-text marker.

- **An excluded attachment is absent** ([0012](0012-this-channel-can-exclude-classes-and-attributes.md)). It is not counted and not named: when
  `Attachment` is excluded, a deletion that would remove any file is **refused, in the one sentence a cascade that reaches any excluded class
  gets** (it names no class), and a deletion with no file is not affected. A plan that shows less than what happens is how a delete goes wrong,
  and a count of excluded data would say it exists. With `contents` excluded the files are listed with their ids and no names.
- **Counted on the audit row** ([0019](0019-an-operator-can-cap-committed-writes-per-credential.md), Amendment 1). Each removed file is noted
  as an object written (`DeletionCascade::NoteAttachmentsRemoved()`, from what the database no longer holds), so `written_objects` and
  `changed_objects` have them and `core_my_activity` lists them. For the write cap they are cascade: counted afterwards, never in the call's own
  check, as the rest of a cascade is.
- **No new right is asked.** The account that may delete the ticket loses its files as in the console; the host checks above are for removing a file
  on its own.

**Rejected.** Folding the files into `deleted` (they are not what iTop plans, and a client that sums `deleted` would be wrong twice); counting an
excluded class's files without naming them (it discloses that excluded data exists and how much); refusing a ticket because the account may not
read its files (the console deletes them, and the count is the answer to what goes).

Enforced by: `DeletionAttachmentsTest` (integration: the dry run, the real call, bulk, the cap of 20, the excluded class and attribute, the audit
row's count) and `DeletionRightsContractTest::testTheFilesThatGoWithThePlanAreAskedBeforeTheDeletionAndSaidAfterwards` (unit).

## Amendment 4 (2026-12-09): a pack's delete tool reports and refuses over the files as the core tools do

- Decided by: Guy Couronne, 2026-12-09 ("All three", in one pull request), on live review finding R31-PA-1.

**Context.** Amendment 3 put the files in the plan through `DeletionCascade::PlanAttachments()`, which the core tools ask in their own source. A
pack's delete tool that serialised the plan the way its documentation said got `attachments: []` (the parameter's default said "none") though iTop
removed the host's files, and never refused when `Attachment` is excluded.

**The decision.** `PlanAttachments()` is on the public surface already (`DeletionCascade` is `@api`) and stays as it is; a core tool's signatures do not narrow
([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)). Three additions:

- `SerializeDeletionPlan()` called without the entries no longer reports none: it uses what `PlanAttachments()` answered for that plan, and otherwise
  asks now (and so refuses, for an excluded `Attachment`, on a dry run). After a real deletion nothing is left to find, which is why the method is asked before the write.
- `Testing\ElementContract::Violations()` warns about a pack tool graded as a delete whose own source, and that of its parents outside this module, never calls
  `DeletionCascade::PlanAttachments()`, at the level and in the shape of its warning about `WriteSummary` ([0019](0019-an-operator-can-cap-committed-writes-per-credential.md),
  Amendment 2); a pack that asserts an empty list in its own suite fails on it. That is the enforcement; a tool that deletes nothing that can host a file passes its plan, or null.
- `doc/extending.md` says it, under "Attachments".

Enforced by: `ElementContractCheckerTest` and `DeletionAttachmentsTest::testAPlanSerialisedWithoutItsFilesAsksForThem` and `testAPlanSerialisedWithoutItsFilesRefusesWhenTheyAreExcluded`.

## Amendment 5 (2026-12-10): no file is added to an object whose files are frozen

- Decided by: Guy Couronne, 2026-12-10 ("Yes, fix all three"), on local profile test finding R38-1.

**Context.** The console's form offers neither the upload nor the removal of a file on an object the attachments module freezes
(`readonly_states`, closed tickets by default). The delete tools asked that; `core_object_attach` did not. In console mode it stored a file on a
closed ticket, and the same account could then not remove it.

**The decision.** In console mode `core_object_attach` without `att_code` asks `AttachmentPlugIn::IsReadonlyState()` of the object, for the back office, on
a dry run and a real call, in its own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)). An administrator is refused too, as in the
console. Where the module is there and the method is not, adding is refused, as removing is (Amendment 2). Portal mode asked it already, for the
portal ([0011](0011-portal-mode-reads-and-adds-attachments.md)). A document attribute (`att_code`) is a field of the form and is held to the form's flags.

Enforced by: `WriteRoutesContractTest::testTheAttachToolAsksWhetherTheObjectIsFrozen` (unit) and
`AttachmentAndDeletionPlanTest::testAFileIsNotAddedToAFrozenObject` (integration, on the list of tests that may not skip).
