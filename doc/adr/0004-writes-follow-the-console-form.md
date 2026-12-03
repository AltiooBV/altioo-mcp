# 0004 — A write may change only what the console's form would let the user edit

- Date: 2026-10-29
- Decided by: Guy Couronne
- Status: accepted
- Amended: 2026-11-28, a write also gives and keeps what the form makes mandatory (Amendment 1); 2026-11-30, what a
  transition asks for and may say (Amendment 2).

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

