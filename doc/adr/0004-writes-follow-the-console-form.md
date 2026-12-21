# 0004 — A write may change only what the console's form would let the user edit

- Date: 2026-10-29
- Decided by: Guy Couronne
- Status: accepted
- Amended: 2026-11-28, a write also gives and keeps what the form makes mandatory (Amendment 1); 2026-11-30, what a
  transition asks for and may say (Amendment 2); 2026-12-10, a field is served and matched only where the object's form shows
  it (Amendment 3); 2026-12-10, a list of child objects never replaces one by a copy (Amendment 4); 2026-12-10, a write
  does not tell what a read hides (Amendment 5); 2026-12-10, only a person's transitions are applied, and a link's row keeps
  the columns it does not send (Amendment 6); 2026-12-10, a list's row is held to the rules of the object it stands for
  (Amendment 7); 2026-12-20, the history keeps a hidden field's changes and leaves out a hidden case log (Amendment 8).

The write tools used to accept any attribute iTop calls writable (`IsWritable()`), as REST
`core/update` does. Writable means only that the ORM will store a value. It does not mean that
the console's form would offer the field. So a single call could move a ticket to `closed`
without a transition, edit a field the lifecycle locks, reset an SLA timer, rewrite a case log,
or delete the children of a link set. Neither the per-attribute rights nor iTop's
`DoCheckToWrite()` stops any of these.

The decision is that `core_object_create`, `core_object_update`, `core_object_bulk_create`,
`core_object_bulk_update` and the `fields` of `core_object_apply_stimulus` hold each attribute to
what the console's form offers in the object's state. A create also cannot do what an update
cannot. Each refusal names the tool that can make the change.

- **The state attribute** is refused by every write tool. A transition is the only way to change
  it: `core_object_apply_stimulus`. A create starts in the initial state.
- **Lifecycle flags.** An attribute flagged hidden or read-only (`OPT_ATT_HIDDEN`,
  `OPT_ATT_READONLY`) is refused. For an update that means in the object's current state
  (`GetAttributeFlags()`). For a create it means in the initial state
  (`GetInitialStateAttributeFlags()`). A stimulus may also set any attribute its transition form
  would prompt for: one the target state flags must-change or must-prompt, or one it makes
  mandatory while it is empty. That is the rule of iTop's `DisplayStimulusForm()`.
- **Stopwatches** are refused. Any value written to one replaces it with a new, zeroed stopwatch
  (`AttributeStopWatch::MakeRealValue()`), which resets the SLA it measures.
- **Case logs** accept a string or `{"add_item": {"message": …}}`, and nothing else. The other
  JSON form replaces the whole log (`ormCaseLog::FromJSON()`), which erases earlier entries. A
  caller-supplied `date` backdates an entry, and a supplied `user_id` or `user_login` signs it
  as someone else.
- **Link sets** follow the console's rules. The set must be editable in an edit form
  (`edit_when` is `always` or `on_host_edition`), and `edit_mode` must not be `none`. An
  `add_only` set accepts additions only. The caller also needs rights on the linked class: create
  to add, modify to change. To remove, they need delete, or modify where removing only detaches
  the child. Removing an item from a direct set whose key cannot be null deletes the child
  object (`ormLinkSet::DBWrite()`), and that is a delete with no check of its own.
- **External keys** must be among the attribute's allowed values, worked out against the object
  with every requested value in place. The datamodel's filter (`<filter>`, such as an agent
  outside the ticket's team) used to be ignored, because `CheckValue()` checks only that the
  target exists.

Rejected: matching REST `core/update`. REST is written for integrations an administrator has
configured. This endpoint is driven by a model, with less supervision.

Rejected: answering with a warning instead of a refusal. A warning arrives after the write, and
nothing undoes a closed ticket or a deleted child.

Out of scope here: classes that store a credential (`AttributeOneWayPassword`). They are already
read-only through this endpoint (`AccessGrants`).

Enforced by: `EditPolicyTest` (unit suite) and `EditPolicyIntegrationTest` (integration suite).

## Amendment 1 (2026-11-28): a write gives what the form makes mandatory, and does not empty it

- Decided by: Guy Couronne, 2026-11-28, on the retest of that day (B13): refuse such a create ("yes"); "if only one
  allowed value, it's like a 'default', so maybe fill it"; "refuse" an update that empties such a field; in 2.2.0.

