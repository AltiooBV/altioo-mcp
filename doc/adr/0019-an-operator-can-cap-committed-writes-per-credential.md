# 0019 — An operator can cap the objects one credential commits in an hour

- Date: 2026-11-12
- Decided by: Guy Couronne, 2026-11-12 (accepted the recommendation: an opt-in cap, default off), on backlog item H-1
- Status: accepted
- Reverses in part: the 2026-11-05 implementation brief §9 ("gateway outside, no in-process hook for now"). The gateway
  stays the answer for call volume; this adds a limit it cannot give.
- Amended: 2026-11-28, a write iTop keeps no history of is counted as the tool says it (Amendment 1); 2026-12-02, every pack write tool says it and the contract checks it, and 2026-12-03 a tool that writes no object says so with `NoteNothing()` (Amendment 2); 2026-12-09, the files a deletion takes with it are said too (see [0026](0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 3).

**Context.** The reviews since 2026-11-05 (H-1, R-6) found that a steered or hostile agent holding a write-grade
token commits writes as fast as it can call, up to 100 objects per bulk call. A web-server limiter counts requests and
cannot tell a write from a read, nor a dry run from a commit. The token is known only to iTop.

**The decision.** `mcp_max_writes_per_hour`, default **0 (off)**, so nothing changes on upgrade. Above 0 it is the
most objects one credential may have created, changed, deleted, moved through a stimulus or attached to in a rolling hour.
It **complements** rate limiting at a gateway and does not replace it: the gateway still limits calls, concurrency and
addresses; this limits committed objects.

- **What counts.** Objects, not calls: a bulk call counts its objects. A dry run never counts and never asks. An
  attachment counts its host object. A delete counts the object asked for; what the cascade takes with it is recorded
  in the change and counted afterwards, so it can make the next call refuse sooner, never this one. A link row is an
  object and is counted before the write (see "Link rows are objects" below).
  *2026-11-19, Guy Couronne: a bulk update that sends link sets keeps its upper bound,* objects × (1 + the link entries the
  call sends), since the objects are not loaded to tell which entries each already holds (create, update and stimulus are
  exact). Its refusal says the count is an upper bound and that splitting the call helps (`WriteCap::UPPER_BOUND_NOTE`).
  Rejected: loading every object of a bulk call to count exactly, a read per object before a write the operator wanted capped.
  *2026-11-20, Guy Couronne (re-review N-4): a bulk update counts the rows it can remove as well.* The bound counted the entries the
  call sends and not the rows it takes away, so `"contacts_list": []` on N tickets asked for N while every link row of every ticket went:
  one call could remove an unbounded number of objects against a small cap. The bound is now, per object, 1 + the entries sent, plus the
  rows each named link set holds now over all the ids (`WriteCap::LinkRowsHeldBy()`: **one counting query per link set**, no object loaded,
  and none at all when the cap is off). It stays an upper bound (an entry an object already holds is counted twice) and the refusal says
  so. A link set that cannot be counted refuses the call, as every count the cap cannot read does. A create, an update and a stimulus
  were already exact, removals included (`LinkRowsOf()` compares the set before and after).
- **Bulk is refused whole, before it starts.** A bulk call asks once for all its ids; if it would pass the cap nothing is
  written. The alternative, a partial bulk, leaves an operator reading which half was committed. A call larger than the cap
  itself says so, since waiting would never free enough room.
- **Per credential, on what the audit row already records.** A personal token (`personal_token_id`; this is also what an
  `altioo-oauth-server` grant is, ADR 0003), else an application token (`user_token_id`), else the user's own rows that
  carry no token (`user_id`: a console session or Basic). Two tokens of one user are two budgets; a user's token calls never
  spend the user's session budget. Rejected: per user, which would make a person's second, legitimate token share the first
  one's hour. OAuth was read, not exercised live.
- **Counted from the audit rows, by a column the controller writes.** `AltiooEventMCPService.written_objects` is the
  number of distinct objects among the `CMDBChangeOp` rows of the call's own change, filled in by `CallLog`, so the count
  is what iTop recorded and not what a tool said: a pack tool that never asks is still counted, and its credential's next
  call is refused. Rejected: `CMDBChange` rows alone (no token on them, so only a per-user count); a counter table of our own
  (a second thing to purge and keep in step); parsing `changed_objects` text (cut at 50 objects). `mcp_audit_retention_days`
  is in whole days, so it never purges inside the hour.
- **What it cannot do, and fails closed on.** When the audit trail cannot be trusted to hold the count, **every write is
  refused and the reason logged**: `log_mcp_service` off, `log_mcp_level` at `error` (successful calls leave no row), `tools/call`
  absent from `log_mcp_method`, a credential that cannot be named, an unreadable count, or a malformed setting (anything
  but a non-negative integer, which would otherwise read as "off"). **Only writes stop, not the endpoint:** ADR 0012 stops
  everything because an exclusion that is not honoured leaks data on every route; a write cap not honoured exposes
  nothing a read could, and taking reads down would add an outage for no safety. The refusal names the setting and says
  reads are not affected.
- **Where it is checked (ADR 0014).** Each writing tool calls `Service\Rights\WriteCap::RefusalFor($iObjects)` in its own
  source, once the call is known to commit and before it writes; no shared helper hides it. `WriteCapTest::testEveryWritingToolAsksTheCap`
  discovers the tools through the registry and reads PHP tokens, and requires the call before `ChangeTracking::Explain()`.
  One named exemption, `core_set_obsolete_data`: a display preference of the caller's own, with no change and no object.
  A core tool's signatures do not change (ADR 0014). A call allowed is reserved for the rest of its request, so a request
  carrying several calls cannot spend the room twice.
- **Link rows are objects, and are counted before the write.** A create, an update or a stimulus asks for the object plus the
  link rows its call would add, change or remove (`WriteCap::LinkRowsOf()`, read from the object's own link set once its values
  are set; a complete list that repeats rows already there counts none of them); a bulk create asks for its rows plus every
  link-set entry they send, and a bulk update for each object plus the entries the call sends, an upper bound since it does not
  load them (`WriteCap::LinkEntriesIn()`). Review 2026-11-18, HA-8: they were counted only after the write, so one call with 19
  entries committed 20 objects against a cap of 3. The delete cascade stays counted afterwards.
- **A pack (ADR 0016).** `WriteCap` is `@api` and on `PublicSurfaceTest::EXTRA_SURFACE`; `doc/extending.md` says a pack's
  write tool asks it with its object count.
- **The refusal** is one line: the cap, the setting's name, how many more the call would write and the minutes until
  enough of this credential's oldest writes leave the hour. It never names another credential or another count.

**Known limits, not hidden.** Calls running at the same moment can each pass before either row is written, so the
overshoot is bounded by the concurrency times 100 objects; a gateway limiting concurrency closes it. A row lost to a failed
audit write is a call not counted (logged in `error.log`). Rows written before the upgrade hold 0, so the first hour after
turning the cap on starts empty.

**Enforced by:** `WriteCapTest` (the decision: counting, a dry run not asking, bulk refused whole, the malformed setting,
the unreadable trail, the contract above) and, in the integration suite, `WriteCapIntegrationTest` (cap 2: the third
committed update refused, a dry run answered, a second token unaffected).

## Amendment 1 (2026-11-28): a write iTop keeps no history of is counted as the tool says it

- Decided by: Guy Couronne, 2026-11-30 ("Yes, keep counting"), over refusing such classes; the fix list of the review of
  2026-11-27 (R27-HA-2) offered both.

**Context.** `written_objects` and `changed_objects` were read from the `CMDBChangeOp` rows of the call's change. iTop writes
none for a class below `CMDBObject`, nor for an attribute it is told not to track. So the row of such a write said nothing had
changed, `core_my_activity` said the same, and the cap counted nothing: with a cap of 4 one token created and overwrote
attachments without limit, and with a cap of 3 an administrator created five `KeyValueStore` rows, updated one and deleted it,
each counted 0.

**What iTop keeps no history of**, on the stock datamodel of iTop 3.2.3-3 (simple ticket management, with its sample data):

- Classes the object tools let an account with the rights write: `Attachment` (since
  [0026](0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 1, only by adding and removing a file),
  `BackgroundTask`, `BulkExportResult`, `DBProperty`, `InlineImage`, `KeyValueStore`, `ModuleInstallation`, `ShortcutOQL`,
  `TemporaryObjectDescriptor`, `UserDashboard`, `WelcomePopupAcknowledge`, `appUserPreferences` and `iTopOwnershipToken`. Of the
  profiles tried (Administrator, Support Agent, Configuration Manager, Portal user), only an administrator could write one other
  than `Attachment`.
- Classes already refused: the `Event` family (this module's audit class among them), the `AsyncTask` family, `SynchroLog`,
  `SynchroReplica` and `lnkActionNotificationToContact` (access-granting), and the change log itself.
- Attributes of tracked classes: `last_update` of `UserRequest`, `Change` and `Problem`; `export_count`, `export_last_date` and
  `export_last_user_id` of `QueryOQL`; the token attributes of `PersonalToken` and of the OAuth clients (access-granting).

**The decision.**

- Each core write tool says what it committed, once it has, through `Service\Audit\WriteSummary`: a create the object; an update
  the object, when attributes were pending; a delete every object the deletion removed, the cascade's included, and for an
  attachment the object it belonged to; `core_object_attach` the object the file is on or whose attribute holds it. A write that
  fails after iTop committed it is said too.
- The controller counts both: every object of the call's change, as before, and each object said that no operation of that change
  names (the same root class and key). Nothing is counted twice, and a dry run says nothing. `changed_objects` names them too, so
  `core_my_activity` lists them.
- What iTop records is counted whether or not a tool says anything, so a pack tool that never asks is still counted for all of
  that. A pack tool that writes what iTop keeps no history of and does not say so is not counted:
  [doc/extending.md](../extending.md) asks it to. `WriteSummary` is `@api` and on `PublicSurfaceTest::EXTRA_SURFACE`.

**Known limits.** A history-less object a cascade only changes (a key it clears) is not counted. A history-less link class written
through a link set would be counted before the write (`LinkRowsOf()`) and afterwards only through its owner; no stock link set has
one. What iTop writes around a call on its own (notifications, queued mail, inline images) is not the call's write and is not
counted. `core_object_apply_stimulus` says nothing of its own: it moves an object through its lifecycle, and no stock class with a
lifecycle is history-less, which a test holds. `core_set_obsolete_data` stays exempt: it writes the caller's own preferences.

**Rejected.** Refusing the history-less classes in the generic tools: it takes an administrator's use away and leaves the untracked
attributes uncounted. Counting every row iTop writes during a request, from its write events: notifications, queued mail and a
token's use counter would be counted as the caller's writes.

Enforced by: `WriteRoutesContractTest` (unit: every tool that writes says what it wrote, or is named as an exception),
`ChangeSummaryTest` (the two sources as one count) and `AttachmentRoutesTest` (integration: such a write is counted, listed and
held to the cap).

## Amendment 2 (2026-12-02): every pack write tool says what it wrote, and the contract checks it

- Decided by: Guy Couronne, 2026-12-02 ("Yes, add it"), to "Add the pack contract check for write counting to session C?".
  Proposed 2026-11-30 after Amendment 1 left the pack's side to [doc/extending.md](../extending.md) alone.

**Context.** Amendment 1 counts a write iTop keeps no history of only when the tool says it through `WriteSummary`, and could only
ask a pack author to. A pack tool that never asks is not counted for such a write: the audit row, `core_my_activity` and the cap
miss it, which is the gap the amendment closed for the core tools.

**The decision.** `Testing\ElementContract::Violations()` warns about a pack's write tool (annotated not read-only) whose own
source, and that of its parents outside this module, never calls `WriteSummary::Note()`, `NoteUpdate()` or `NoteDeletion()`:
the same level and shape as its warning about `DryRun::Simulated()` (review 2026-11-18, PA-1), read from the PHP tokens.

- **A warning fails the pack's suite.** A warning is in `Violations()`, and a pack asserts that list is empty, so a pack whose
  write tool never says what it wrote now fails its contract test. That is the enforcement.
- **The rule becomes universal on the pack's side.** A static check cannot tell which classes a tool writes, so every write tool
  says what it committed, as every core write tool does. For a class iTop does track it counts nothing twice (Amendment 1), so it
  costs nothing for the common case.
- Core tools are not affected (their own source is not read), nor read-only tools, nor a subclass that replaces nothing of a parent
  that says it. Necessary, not sufficient: it catches the tool that never says it, not the one that says it wrongly.
- **A write tool that writes no iTop object at all** (a preference of its own, as `core_set_obsolete_data` does in core, which
  `WriteRoutesContractTest` names as an exception) says so with `WriteSummary::NoteNothing()`: one `@api` method, `@since 2.2.0`, that records and
  counts nothing and that the contract accepts in place of the three others. Decided by Guy Couronne, 2026-12-03 ("Yes, both"), taking the
  recommendation of session C over annotating such a tool read-only (a lie to the grade: it would be served to a read-only token) and over
  leaving it warned. A tool that writes an object says what it wrote instead; `NoteNothing()` says it wrote none, and a static check cannot tell
  whether that is true, as it cannot tell which classes a tool writes: it asks the author to say.

Enforced by: `ElementContractCheckerTest` (unit suite: a tool that never says it is warned, each way of saying it passes, `NoteNothing()` included).
