# AGENTS.md — working in this repository as an assistant

For any AI assistant, whichever harness it runs in — Claude Code, Codex, Cursor, Copilot,
Gemini, Cline, Aider, a DeepSeek or local model behind one of those, or a person pasting
context into a chat window. Several tools load this file by name without being told to, which
is why the repository brief lives here rather than under a vendor's filename; `CLAUDE.md`
imports it for the one tool that looks elsewhere.

**It is deliberately thin.** The development guide's §0 forbids a second copy of anything the
repository already states — a duplicate is a future contradiction with nobody assigned to
notice it — so almost everything below is a pointer rather than a summary. Follow the pointers.

## 1. Read the development guide before the first edit

[`doc/itop-extension-guide.md`](doc/itop-extension-guide.md), §0 ("Repository context — MUST
read first") and "Using this guide" (rules 1–8). It covers what an iTop extension may and may
not do, it sets the precedence order between the repository's own files, and it names which of
them to read before writing anything.

**It is the generic guide** — the same document in every repository that adopts it, knowing
nothing about this one, which is why it is not the file you are reading. Everything it says that
could expire is in [`doc/itop-branch-notes.md`](doc/itop-branch-notes.md) instead, dated.

**In Claude Code this is enforced.** A hook in `.claude/settings.json` refuses the session's first
`Write` or `Edit` in this repository until the guide has been read. A refusal pointing here is that
hook, not a fault: read the guide and repeat the edit. What it can and cannot check is in the header
of [`tools/hooks/guide-gate.sh`](tools/hooks/guide-gate.sh).

## 2. The guide governs documentation-only changes

Its §0 precondition for writing **any** document into this repository is to list `doc/` and
`.github/` first and confirm you are not duplicating one that is already there. A task that
touches no PHP is still in scope, and `CONTRIBUTING.md` says so under "The rules every change is
written to".

This file exists because that was got wrong: a code-of-conduct task was judged out of scope for
the guide without the guide being opened, so the `doc/` listing never happened and a pull request
template went in restating `CONTRIBUTING.md` instead of linking it. Do not repeat it.

## 3. Disclose yourself in the pull request

Required, not optional, and `CONTRIBUTING.md` under "AI-assisted contributions" says what comes
with the disclosure. The commit trailer it specifies is load-bearing rather than ceremonial —
the same file explains why under "How this extension is built". Never omit or rewrite it.

## 4. Two things about this tree that nothing else states

- **`vendor/` is untracked and can lag `composer.lock`.** A red unit suite is a stale vendor
  tree before it is a bug. Compare `vendor/composer/installed.json` against the lock and run
  `composer install` before believing a failure: `mcp/sdk` sat a minor behind once and produced
  two failures that read as protocol bugs.
- **The PHP you are running may be outside the declared range.** `composer.json` declares it and
  `config.platform.php` pins resolution to the floor, so composer will not warn you. Say which
  PHP a result came from, and use the Docker runner `CONTRIBUTING.md` names for the real range.

## 5. If your harness has its own instruction file

Add a pointer to this file, never a copy. As of writing: Claude Code reads `CLAUDE.md` (present,
and a one-line import of this file), Gemini CLI `GEMINI.md`, GitHub Copilot
`.github/copilot-instructions.md`, Cursor `.cursor/rules/`, Cline `.clinerules`, Windsurf
`.windsurfrules`. Check your own tool's documentation rather than trusting that list — it moves.
DeepSeek has no convention of its own; what applies is whatever harness runs it.

## 6. What ships and what does not

Neither this file nor `CLAUDE.md` is in the release archive, and neither is the guide. The guide
is kept out for two reasons, `exclude.txt` says which; these two for one of them only. They
describe how this repository is worked on, and an administrator unpacking the archive in a
maintenance window has no use for instructions addressed to whoever edits it.

## 7. Agent skills

Settings agent skills read here.

- **Guide:** [`doc/itop-extension-guide.md`](doc/itop-extension-guide.md) — §1 above.
- **Review:** [`review/review-personas.md`](review/review-personas.md) — the guide's passes plus
  the ones this repository adds, for the agent calling the endpoint, each iTop profile doing its own
  work through it, the client organisation's end-user behind it, the counterpart reading what it
  wrote, and the people whose data it reads. Findings go beside it and are
  gitignored; only the list is tracked.
- **Decisions:** [`doc/adr/`](doc/adr/), one numbered file per decision. Read the ones touching
  your change before writing it, and do not reverse one without a new record superseding it.
  The one most easily undone: a capability is one tool in both modes, so add no `core_portal_*`
  copy of a console tool — `core_portal_list` is the only portal-only one ([0006](doc/adr/0006-one-tool-surface-the-portal-is-a-policy.md)).
  Also: a create gives every attribute its form makes mandatory (a single allowed value is filled in and listed in `filled`, and in `defaulted` too), and an
  update does not empty one; each writing tool asks `ObjectAccess::MandatoryOn()` and `EditPolicy` in its own source, and no refusal
  names an excluded or portal-hidden attribute ([0004](doc/adr/0004-writes-follow-the-console-form.md), Amendment 1). A transition into a
  state that makes an excluded attribute mandatory is refused for every object, and portal mode asks only for what its transition form
  lets the user set: `ExclusionPolicy::RefusalToTransition()` and `ObjectAccess::MandatoryForStimulus()` (0004, Amendment 2). A field the object's own form hides
  (its state's flags, or its class's PHP) is absent from that object, and a filter, sort, group or find by name matches it only where shown
  (elsewhere it reads as iTop's own "none", `0` for a key, so `agent_id = 0` finds a new request);
  stricter than iTop's lists and REST on purpose; a route that matches a caller's condition calls `FormHiding::Guard()` in its own
  source, and a read asks `FormHiding::HiddenOn()`, for each row of a link set too, whose unserved columns a write keeps (`UnservedColumns`) (0004, Amendment 3).
  The history keeps a hidden field's changes, as the details page's activity panel does, and leaves out a hidden case log, whose text is the object's own (0004, Amendment 8).
  A 1-n list never replaces a stored child by a copy: a row has no id, so one that does not match in every column is a new object, refused by
  `ChildRows::RefusalToReplace()` (0004, Amendment 4).
  Also: a write tells nothing a read hides: a list's row that sends a column its stored object does not show is refused whatever the value, what the row
  does not show is kept (`UnservedColumns`, `ObjectAccess::ServedRowColumns()`), and a 1-n list leaves out a child whose form hides its key (0004, Amendment 5).
  Also: only a `StimulusUserAction` is offered or applied, for an administrator too, and in an n-n list a column a row does not send keeps its stored value (0004, Amendment 6).
  Also: a value inside a list's row meets the rules it meets on the object itself (case log, mention, secret, formula, state, locked field): a new value rule
  in `WriteValues::Validated()` goes in `RowValues` too (0004, Amendment 7).
  In console mode `core_object_attach` refuses an object whose files the attachments module freezes, as the delete tools do (0026, Amendment 5).
  Nor does a key's list: `AllowedValues::HiddenRefusal()` is asked before `Choices()`; and a write's `changes` leaves a hidden field out, asked of the state
  a transition leads to (`FormHiding::HiddenAfter()`), while one the account may not read stays named and masked (same amendment).
  Also: write nothing but iTop's own line into `CMDBChange.userinfo` — no `(MCP: …)` suffix, or the
  anonymizer misses the entry ([0009](doc/adr/0009-the-change-line-is-the-users-plain-name.md)).
  Also: the files iTop removes with a deleted object (outside its plan) are `deletionPlan.attachments`, never `deleted`, asked before the write
  and counted on the audit row; a deletion that would remove files while `Attachment` is excluded is refused ([0026](doc/adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 3).
  Also: a refused write's audit row records the class and ids the call named (`attempted_objects`) and its comment, from the call's own
  arguments in `CallLog`; a class the account is not served is left out of it ([0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 7).
  Also: a bulk write's refused rows are recorded where a whole-call refusal is: `AbstractBulkTool::report()` tells `AttemptSummary` which rows it refused, the row's
  `attempted_objects` lists them (class and id only), and a call that refused every row is an `error` row ([0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 8).
  A pack's delete tool asks `DeletionCascade::PlanAttachments()` before the write, and `ElementContract` warns when it never does ([0026](doc/adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 4).
  Also: classes and attributes an operator excludes are **absent** on every route, in both modes, for every grade, never refused
  with a different word, and a setting that cannot be honoured stops the endpoint ([0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)):
  a new tool or surface that returns object data asks `Service\Rights\ExclusionPolicy` (a key or link set typed on a parent of an excluded class is excluded whole, and so is a friendly name made of an excluded part: Amendment 3; `obsolescence_flag` stays served, a documented limit: Amendment 4; an attribute excluded on a class is excluded on every parent of it, declared there or not: Amendment 5; a key whose accepted values follow excluded data is refused whatever the value, asked in each writing tool's own source before any value, with `ExclusionPolicy::RefusalToSetKeys()`: Amendment 6). The one lift is an account holding an exempt profile,
  never a token scope, a client name or a portal user ([0013](doc/adr/0013-an-exempt-profile-is-served-what-is-excluded.md)).
  Also: in console mode whoever may edit an attachment's host may remove the attachment, and that host check replaces the delete right on
  `Attachment` in `core_object_delete` (per row in the bulk tool, whose own bulk right stays); a frozen host, an unreadable one and a draft with no
  host refuse, and portal mode still never deletes ([0026](doc/adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md)). No tool that
  writes an object writes an `Attachment`: each asks `AttachmentReservation::IsReserved()` in its own source, `core_object_attach` refuses one as
  its object, and a new write tool goes on `WriteRoutesContractTest`'s list (0026, Amendment 1).
  Also: the objects an external key accepts are one tool, `core_object_allowed_values`, and a write refused over a key lists the first ten; both ask
  `AllowedValues::Refusal()` and never answer where an excluded or unreadable field would differ ([0027](doc/adr/0027-the-objects-a-key-accepts-are-a-tool-and-a-refusal-says-them.md)).
  Also: `core_my_activity` is the one thing portal mode serves that the portal has no screen for — an account's own trail, not
  a precedent; add no other ([0010](doc/adr/0010-portal-mode-serves-the-users-own-activity.md)).
  Also: portal attachments are read and add only, gated by the host object and the portal's form, never by UserRights on
  `Attachment`, and never a delete ([0011](doc/adr/0011-portal-mode-reads-and-adds-attachments.md)).
  Also: a tool's security checks stay in its own source, where the contract tests read them; shared code carries plumbing
  only, and a core tool's signatures never narrow, since packs subclass them ([0014](doc/adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).
  Also: `src/` follows Combodo's layer folders and `LayerDependencyTest` holds the one-way order, with an empty baseline: a
  class imports only the layers below it ([0015](doc/adr/0015-2-0-lays-out-src-as-itop-does.md)).
  Also: `@api` is `src/Api/` plus every class `src/Core` depends on and the types their public signatures name, listed in
  `PublicSurfaceTest::EXTRA_SURFACE`; a new dependency of a core element goes on that list with `@api`, never around it,
  and every other class says `@internal` ([0016](doc/adr/0016-what-the-core-tools-use-is-public.md)).
  Also: a fix for a supported pre-2.0 minor is a patch on each `release/1.N` branch it applies to (cut from that minor's latest tag on
  the 2.0.0 tag day), carried with the CHANGELOG name table across the break and never written afresh; each tree is tested by its
  own matrix, and no minor's fix is folded into 1.3.x alone ([0018](doc/adr/0018-a-fix-for-a-1-x-minor-is-made-on-its-own-release-branch.md)).
  Also: the write cap `mcp_max_writes_per_hour` is off by default, counts objects per credential from the audit rows' `written_objects`, and
  refuses every write (never reads) when it cannot be honoured; each writing tool asks `WriteCap::RefusalFor()` in its own source and a gateway
  is still recommended for call volume ([0019](doc/adr/0019-an-operator-can-cap-committed-writes-per-credential.md)). Each writing tool also says
  what it committed (`WriteSummary`), since iTop keeps no history of some classes, and that only ever adds to the count (0019, Amendment 1); a pack's write tool must say it too, and `ElementContract` warns when it never does (0019, Amendment 2).
  Also: `mcp_token_max_days` bounds a console-mode token's lifetime, off by default, in its own gate; above 0 an application token
  (`UserToken`, no expiry) is refused, and a malformed value refuses every token login, never reads as off ([0020](doc/adr/0020-an-operator-can-bound-how-long-a-console-token-lives.md)).
  Also: an agent that writes with no person reviewing it runs under its own iTop account named as automated; that name is
  the disclosure, so mark nothing in the change line or the entry for an assistant's help ([0021](doc/adr/0021-an-autonomous-agent-writes-under-its-own-account.md)).
  Also: portal mode serves a pack's element only when it implements `PortalAware` **and** the operator lists it in
  `mcp_portal_extensions` (empty by default; a malformed value opens nothing); a portal-aware element asks
  `ObjectAccess::Current()`, never `UserRights` alone ([0017](doc/adr/0017-a-pack-element-may-serve-the-portal-when-the-operator-lists-it.md)).
  Also: an OQL query may not join or sub-query a class the account may not read: every class the parsed query names is asked like the
  selected one, on every route that takes OQL, in the words of a direct read; each tool asks `UserRights` in its own source
  ([0023](doc/adr/0023-a-query-may-not-join-a-class-the-account-may-not-read.md)).
  A key in a list's row takes an id only, and a key's query or criteria object is a search: iTop is handed the id `ExternalKeyPolicy::RefusalFor()` found, never the search (0023, Amendment 2).
  Also: a key's value-set filter, which an administrator wrote, is not caller OQL: `core_object_allowed_values` computes it as iTop does (joins not
  asked, exclusions absent, `values` checked like a write); [0023](doc/adr/0023-a-query-may-not-join-a-class-the-account-may-not-read.md), Amendment 1.
  Also: an `MCP-advisory` credential is not served a pack's write-graded tools (absent, answered as unknown); core tools rehearse
  through `DryRun::Simulated()`, so decide it in `ServedElements::isHidden()` and add no per-pack exception ([0022](doc/adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md)).
  Also: in console mode each of this module's own object-writing tools is served only when some class would let the account past the
  rights that tool asks of a class, every profile counted together (`Service\Server\WriteReach`, asked from `ServedElements::cannotSucceedForThisCaller()`);
  `core_set_obsolete_data` and portal mode are not asked, nor is a pack's tool, and a read-only database serves as before. Name no profile,
  class or transition in the rule or in a description (the transition tool lists the instance's own labels: Amendment 1), and a tool
  whose own checks change changes `WriteReach` with it ([0028](doc/adr/0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md)).
  Also: a pack throws `Api\ToolRefusal::Because()` and `Api\ResourceRefusal::Because()`, never the SDK's exception classes (they are `final`, and the SDK moves
  them); the SDK's 0.9 names are aliases in `sdk-aliases.php` until 3.0, and an SDK release that renames another name a pack can reach adds it there with its
  test ([0024](doc/adr/0024-the-pack-contract-names-this-modules-exceptions.md)).
  Also: every core resource and resource template has a tool twin over the same handler, served wherever the resource is
  (same toolset, no extra profile, portal mode only if the resource has it, read grade); a new resource adds its tool and its
  pair to `ResourceToolTwinTest::TWINS` ([0025](doc/adr/0025-every-resource-has-a-tool-twin.md)). So does every core
  prompt, since a prompt is something a person starts and the model cannot: its tool shares the prompt's handler, toolset and
  `Offered()`, and goes in `PROMPT_TWINS` (0025, Amendment 1).
  Also: an `AttributeCustomFields` is served only through its handler's form for the current user (`Service\Read\CustomFieldsView`, called from
  `ObjectSerializer::Value()`): a hidden field is not served, a form that cannot be built serves nothing, its history entries carry no values, and it is
  unknown to every filter, sort and count (`ObjectSerializer::IsUnsearchable()`, asked in each tool's own source); assume no handler's keys, and leave
  support for one extension to that extension or a pack ([0029](doc/adr/0029-a-custom-fields-attribute-is-served-through-its-handlers-form.md)).
  Also: a field of an external key's target (its `_friendlyname`, `org_name`, any external field through the key) is served only where the account may read
  the target, on every route and in both modes, decided in `ObjectSerializer::MayReadAttribute()`, and unknown to every filter, sort and group by the class right (`IsUnsearchable()`, Amendment 1); narrower than iTop's console on purpose ([0030](doc/adr/0030-a-keys-label-is-served-only-where-its-target-is-readable.md)).
  Also: a core tool's description is the same text on every instance, so it matches its `tools-manifest.json` hash; what an instance adds goes in the server
  instructions, never a description, and `core_object_apply_stimulus`'s transition labels are the one exception ([0031](doc/adr/0031-a-tool-description-is-the-same-text-on-every-instance.md)).
  Also: in portal mode `core_object_allowed_values` is served only when a create action is listed or a portal form lets the user set a key (`PortalDescription::OffersAKeyToFill()`,
  [0028](doc/adr/0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md), Amendment 2).