**Context.** A form also makes fields mandatory, by the lifecycle's flags. The console holds a user to that in the
browser; neither `CheckToWrite()` nor REST `core/create` does. So a dry run of a `UserRequest` without a caller answered
`valid: true`, and an update could empty the caller of an open ticket. Only a transition asked (`core_object_apply_stimulus`).

**The decision.**

- **A create** (`core_object_create`, each row of `core_object_bulk_create`) is refused, dry run and real, when an
  attribute the initial state flags mandatory (`GetInitialStateAttributeFlags()`, hidden ones aside) holds no value once
  the requested values are set and iTop has computed its own. The refusal names the attributes.
- **A single allowed value is filled in**, as the console's creation form preselects it, and listed in `filled`, and in `defaulted` as well (which also holds the
  datamodel's own defaults and computed values, so a choice made for the caller could not be told from them: retest of 2026-12-03). Only
  where the account may write the attribute and, in portal mode, reach what it points at, and never over a value the
  caller sent: one sent empty is refused.
- **As on the console, a mandatory attribute is not read-only on a create** (`GetFormAttributeFlags()`).
- **An update** (`core_object_update`, `core_object_bulk_update`) may not empty an attribute the object's current state
  makes mandatory. One that is already empty is not asked for, so an old object stays editable; the console's edit form
  would ask for it.
- **In portal mode** the fields are those the portal's create or edit form lets the user set and makes mandatory, by its
  own flags or the datamodel's. The stock portal's request form makes the service and subcategory mandatory so.
- **No refusal names an attribute this channel excludes** (ADR 0012), one the portal's form hides or shows read-only, or
  one the account may not read. A class whose initial state makes an excluded attribute mandatory cannot be created
  through this channel, decided by the datamodel and the setting alone and said in the setting's name, as for an
  excluded attribute iTop requires.
- `core_class_schema` marks these attributes `mandatoryOnCreate`, and `required_only` lists those without a default.
  `required` keeps meaning that the datamodel forbids null.

This endpoint is stricter than REST `core/create`, for the reason the record above gives.

Not covered: a transition, whose own rule is unchanged; a pack's tool, which asks the same with
`ObjectAccess::MandatoryOn()` and `EditPolicy` in its own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).

Enforced by: `MandatoryFieldsContractTest` (unit suite), `MandatoryFieldsWriteTest` and `PortalWriteTest` (integration suite).

## Amendment 2 (2026-11-30): what a transition asks for, and what it may say

- Proposed by the fix of review 2026-11-27, R27-HA-1.
- Decided by: Guy Couronne, 2026-11-30: a transition that needs an excluded attribute is refused, at the cost below
  ("ok to block it"), and portal mode applies a transition as the portal does, a hidden or read-only mandatory field left
  empty ("Yes, keep it").
- Kept here rather than in [0012](0012-this-channel-can-exclude-classes-and-attributes.md) because it is the rule for what a
  write makes mandatory, which Amendment 1 left open for transitions, and its portal half is not about exclusions.

**Context.** The refusal of a transition listed every mandatory attribute of the target state that was empty. With an
attribute excluded, a dry run, which is free and never counted by the write cap, named it and told whether this object
held a value in it; in portal mode it did the same for fields the portal's transition form hides.

**The decision.**

- **A transition whose target state makes an excluded attribute mandatory is refused**, dry run and real, for every
  object, in both modes. One sentence names the stimulus and both exclusion settings (`mcp_excluded_classes` and
  `mcp_excluded_attributes`, since the field may be excluded through its class) and sends the user to the iTop console,
  as the refusal of a create does (2026-12-02: that one names both too). "Excluded" is `ExclusionPolicy::ExcludesAttribute()`, so a key or a link set
  that can hold an excluded class counts (0012, Amendment 3), and the sentence names that setting there too, as the
  create's does. It is decided by the datamodel and the setting alone (`ExclusionPolicy::RefusalToTransition()`), asked
  once the stimulus is known and allowed and before any value is looked at, so the answer is the same whatever the object
  holds and whatever the caller sends. **Such a change is not offered, in either mode** (review 2026-12-03, R27-RR-1): `core_object_get` and the
  searches leave it out of `stimuli.available` and a refused delete does not suggest it (`ObjectGrades::StimuliOn()`), as the portal leaves it out
  of what it offers (`PortalPolicy`). `core_class_schema`'s lifecycle still describes the class's states and transitions: it says what the
  datamodel declares, it does not offer them.
- **In portal mode a transition asks only for what the portal's transition form lets the user set**
  (`ObjectAccess::MandatoryForStimulus()`; the portal adds to the form an empty mandatory field its definition leaves
  out). A field the form hides or shows read only, or the account may not read, is not asked for, so no refusal names it.
  The portal itself applies a transition with a hidden or read-only one empty: iTop checks only the values the user
  changed. Seen on iTop 3.2.3-3 through the portal's own controller: the stock reopen form hides `team_id` and
  `agent_id`, and a reopen with both empty went through, as did one with `team_id` shown read only by an altered form. So
  a portal connection may now apply a transition it was refused before, and leaves that field empty.
- On the console the transition's rule is otherwise unchanged. It is asked before the transition's actions run, so an
  attribute an action would fill counts like any other.

**The cost.** With `Team` excluded, every transition into a state that makes `team_id` mandatory is refused, **even when
the team is set**: on a stock request, every change into `assigned` or `pending` (`ev_assign`, `ev_reassign`,
`ev_pending`, `ev_reopen` of a resolved one). An operator who wants those changes made through this channel does not
exclude what they make mandatory.

Rejected: naming nothing and refusing only when the excluded attribute is empty. Transitions on a filled object would
keep working, but the answer would depend on the value, so that a dry run tells whether the excluded field holds one,
and "excluded is absent" ([0012](0012-this-channel-can-exclude-classes-and-attributes.md)) does not allow an answer that
varies with a value this channel never serves.

**Not covered.** A pack's tool that applies a stimulus asks both in its own source ([0014](0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).

**Lifted 2026-12-02** (review 2026-11-27, session C; the limits this paragraph listed and one more the portal's form showed,
the rule above applied to them and no decision of it reversed):

- *Flags a transition sets on itself, beside its target state's, were not asked for.* They are: the mandatory set is what
  iTop merges for the console's stimulus form (`MetaModel::GetTransitionAttributes()`), and the exclusion refusal reads the
  same two (`ExclusionPolicy::RefusalToTransition()` takes the state the transition leaves), so a transition's own mandatory
  flag on an excluded attribute is refused for every object like a state's, and named nowhere. What a stimulus may set
  follows the same merge (`EditPolicy`). No stock transition flags an attribute mandatory (they flag must-change and
  must-prompt), so this changes a datamodel that has added one.
- *An attribute the account may not write was named on the console, with the reason, even if it could not read it.* It is
  counted and never named ("1 attribute this account may not read"). The stock profiles have no attribute rights.
- *In portal mode the form's must-change comment was not asked for.* The portal's reopen form flags `public_log`
  must-change, which iTop's form field turns into a mandatory comment (the browser's form does not submit without one). The
  portal's kernel does not check it: it validates what the user changed, and an empty comment applied the reopen on iTop
  3.2.3-3. A portal connection is asked for the same as the form, a new entry in each case log its transition form flags
  must-change and lets the user write (`ObjectAccess::MustChangeForStimulus()`, console: none), whatever the log already holds.
  **A comment the operator excluded makes the change impossible here** (the 2026-12-02 review of session C found it): with `public_log`
  excluded on the ticket classes the form still asks for it, no comment can be sent or named, and asking would name the attribute.
  Such a change is refused for every object, whatever the call sent, and is not offered, on the object and in the class listing
  (`PortalForms::NeedsExcludedComment()`, read from the portal's own `PrepareFields()` with the excluded fields kept for the
  decision alone), as a change into a state that needs an excluded mandatory field is: the refusal is that of a change not offered
  and names nothing. Only a case log, and only one the form flags must-change.

Enforced by: `TransitionMandatoryContractTest` (unit suite), `TransitionExclusionTest`, `TransitionOwnFlagsTest` and
`PortalWriteTest` (integration suite, on the list of tests that may not skip, `tools/ci/never-skip.txt`).

## Amendment 3 (2026-12-10): a field is served and matched only where the object's form shows it

- Decided by: Guy Couronne, 2026-12-10, after the re-review of 2026-12-09 asked where per-object hiding applies. Asked
  whether console mode follows the details page or iTop's lists, exports and REST: "Like the details page". Asked how a
  filter treats a hidden value: "Match only where shown".
- Asked whether a class whose PHP decides its flags is checked object by object, at a cost: "Check each, with a cap",
  and "you don't know if someone adds a new field with hidden flag, so best to check it for each object".
- Kept here because it extends this record's rule from what a write may change to what a read may show: the form decides both.

**Context.** iTop hides a field on one object and shows it on another: the lifecycle's flags per state, or a class that
overrides `GetAttributeFlags()` / `GetInitialStateAttributeFlags()` in PHP. It is common on a stock install: on iTop 3.2.3-3
a `UserRequest` hides `agent_id` and `team_id` while `new`, and `solution`, `resolution_code`, `resolution_date` and
`close_date` until it is resolved; `Change` and `Problem` do the same. The console's details form honours it. iTop's lists,
bulk exports and REST do not (`OPT_ATT_HIDDEN` is read by the details form and its widgets, the activity panel, `DBObject`
and `MetaModel` only, on 3.2.3-3 and 3.3.0-1), so the same user reads such a field in a list column. Writes already follow
the form, per object (this record, Amendments 1 and 2); portal mode already serves a field only where the portal's view
form for that object shows it (`PortalAccess::ShownOf()`).

**The decision.** In both modes, this endpoint holds a field to the object's own form, as the details page does, not as
iTop's lists do:

- **A read** serves an attribute of an object only where that object's flags (`GetAttributeFlags()`, in its current
  state, with whatever its class's PHP decides) do not hide it. A hidden one is absent from that object, as an excluded one
  is (ADR 0012), on every route that serves an object's values: the reads, the searches, a write's `after`. History
  entries follow the page's activity panel: Amendment 8.
- **A filter, a sort, a count's group and `core_object_find_by_name` match a value only where it is shown.** For a field
  the lifecycle hides in some states, the condition also requires one of the states where it is shown, added to the query
  itself, so a hidden value never matches, never orders a row and never makes a group. For a class whose PHP overrides
  the flag methods, which no query can express, each object a condition on its fields matched is asked after the query,
  and one where the field is hidden is dropped as if it had not matched.
- Filtering by agent, team or closing date keeps working: it finds the objects where the details page shows that field.
- **A hidden value reads as "none", as iTop stores it for that type**: `0` for a key, `''` for a text, `NULL` for a date, a
  list of values or a field read through a key. So `agent_id = 0`, iTop's own way to ask for unassigned tickets, finds a
  new request, whatever agent it holds (decided by Guy Couronne, 2026-12-10, after the re-review of that day found that
  it missed them all, R32-3). Every object that hides the field reads the same, so the answer says nothing of the value.
- **A sort** on such a field puts the objects that hide it last, in id order; **a group** counts them with the objects
  that hold no value.
- **A file** is a field like another: `core_object_get_document` answers one the object's form hides as one that is not there.
- **A row of a link set** is the linked object: it leaves out what a read of that object leaves out, so a person's
  `tickets_list` does not give a new request's agent (live check of 2026-12-10, R33-1; fixed rather than recorded as an
  exception, Guy Couronne, the same day). A set written back keeps the stored value of a column the read left out (one the
  caller sends is refused: Amendment 5): iTop copies every column of the row it is sent, and would empty it (`UnservedColumns`).
- **A class whose PHP decides its flags** has a `GetAttributeFlags()` of its own, or a listener on
  `EVENT_DB_SET_ATTRIBUTES_FLAGS`, which iTop's own `GetAttributeFlags()` asks for more flags. Both are looked up on the
  running instance and both count when a parent class has them, so a datamodel's new one counts without a list. A condition, a join, a group or a find by name on it
  asks each object matched, at most 5,000 per call; above that the call is refused and asks for a narrower filter. The
  cap is the operator's setting `mcp_max_objects_checked`, since what a server and database can afford differs from one
  instance to the next (Guy Couronne, 2026-12-10). A sub-query on such a class is replaced by the ids of its objects that pass. A union's
  branch that reads such a class is narrowed the same way, and the cap counts all its branches together. A sort on it walks
  the objects in order only as far as the page needs. On stock iTop
  `Oauth2Client` hides `authorization_state` and its two tokens this way, on every client class below it. `Person`'s
  override only makes fields read only, so it costs a check per object and drops nothing; it runs a query per person only
  in demo mode.

- **In portal mode** `core_portal_list` leaves a hidden column out of the row and does not look for the caller's words in
  it, and a count by group reads it as empty. Which columns are searched stays as decided for
  [0030](0030-a-keys-label-is-served-only-where-its-target-is-readable.md), Amendment 1.

Where it stops:

- A condition the datamodel or an administrator wrote (a portal scope, a key's value-set filter) is not the caller's and
  is not rewritten, as for ADR 0023, Amendment 1.
- History entries keep the changes of a hidden field, and leave out a hidden case log (Amendment 8).
- For a class whose PHP decides its flags, an OQL condition is held to every field it reads, so an `OR` whose other
  branch matched does not keep an object that hides one of them, and a condition for "none" does not find it either.

This endpoint is stricter than iTop's lists, exports and REST on purpose: the details page is the screen that decides what
a user is meant to see of one object.

Rejected: following iTop's lists, exports and REST (no per-object check on console reads). Parity with every other route,
and no code; but the agent would show what the object's own page hides.

Rejected: refusing to filter, sort, count or find on any field hidden in some state. Simple, but on a stock `UserRequest`
it ends "the tickets of this agent" and "closed since".

Rejected: per object on reads only, filters left class-level. A value hidden on one object could still be read one prefix
at a time by filtering on it, as R30-RT-2 showed for masked values.

Enforced by: `ConditionRoutesContractTest` (each route that matches a caller's condition calls `FormHiding::Guard()`, and
`ObjectSerializer::MayReadAttribute()` asks `FormHiding::HiddenOn()`; unit suite), `LinkedRowsContractTest` (the rows of a
link set; unit suite) and `FormHidingTest` (integration suite,
on the list of tests that may not skip).

## Amendment 4 (2026-12-10): a list of child objects never replaces one by a copy of it

- Decided by: Guy Couronne, 2026-12-10, on the live check of that day (R34-1 to R34-3) and the two refusals proposed for
  it, with their cost: "Go, fix all three".

**Context.** A link set is written as its complete list, and a row has no id. In an n-n set that does not matter: a row is a
link, and iTop finds it again by the object it points at (unless the set allows several links to one object: Amendment 5). In a 1-n set the rows are objects of their own, and iTop knows
a stored one only by a row that matches it in every column. Some columns cannot be sent: a stopwatch, a case log, a
computed status. So a request's `related_request_list`, sent back as it was read less what iTop refuses, detached the child
and created a second request with the same reference and an empty log; a work order with a log went the same way, and a
network interface whose comment was edited in its row was deleted and created again. The dry run and the answer showed one
row like the one sent. Seen on iTop 3.2 and 3.3, and with the code of 2.1.0.

The decision, for a 1-n set, on a dry run and a real write:

- **Where the console only attaches and detaches** (`edit_mode` `add_remove`: the child requests, problems and changes of a
  ticket, the customers of a delivery model), a row that would create an object is refused. The refusal and the schema's
  `writeHint` say to set the key on the child (`parent_request_id`). A shorter list still detaches.
- **Elsewhere, a list that would both remove and create is refused**, and the refusal names the tools that change, add and
  remove the object itself. A list that only adds, or only removes, is written as before.

When iTop refuses a row, the answer names every column of it that iTop does not take, so one correction is enough.

The cost: one call no longer swaps a child for another, and a ticket's work orders cannot be added through its list once
one of them has a log. `core_object_create` with the key to the ticket does it.

Rejected, for now: an `id` in each row, read and written. It would let a list be edited in one call, but it is a new
contract for every list, where the child's own tools already do the work.

Enforced by: `LinkedRowsContractTest` (unit suite) and `ChildRowsTest` (integration suite, on the list of tests that may not skip).

## Amendment 5 (2026-12-10): a write does not tell, or empty, what a read leaves out

- Decided by: Guy Couronne, 2026-12-10, on the independent review of that day (R35-1 to R35-11) and the remedies proposed
  for it: "fix all".

**Context.** Amendment 3 holds reads and searches to the object's form. A write told the same values, on a dry run: a
list's row with the right hidden value was the stored row, and with a wrong one a new row, which is refused; a key given as
a query or a criteria object found its target by a hidden field. And a list sent back still emptied columns the caller had
not seen, where the portal's table has fewer columns than the link, or where iTop knows a link only by its whole row.

The decision, in both modes, on a dry run and a real write:

- **A row that sends a column its stored object does not show is refused, whatever the value**, before the rows are compared.
  A row that stands for no stored object is not held to this.
- **What a row does not show** is also what the portal's table does not have (`ObjectAccess::ServedRowColumns()`). It is
  kept, so adding a contact leaves the role and "do not notify" of the others as they were.
- **A set that allows several links to one object** (a device's network connections) is refused when it would delete a link
  with a column not shown and create another to the same object. The link itself is changed with `core_object_update`.
- **A key given as a query or a criteria object is a search**: it is guarded as every other one, a hidden value reads as
  "none" there, and iTop is given the id found, never the search
  ([0023](0023-a-query-may-not-join-a-class-the-account-may-not-read.md), Amendment 2).
- **A 1-n list is a condition on the child's key.** An object whose form hides that key is not in the list, as a search on
  the key does not find it, and a list written back leaves it where it is. On stock iTop: a team's `tickets_list` does not
  hold the new requests.
- **The values of each row added or changed are checked before the write**, as iTop checks them when it writes the row, and the refusal
  names the list, the row and the column. A rule of the row's own class is still asked only by the write, since it may
  read an object that a create has not stored yet.
- **The objects a key accepts are not listed where the list would tell a hidden field** (Guy Couronne, 2026-12-10, "Yes, fix
  both", on the check of the code against this record: R37-1, R37-2). A request's agents are its team's members, so the
  list told the team a new request does not show. `core_object_allowed_values`, and the list in a refusal, answer for a
  stored object only where its form, or the form of the stimulus named, shows the key and each field the key's filter
  reads from the object (`AllowedValues::HiddenRefusal()`), in one sentence whatever the object holds. A field the caller
  gave is theirs. With `ev_assign` the list is given, as that form shows the team. The filter itself is still not rewritten.
- **`changes` leaves a hidden field out**, where it named each one as masked (some thirty on a new request). For a
  transition, hidden is asked of the state it leads to, so the agent being assigned is in it. A field the account may not
  read is still named and masked: the write does touch it, and whoever approves the dry run should know.

Enforced by: `ConditionRoutesContractTest`, `AllowedValuesContractTest` and `WriteToolContractTest` (unit suite),
`LinkRowGuardTest`, `RolledBackCreateTest`, `PortalLinkRowsTest`, `ObjectAllowedValuesTest` and `FormHidingTest`
(integration suite, on the list of tests that may not skip).

## Amendment 6 (2026-12-10): only a person's transitions, and a link's row keeps what it does not send

- Decided by: Guy Couronne, 2026-12-10 ("Yes, fix all three"), on local profile test findings R38-2 and R38-3.

**Context.** iTop declares two kinds of stimulus: those a person applies (`StimulusUserAction`) and those it applies by itself, when a
deadline passes or a parent is resolved (`ev_timeout`, `ev_autoresolve`). The console offers only the first kind. An administrator
passes `IsStimulusAllowed()` for both, so this channel offered and applied the second. And a contact sent as
`[{"contact_id": 3}]`, the form `writeHint` shows, had its other columns put back to their defaults: "do not notify" was turned off by adding
another contact.

The decision:

- **A transition iTop applies by itself is neither offered nor applied**, whoever asks. `core_object_apply_stimulus` refuses it and lists the
  others, `core_object_allowed_values` refuses it as `stimulus`, an object's `stimuli` leaves it out, and it does not make the transition tool
  served ([0028](0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md)). Portal mode did this already.
  `core_class_schema` still has it: there it says how an object reaches a state, not what the caller may do.
- **In an n-n list, a column a row does not send keeps its stored value**, where iTop finds the stored link by the object it points at.
  To reset a column, send its value. A link left out is still removed, and a new link still gets the defaults. A list that allows
  several links to one object, and a 1-n list, are matched by whole rows, and Amendments 4 and 5 hold for them unchanged.

Enforced by: `WriteReachContractTest` (unit suite), `AfterWriteReadBackTest` and `LinkRowGuardTest` (integration suite, on the list of
tests that may not skip).

## Amendment 7 (2026-12-10): a list's row is held to the rules of the object it stands for

- Decided by: Guy Couronne, 2026-12-10 ("Yes, fix them"), on the independent review of that day (R39-1, R39-2, R39-3, R39-4, R39-6).

**Context.** The rules above were asked of the attributes a call names, and a list is one attribute: what its rows hold went to iTop
unasked. A work order sent in a ticket's `workorders_list` took a log entry dated 2001, mentions past `mcp_max_mentions`, a formula and
the state `closed`, each refused when the work order is created by itself. And a correct list could lose what was stored.

The decision, in both modes, on a dry run and a real write, at any depth (`RowValues`, asked by `WriteValues::Validated()` and
`EditPolicy::RefusalForLinkSet()`, so the bulk tools and packs have it too):

- **A log entry, a mention and a secret** in a row are refused as on the object, from what was sent.
- **The state, a field the form locks, a stopwatch and a formula** are refused where the row adds or changes the value. A list sent back with
  one more row is not refused for what its other rows already hold, and a new row may name a value that is the default.
- **A stored link to an object the account may not read can be sent back** (n-n lists, console): its id is served
  ([0030](0030-a-keys-label-is-served-only-where-its-target-is-readable.md)), and refusing it left only its removal. Only a row iTop takes for that stored link, unchanged, is taken
  back, one row per stored link: in a list known by its object, a row holding what the link holds in each column it sends; in a list that allows
  several links to one object, one holding it in every column. Only the columns the caller is shown are compared: one it is not shown is kept or
  refused as in any other row, whatever it holds, so the answer says nothing of it. A new link to such an object, a second one, or an edited one is refused as before,
  in the words of an object that does not exist, and one left out is still removed. One limit is iTop's: its ticket class loads each contact marked `do_not_notify`, and each CI marked `manual` or
  `not_impacted`, as the user, so saving a list that keeps one the user may not read fails, in the console too, and nothing is written.
- **In a list that allows several links to one object**, a link is not deleted for another to the same object that loses what the stored
  one holds: a column the row leaves out where the stored link holds something other than a new link's default (an object sent as its id
  alone, or a row without its `connection_type`), or one the row sends with no value where the stored link holds one.
  Such a row is sent whole, as `writeHint` now says. A whole row with an edited value is still accepted, also one edited to a column's default.
- **An object named twice** in a list that holds one link per object is refused.

Not covered: the values a key's filter allows are still not asked of a row's keys
([0012](0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 6). Left for later: R39-5, a 1-n list whose child hides its key, which no stock list allows to be written.

Enforced by: `LinkedRowsContractTest` (unit suite) and `LinkRowGuardTest` (integration suite, on the list of tests that may not skip).

## Amendment 8 (2026-12-20): the history keeps a hidden field's changes, and leaves out a hidden case log

- Decided by: Guy Couronne, 2026-12-20. Asked whether to keep the history of hidden fields but leave out the entries of a hidden
  case log: "Yes, do that".

**Context.** Amendment 3 left history entries open. The details page has two rules for them, read in iTop 3.2.2-1. Its activity panel lists
the changes of a field without asking its flags (`ActivityPanelHelper::GetCMDBChangeOpEditsEntriesForObject()`). A case log it
handles apart: it skips the log's change rows, and shows the log's own entries only where the form does not hide the log
(`ActivityPanel::AddCaseLogTab()`). `core_object_history` served both alike, and it takes the text of a log entry from the object,
since iTop keeps none in the change log. So it served the text of a log that neither the page nor a read of the object shows.

The decision, for `core_object_history`:

- **The changes of a hidden field stay**, with their values. A stock request hides its `solution` once it is reopened, and that is when
  the earlier one is needed.
- **A case log the object's form hides now is absent**: its entries are not served, `total` does not count them, and `att_code` naming it
  is answered as an attribute the class does not have.
- Portal mode keeps its own narrower rule, the fields the portal's view form shows; the case-log rule holds there too.

Its limit: the last change of a hidden field can say the value it holds now. The details page says it to the same user. A value that nobody
may see here is the operator's to exclude ([0012](0012-this-channel-can-exclude-classes-and-attributes.md)), and the history honours that.

Rejected: leaving out every hidden field's changes. One rule for reads and history, but stricter than the page, and the record of who
changed what would come and go with the object's state.

Rejected: saying that a hidden field changed, without its values. It names a field that a read treats as absent, and the page shows the values.

Enforced by: `ObjectHistoryContractTest` (unit suite) and `FormHidingTest` (integration suite, on the list of tests that may not skip).
