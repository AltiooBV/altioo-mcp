# Security

This extension adds an authenticated HTTP entry point to iTop and lets a language model act
through it. That deserves a page of its own, so that the people who have to approve the
install can read what it does before it is on their instance.

> **Filling in a security or procurement questionnaire?**
> [doc/security-summary.md](doc/security-summary.md) answers the standard set — SBOM and
> licences, provenance, vulnerability process, footprint and least privilege, data processing —
> on one page, assembled from this file and the README so that you do not have to.

## Reporting a vulnerability

Report it privately, through either channel:

- **GitHub** — [Report a vulnerability](https://github.com/AltiooBV/altioo-mcp/security/advisories/new)
  on `AltiooBV/altioo-mcp`. Preferred: it keeps the report, the discussion and the
  eventual advisory in one place, and it works without you having to trust an email route.
- **Email** — <security@altioo.com>, if you would rather not use GitHub, or if you cannot
  reach it.

What we commit to:

| | |
|---|---|
| Acknowledgement | Within **5 working days** |
| Assessment, with a severity and a plan | Within **10 working days** of acknowledgement |
| Fix or documented mitigation, confirmed high severity | Within **90 days** of acknowledgement |
| Credit | In the CHANGELOG entry and the advisory, unless you ask us not to |

If 90 days pass without a fix or an agreed extension, publish. We will not ask you to sit on a
report indefinitely, and a deadline that only one side can move is not coordinated disclosure.

Please do not open a public issue for a suspected vulnerability. Include the iTop version, the
extension version (`MCPModule::VERSION`, also sent to clients as `serverInfo`), the PHP version,
and the request that reproduces it.

**Out of scope**, because they are decisions rather than defects: iTop's own permissions
letting a user reach something you did not expect (that is what `mcp_allowed_profiles`,
`mcp_capabilities` and the token scopes are for); a model being talked into calling a tool it
was allowed to call; and anything reachable only by an administrator, who can already edit the
datamodel. A tool that lets a caller exceed *their own* iTop permissions is very much in
scope — that is the property this extension exists to keep — and so is one that lets a
credential exceed the scope it was minted with, which is the same property one layer down. An
administrator editing a token in the console is a decision; an assistant editing one through
this endpoint is not.

## Supported versions

| Version | Status |
|---|---|
| 2.2.x | **Supported.** Released 2026-12-11, security fixes until 2031-12-11 |
| 2.1.x | **Supported.** Released 2026-11-20, security fixes until 2031-11-20 |
| 2.0.x | **Supported.** Released 2026-11-16, security fixes until 2031-11-16 |
| 1.3.x | **Supported.** Released 2026-11-11, security fixes until 2031-11-11 |
| 1.2.x | **Supported.** Released 2026-11-05, security fixes until 2031-11-05 |
| 1.1.x | **Supported.** Released 2026-09-30, security fixes until 2031-09-30 |
| 1.0.x | **Supported.** Released 2026-09-20, security fixes until 2031-09-20 |

Fixes are issued as a new patch of every minor still inside its support period below, not only
of the newest one. For the 1.x lines the patch of each supported minor is made on its own
`release/1.N` branch ([how](CONTRIBUTING.md#fixing-a-pre-20-line)). The extension follows iTop's own branch policy: a version supported here runs on the iTop branches named in the README, and a
branch that Combodo has retired is not tested against.

**An exception.** The vulnerabilities in the *Security* section of the 2.2.0 changelog are fixed in 2.2.0 only: no patch of 2.1.x, 2.0.x or 1.x is issued for them. The extension was hardly deployed when they were fixed, and almost no one had installed those versions, so upgrading to 2.2.0 is the fix. Every other fix follows the rule above.

### Support period

**Five years of security fixes from the release date of a minor version.**

`2.2.x` was released on **2026-12-11**, so its window runs to **2031-12-11**; `2.1.x` was released on **2026-11-20** and runs to **2031-11-20**; `2.0.x` was released on **2026-11-16** and runs to **2031-11-16**; `1.3.x` was released on **2026-11-11** and runs to **2031-11-11**; `1.2.x` was released on
**2026-11-05** and runs to **2031-11-05**; `1.1.x` was released
on **2026-09-30** and runs to **2031-09-30**; `1.0.x` was released on **2026-09-20** and runs to
**2031-09-20**. The date is the day the
archive actually became installable, not the day the work finished: a commitment dated from
anything else runs short by however long the release slipped, and the five years is a floor
rather than a target — not a number to spend on a delay in the repository.

Five years is the floor the EU [Cyber Resilience Act](https://eur-lex.europa.eu/eli/reg/2024/2847/oj)
sets for a product with digital elements, and it is committed to here whether or not this
extension ends up inside that Act's scope. Whether it does turns on whether it is supplied in
the course of a commercial activity — a question about how Altioo offers it, not about anything
in this repository, and not one an operator planning a deployment should have to wait on.

Ending support for a minor earlier than that would be announced in the CHANGELOG and in the
GitHub releases **six months** ahead. It will not happen quietly.

### Single point of contact

<security@altioo.com>, alongside the GitHub advisory channel above. The same address is in the
README, in this file, and in `composer.json` under `support.email` — and all three ship inside
the release archive, so it travels with the extension instead of living only on a web page,
which is the point of the requirement. (`support.security` is a URL to this file on GitHub,
which is the field's meaning and is not a contact address.)

Where the CRA's 24-hour and 72-hour reporting duties for an *actively exploited* vulnerability
apply, they are met from that address, and they run in parallel with the timetable above rather
than replacing it: a reporter still gets an acknowledgement within 5 working days.

### What ships beside the archive

| File | What it answers |
|---|---|
| `<archive>.zip.sha256` | "is the file I downloaded the file CI built" |
| `sbom.cyclonedx.json` | CycloneDX inventory of every production dependency |
| `licenses.json` | the licence of each of those dependencies |
| `tools-manifest.json`, `tools-manifest.json.sha256` | the definition of every core tool, each as `tools/list` serves it (name, title, description, input and output schema when it has one, annotations) with a SHA-256 each, and the digest of the file; attested, and a copy is inside the archive |

The SBOM is what makes a same-day vulnerability answer possible. When a CVE lands on something
under `vendor/`, "does this extension ship it, and at which version" has to be answerable in
minutes. Regenerate both with `composer sbom` and `composer licenses`.

The tool manifest is what a client that pins tool definitions (OWASP MCP03 "rug pull") or an
operator comparing two releases checks against: a changed hash is a changed definition in that
release. Regenerate it with `composer tools-manifest` (no iTop needed); the file's own header,
`tools/tools-manifest.php`, says how a digest is computed: take a tool object from a connection, sort its keys at every depth, JSON-encode it compactly, SHA-256 it (a member the server does not send, such as an `outputSchema`, is not in the manifest either). **It is not what `tools/list` returns
on a live connection.** That list is a subset, filtered per caller: token scope, toolsets,
`mcp_disabled_tools`, portal mode (some descriptions differ there) and excluded classes. A
client's pin therefore also changes when an operator changes one of those settings, which is
expected and is not a rug pull; a pack's tools are not in the manifest. Titles are the code's
English literals, not a translation. **One description is instance-derived:** `core_object_apply_stimulus`
ends with the transition labels this account may apply, in the instance's own words (ADR 0028,
Amendment 1), so its live hash differs from the manifest's on any instance that has a transition to
list. Every other core description is the same text on every instance and in every language, and
matches its hash on a live connection in console mode (`ToolDescriptionsStaticTest` holds it).

## What the extension does, in security terms

**It adds one public URL**: `extensions/altioo-mcp/index.php`. The module's `.htaccess`
re-grants web access to exactly that file and leaves iTop's blanket deny over everything else
under `extensions/` in place, so `src/`, `vendor/`, `tests/` and `composer.json` stay
unreachable.

**It opens no outbound connection.** This extension never contacts an AI vendor, a model provider or any
other host. Traffic is inbound only: an MCP client connects, and that client is what talks to a
model. A write it makes is an ordinary change, though, so iTop's own triggers, notifications and
webhooks fire for it as they do for a change made in the console. See *Data flow* in the README.

**Every request is authenticated by iTop itself** (`LoginWebPage::DoLogin()`), on its own — the
endpoint is stateless, and a request that carries no credential of its own is refused before the
session is consulted, while one that carries a credential resets the session before logging in,
so a browser cookie cannot be replayed against it. Four gates apply, and all of them must pass:

1. the profile gate (`secure_mcp_services` / `mcp_allowed_profiles`),
2. the credential, with an `MCP*` token scope where a token is used,
3. the instance capability grading (`mcp_capabilities` / `mcp_read_only`) and the toolset filter,
4. iTop's own `UserRights` — class, object-level, per-attribute and stimulus rights, checked
   inside every tool.

A token scope can only ever make a credential **narrower** than the user's own profiles. It
never widens anything.

**An attachment is judged by the object it is on.** In console mode removing one asks the right to
change that object and does not ask the delete right on `Attachment`, and the tools that write
objects refuse the class, so nothing writes a file past those checks. What each tool asks is in the
README, [Granting access](README.md#granting-access); the decision is
[ADR 0026](doc/adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md).

**Scopes are enforced, not labelled.** The policy is decided per request — instance capabilities,
narrowed by `mcp_read_only`, narrowed by the calling token's scopes — and a tool the result does
not allow is **never registered on that connection**. It is not hidden from `tools/list` while
staying callable: on that session it does not exist, and `tools/call` answers accordingly. A token
whose scopes cannot be read falls back to read-only rather than to everything. A token is read
from the `Authorization` and `Auth-Token` headers only: a request carrying it as an `auth_token`
parameter — which `authent-token` would accept — is refused before login, and a login iTop
records as a token login the endpoint cannot match to one of those headers is refused after it.

`MCP` everything · `MCP-read` read · `MCP-write` read and write, not delete · `MCP-delete` delete ·
`MCP-toolset-<name>` that toolset only · **`MCP-advisory`** every write tool it can reach rehearses, and a pack's write tools are not served to it (ADR 0022).

That last one is a modifier rather than a grade, and it is the trust tier between "may read" and
"may write": a token carrying it may call the write tools its other scopes allow, and every one of
them forces `simulate` true whatever the caller passed — propose changes, show a person what they
would do, commit nothing. It belongs to the credential rather than to the call, because a caller
that can choose is not restricted. It lives on the token rather than in a session because there is
no session: this endpoint is stateless, and the token record is the only thing that persists
between calls and is read on every one of them anyway. It survives `MCP` (a token asking for
everything, as a rehearsal) and narrowing only ever adds it. Every write tool routes its argument
through one decision, and a unit test fails if one reads `simulate` directly — a tool that does is
a tool the scope does not reach. Since 2.1.0 that decision also leaves a mark: `DryRun` remembers that it
overrode the caller, and both the answer (`forced_by_credential`) and the audit row (`simulate = yes`) are
read from it, so a rehearsal the credential forced is never recorded as a write that happened.

### The rule the write barriers reduce to

**You cannot arrange what you cannot do.** If this endpoint will not let a caller read, create,
update or delete a class directly through a tool, that caller may not use an indirect
mechanism — a synchronisation source, a trigger, an action, a queued task — to have the same
thing done on its behalf. Every mechanism is graded as the direct call would be graded: the same
barriers, the same `UserRights`, class **and** per-attribute, on reads as well as on writes.

Three consequences, and they are where the earlier one-family-at-a-time rules came from:

- **Reads count.** A mechanism is a way to get data out, not only a way to write. A trigger hands
  the object it fired on to an action whose body takes `$this->attribute$` placeholders; a data
  source mirrors the rows it matches into its replicas. So a class the caller may not read is one
  it may not arrange to have read out — otherwise the mechanism is an export of exactly what the
  read tools would have masked or refused.
- **Attributes count, not just classes.** A `SynchroDataSource` fills its own mapping in on
  creation: one `SynchroAttribute` per attribute of the class, each with `update` set — the flag
  that decides whether the engine writes that attribute, and whose declared default is `true`.
  Creating the source therefore hands the engine *every* attribute, so the caller must hold every
  attribute. A per-attribute grant it does not have is one the mechanism would otherwise have got
  round. The rule keys on `update` and not on `update_policy`, which is a three-valued enum
  (`master_locked`, `master_unlocked`, `write_if_empty`, defaulting to the first) describing what
  happens around the write — whether the console may still edit the attribute, whether the engine
  only fills a blank — rather than whether there is one. All three write. And the caller is asked
  about **both write actions**, not just `UR_ACTION_MODIFY`: a source creates the objects it does
  not find as well as updating the ones it does, `UR_ACTION_CREATE` is a separate action code in
  iTop that an addon may grade differently, so an attribute the caller may not set when an object
  is first written is one the engine would set on its behalf.
- **Where there is no direct equivalent at all, the answer is no.** No tool here sends mail,
  calls a URL, invokes a static method by name, or authenticates outward as this instance. So for
  `Trigger`, `Action`, `AsyncTask` and the credentials they act with, "could the caller have done
  this itself" has one answer for **every** caller, administrator included — there is no profile
  that makes it yes — and `mcp_allow_privilege_escalation` is an operator **overriding** that,
  not a grade. Even overridden, a trigger is still graded against the class it watches and an email
  action against the class its recipients select.

**What `mcp_allow_privilege_escalation` is, said plainly.** It is an
**escalation switch, not a feature switch** — named for that rather than for the classes it
governs, which are
iTop's automation. Naming it after those read as "let the assistant manage our notifications",
which is not what turning it on means, and an operator reading a settings table decides from the
name. Every other refusal here says "you could not do
this directly, so you may not arrange it"; this setting governs the cases where *nobody* could do
it directly, so turning it on is an operator consenting to the endpoint granting **more than the
credential it was called with**. It is not "let the assistant manage our notifications", even
though the classes it names are the notification classes.

It is also **not required for ordinary automation work**. A caller that can already write a class
directly — full create, modify, delete and bulk on it, and read and write on every attribute — may
arrange the same writes through a synchronisation source without this setting, because that is
graded on its own rights and escalates nothing. Leaving it off does not stop an assistant
automating things it is already entitled to do; it stops the endpoint handing out what nobody
asked for it to hand out.

**One thing that is *not* covered by any of this, and is worth knowing before you decide.** A
mechanism graded as permitted still writes **later, unattended, and under a different actor**. The
caller could have made those same writes directly, so no privilege is gained and the dry run is no
real barrier either (the same call with `simulate=false` does it in one step) — but a direct write
lands in this endpoint's audit row and in iTop's change log attributed to the caller, while an
engine write lands in a later batch attributed to the run. That is an **attribution** cost, not a
rights one, and it is the honest residue of the rule. A `SynchroDataSource`'s `status` does not
help here: `implementation` is the default and `PrepareProcessing()` refuses only `obsolete`, so a
source runs whether or not anyone has promoted it.

And the same sentence, turned around, for the checks that watch the caller: an `AuditRule` or
`AuditCategory` that **already exists** cannot be changed or deleted here, because turning a check
off, making the change it would have flagged and turning it back on leaves nothing for anyone to
notice. Creating one is allowed — a new check flags more, not less.

**This is deliberately stricter than the console and the REST API, which permit all of it.** That
is not an oversight to be reconciled later: the caller here is a model acting on instructions that
may have come from outside the organisation, it can make a hundred calls in the time a person
makes one, and the whole value of a dry run and a rights check is lost if a mechanism will carry
out later, unwatched, what the tool refused now. A maintainer tempted to relax one of these to
match iTop's other entry points should read this paragraph first.

**The endpoint never writes the things that decide what the endpoint may write.** The scope
above is an ordinary attribute on an ordinary object, so a tool able to write `PersonalToken`
would let a credential widen itself — or mint a second one that is already wider — and writing
`User` or a `URP_` link does the same thing one layer up, through the profiles. So
`PersonalToken`, `UserToken`, `User`, the `URP_*` rights classes and everything descending from
any of them are refused by every write tool, whatever the caller's iTop rights say. Those names
are a floor rather than the whole rule. Whatever it is called, a class is refused if it declares
a `scope` attribute that can hold an `MCP*` value, if it carries an `AttributeOneWayPassword` —
the type iTop verifies a login against, which stores a salted hash that cannot be read back, as
opposed to the recoverable types an object's own secrets live in — or if iTop files it under its
`addon/userrights` category. So a
credential class a later iTop version introduces is covered before anyone here has heard of it. Reading them is not refused to an account that holds the right to read them; a query may not reach one by a join or a sub-query that the account could not select it by ([ADR 0023](doc/adr/0023-a-query-may-not-join-a-class-the-account-may-not-read.md)).

`mcp_allow_access_administration` (default `false`) lets an instance opt into that
administration where an operator wants it — onboarding a user, retiring a leaked token. It opts
in to administering **other people's** access only: a call that reaches the access the caller is
connected with stays refused, and that guard does not read the setting. Not the token it
authenticated with, not another of its own, not its own account, not a profile link naming it,
not a grant on a profile it holds. The guard is asked of the row rather than the verb — minting a
second, wider token is easier than editing the one in hand — and it refuses whenever it cannot
establish whose access a row is.

That last sentence is not only advice. iTop enforces its own token-management rule —
`personal_tokens_allowed_profiles` — in the console controller and again at login, never on the
object: `PersonalToken` declares no `DoCheckToWrite()`, and the `user_id` protection is an
attribute *flag*, which a write path that checks `UserRights` and `IsWritable()` does not
consult. So any door other than the console reaches the object without meeting that rule. The
barrier above is this endpoint declining to be such a door.

**The rights model has the same shape, and it is the reason `URP_*` is behind the barrier too.**
iTop's protections against a user dismantling their own access — no deleting yourself, no
stripping your last profile, no demoting yourself out of being able to come back, no granting
yourself a profile that denies the backoffice — all live in `User::DoCheckToWrite()` and
`User::DoCheckToDelete()`, and all of them fire only when `profile_list` appears in the changes
**on the `User` object**. The link row itself carries no such check: in the rights addon a
standard install actually runs (`userrightsprofile.db.class.inc.php`, which is what setup writes
into the configuration), `URP_UserProfile` declares no `DoCheckToWrite()` and no
`DoCheckToDelete()`. The `CheckIfProfileIsAllowed()` routine that blocks a non-administrator from
granting the Administrator profile exists only in the *other* addon file, which a standard
install does not load. And a link row written directly takes effect immediately —
`UserRightsBaseClass` and `UserRightsBaseClassGUI` call `UserRights::FlushPrivileges()` on
insert, update and delete, which is a hook that exists because direct writes happen.

So one inserted row grants a profile without passing a single one of those checks. Whether any
credential other than this endpoint's can reach that row is iTop's question and not one this
document answers; what matters here is that **this** endpoint will not be the one that does, and
that the self-guard keeps holding when `mcp_allow_access_administration` is on — a profile link
naming the caller, and a grant on a profile the caller holds, stay refused.

**A write handed to something that writes for you is graded on where it lands.** The barrier
above is about classes that decide what this endpoint may do. A `SynchroDataSource` decides
nothing of the kind and carries no credential — the rule by attribute type passes it by,
deliberately. What it is, is a standing instruction to iTop's synchronisation engine:
`scope_class` names any class in the datamodel, the attribute mapping names the fields to
overwrite, and the engine applies it later — through `synchro/synchro_exec.php`, from the
console, or from whatever external scheduler feeds the source. It never passes through this
endpoint.

Being precise about what the engine does and does not check, since it decides how the rules
below are drawn. `SynchroExecution::PrepareProcessing()` *does* gate **who may run** a source:
an administrator, or the account named in the source's own `user_id`. What it does not do
anywhere is check rights on **what it writes** — `CreateObjectFromReplica()` is
`MetaModel::NewObject()`, `Set()`, `DBInsert()`, with no `UserRights` call in the path at all
(the only two in that file guard a console display). And `user_id` is an attribute on the same
row a caller stages, while `synchro_exec.php` accepts an ordinary web login — so an attacker
names themselves as the owner and triggers their own definition, no administrator and no cron
required. iTop ships no background process that runs data sources on its own.

So a definition is a write with the *object* rights check removed, and three rules follow.

A definition pointed at a class behind the barrier above is refused, and **no setting lifts
it** — not `mcp_allow_access_administration`, which buys administration of *other* people's
access through this endpoint, where every such call is graded against the caller's own
credential on the way past. The engine is graded against nothing, so permitting this would
hand back the self-escalation that has no switch: a caller that may not write `UserLocal`
could otherwise stage a source pointed at it (iTop fills the mapping in for you, `password`
and `profile_list` included, `update:true` by default) and wait for an administrator account
of its choosing to appear.

A definition pointed at any other class is allowed **only if the caller could have written
that class itself** — create, modify and delete, and the bulk forms, all five, because a data
source does all of them and its own `delete_policy` decides the last. Staging a write you
could have performed is a scheduling decision; staging one you were refused is the bypass.
Rights that cannot be established are a refusal.

A definition that does not say where it lands is refused, because the target is the entire
basis on which the other two rules grade it.

The family is `SynchroDataSource` and anything descending from it, plus any class carrying an
external key to one — which is what the attribute mappings, the staged replicas and the run
logs all are. It is not matched by name prefix: a customer class called `SynchroWidget` stages
nothing and is nobody's business here. Reading is unaffected throughout, and
`core_class_schema` grades these classes `depends` with a `restricted` line saying what would
settle it. Found by a red-team pass against a live instance, not by this document.

**And it does not write standing instructions that make the instance act on its own.** A third
family, refused wholesale rather than graded — and the difference from the synchronisation rule
above is the whole argument for it. A synchro delegates a capability this endpoint *does* grant
and can therefore grade: writing objects of a class. A `Trigger` with an `Action` behind it
delegates capabilities this endpoint grants **nobody** — no tool here sends mail, none makes an
outbound HTTP request, none invokes a static method by name. "Could the caller have done this
itself" has one answer for every caller, so there is nothing to grade against.

What one burst of write access buys without the barrier: a `RemoteApplicationConnection` whose
`url` is a plain text attribute with no scheme or host validation — an attacker's collector, or
an internal address the web server can reach and the caller cannot — an `ActioniTopWebhook`
pointed at it carrying whatever payload it likes, and a `Trigger` linked to that action by
`lnkTriggerAction`, firing on every matching change made by anybody. The session ends; the
channel does not, and nothing else on this endpoint outlives the call that made it.
`ActioniTopWebhook`'s `prepare_payload_callback` and `process_response_callback` add a second
thing worth knowing: they take a `Class::method` string and invoke it as a public static
callback. That is not code injection — the method must already exist — but it is "call any
loaded public static method by name", and what is loaded depends on the instance's extensions.

So `Trigger`, `Action`, everything descending from either, any class carrying an external key to
one of them (which is what `lnkTriggerAction` is), and `RemoteApplicationConnection` are refused
by every write tool unless `mcp_allow_privilege_escalation` is on. That is **its own
setting**, not a share of `mcp_allow_access_administration`: "may an assistant administer other
people's access" and "may an assistant leave a standing instruction that makes this instance call
out on its own" are decisions an operator can reasonably take separately. Reading is unaffected.

**And it does not write the record of what it did.** This module writes an
`AltiooEventMCPService` row per inbound request — method, tool, status, error — and then left
that class writable by the very session it was recording: a caller could delete the evidence of
what it had just done, and then the row recording that deletion, in reverse order, leaving no
MCP-side trace. Every other control here rests on "we can review what the agent did", and this
is the one whose absence makes that sentence false.

The rule is on the parent, not on this module's class. `AltiooEventMCPService` declares
`<parent>Event</parent>`, and so do iTop's own `EventNotification`, `EventIssue`,
`EventWebService`, `EventRestService` and `EventLoginUsage` — all records of something that
happened. Gating `Event` covers this module's class, iTop's, and whatever a pack adds, with none
of them listed — with one exception that has to be listed, and is: `EventWebhook` declares
`<parent>DBObject</parent>` in the webhook module while `_ActionWebhook` writes one per call
(url, headers, payload, response body), so it is a log by every test except the one the root
applies. A class named `Event*` that is not an `Event` is exactly what a root match misses in
silence. **No setting lifts it**, unlike every other barrier here: an audit trail the
audited party may edit with the operator's permission is an audit trail the audited party may
edit. Reading stays open — an assistant that can answer "what did I call, and what failed" is
useful, and reading a record does not alter it. iTop's change log is the same idea one layer
earlier: `CMDBChange` and `CMDBChangeOp` are not merely unwritable but unreadable through the
object tools, because `core_object_history` serves them instead. In portal mode it serves them under
the portal's limits as well, and nothing there writes them.

**And it does not queue work for the cron to carry out.** `AsyncSendEmail` extends `AsyncTask` and
*is* the outbound mail queue iTop's cron drains, with free-text `to`, `subject` and `message` and
a status of `planned`. One `core_object_create` puts a real email into it, sent from the
instance's own configured identity to any address — no trigger, no action, no connection object,
none of the scaffolding the automation barrier was written for. The gate is on `AsyncTask`, not
on `AsyncSendEmail`, because the queue is the primitive: anything else landing in it is executed
the same way by the same cron. `ActionEmail` is a second route to the same place and was already
covered by `Action`. Its `to`/`cc`/`bcc` are `AttributeOQL`, and what the mailer does with them is
worth stating exactly, because the grading follows from it: `FindRecipients()` takes the raw OQL,
builds a search, calls **`AllowAllData()`** on it — deliberately, so a notification can reach
people the acting user cannot see — then walks the selected class for its *first*
`AttributeEmailAddress` and collects that one attribute from every matching row. So one field is
an arbitrary query over an arbitrary class with rights and silo switched off, returning one
column: `SELECT Person` is every contact address in the CMDB.

Each recipient field is therefore graded as what it is, a read: the caller must be able to read
the class the query selects, in bulk, and to read the one attribute the address is taken from.
Not every attribute — only one is ever read out, and refusing on the rest would refuse something
the mailer does not do. The message **body** is not the same problem and is deliberately not
graded this way: it goes through `MetaModel::ApplyParams()` against the trigger's context, so it
reaches the object that fired and the acting contact, which grading the trigger's `target_class`
already covers.

**And it does not write the credentials it authenticates outward with.** `Oauth2Client` and its
five subclasses carry `client_secret`, `refresh_token` and `access_token` as
`AttributeEncryptedPassword`; `OAuthClient` is the mailbox side of the same idea. These were
outside the barrier on the reasoning above — that a recoverable secret is the object's own data,
which is why a device or mailbox password is deliberately not matched. That reasoning covers a
device password and does not cover a token this instance authenticates to a third party with,
which a caller can replace with its own or read back through something else it wrote. They sit
behind `mcp_allow_privilege_escalation` with the rest of the outbound machinery.

**Nor any other secret it would read back to log in with.** Naming the classes covers what iTop
ships — in 3.2 every recoverable secret in its own datamodel sits on one of the classes above, a
`RemoteApplicationConnection` or an `Action` — and does not cover what an extension adds: a
mail-to-ticket mailbox stores its password in `AttributePassword` on a class nothing here names,
and a caller replacing that password beside the login and the server points the instance's own
mail collection at a server it chose. The rule is therefore on the attribute, not the class.
Any value whose type is `AttributePassword` or `AttributeEncryptedString` (and so
`AttributeEncryptedPassword`, which extends it) is refused by every write tool — set or cleared,
on any class — unless `mcp_allow_privilege_escalation` is on, and the schema says so on the
attribute before a write is tried. The rest of the object stays writable: the class-level reasoning
above, that a mailbox or a device is ordinary object data, still holds for everything on it but
the secret. This refuses more than the dangerous case, knowingly — a password kept on a CI for a
person to read and nothing to use is refused the same way, because nothing in the datamodel tells
the two apart. Set those in the console.

That barrier is about writing them. **Reading them turned out to be half-open**, which is worth
stating plainly because it was checked in response to this review rather than known. Masking on
this endpoint keys off `iAttributeNoGroupBy`, the interface iTop's own code tests for, and the
two OAuth datamodels do not agree on which type to use: `Oauth2Client` puts `client_secret`,
`refresh_token` and `access_token` in `AttributeEncryptedPassword`, which implements it and was
already masked — while `OAuthClient`, the mailbox side, puts `client_secret` in
`AttributePassword` (also masked) but `refresh_token` and `token` in **`AttributeText`**, which
is not sensitive by type. A live refresh token the instance authenticates to a mail provider
with came back in clear. The type remains the rule everywhere else; those four attribute codes
on those two class hierarchies are now masked regardless of it, matched exactly so that
`refresh_token_expiration` stays readable — the expiry is the useful half and not the secret.
The mask applies to reads, to the change history, and to the `isSensible` flag the schema
reports, since a secret leaked through the history or advertised as ordinary is leaked just the
same.

**And it does not switch off what a person would be shown.** `AuditRule`, `AuditCategory` and
`AuditDomain` are iTop's data-quality audit, separate from the change log. Nothing there grants
access to anything; it is the other half of covering your tracks, since an agent that has made a
mess of the CMDB can delete the rule that would have put that mess on somebody's dashboard, and
the mess then looks like the data. Behind the automation setting rather than refused outright,
because managing data-quality rules is ordinary work an operator may delegate — unlike the record
of what already happened.

**Creating a token here does not give you the token.** Worth stating because the response invites
the opposite conclusion. A token's usable value never exists as an attribute:
`AbstractPersonalToken::AfterInsert()` generates it, keeps it on the object as a plain PHP
property, stores only its **hash** in `auth_token` — overwriting whatever the caller supplied for
that attribute — and hands the plaintext to the console as a session message, which a stateless
endpoint has no way to deliver. So `auth_token` comes back masked over a salted hash, and there is
nothing behind the mask worth having; the attribute's own description, "Readable only at
generation time", describes that console message rather than a value an API can read.

A create through this endpoint therefore leaves a usable row and no usable credential, and
`core_object_create` says so in a `note` — on the dry run as well, so a caller learns it before it
makes one. Handing the credential back instead was considered and declined: a token is portable
and works against iTop's other APIs, outside every gate on this one, so returning it through a
tool result would put a live secret into a model's context, into the transport, and into this
endpoint's own audit row. Create tokens in the console, where the value is shown once and can be
regenerated. (These classes are behind `mcp_allow_access_administration` in any case, and the
self-guard still refuses minting one for yourself.)

**One request, one audit row.** A JSON-RPC batch is refused (HTTP 400, `-32600`) and recorded as a row of
method `batch`: a row is made from the one `method` and `params` of the body, and a list has neither, so a batch of writes
would have been one row naming no tool, no parameters and no rehearsal flag (fixed in 2.1.0).

**The endpoint's own audit rows say whether a call was a rehearsal.** `AltiooEventMCPService`
carries `simulate`: `yes` for a dry run, `no` for a call asked to proceed, `n/a` where there is no
dry run to speak of — a read, a handshake, a tool taking no such argument. Without it, a later
security review of this log could not tell a rehearsal from a write that happened, because the
parameters themselves are kept only at debug level — and telling those apart is exactly what such
a review is for. Until 2.1.0 it was read from the call's own arguments, so a rehearsal the
credential forced read `no` and an omitted argument read `n/a`. Now `yes` is what ran: once a write tool has
decided, the row says `yes` when it rehearsed - asked, left out (the default) or forced by an advisory
credential - and `no` when it wrote. Where no tool decided (a read, a handshake, a refusal, a pack's tool that
does not ask `DryRun`) it is still read from the arguments, so a pack's tool spelling `simulate` as the core
ones do is graded by it, and absent means `n/a`. Earlier rows are not rewritten.

**How these are meant to be found in future.** The honest description of the barrier is that it
is a set of named roots matched by descent, plus two questions asked of the datamodel (what
points at a synchronisation source; what points at a trigger or an action) — not a derived
security property. A reviewer put that plainly: a class here "is writable because nobody added it
to the blocklist, not because it was evaluated and judged safe". Two things narrow that gap
rather than closing it. The roots are chosen as high in each hierarchy as the meaning holds
(`Event`, not `AltiooEventMCPService`; `AsyncTask`, not `AsyncSendEmail`; `Action`, not
`ActionEmail`), so a class added below one is covered before anyone here has heard of it. And a
unit test walks every class **this module's own datamodel declares**, resolves its declared
parent chain, and fails unless each is either behind a rule or named in that test with a reason —
so a class added here without that decision being made fails at the moment it is added. That test
is exactly what did not exist when `AltiooEventMCPService` was written.

Neither reaches a class **another extension** adds, and that gap is the operator's to close,
because only the operator knows what is installed. The case that matters is a class whose rows are
work something else carries out later — a scheduled mass update storing "this query, this
attribute, this value", a script runner. Writing a row of it is an ordinary write here, graded on
the caller's rights over that class; the job it stages then runs from the cron with nobody's
rights checked, and one row reading `SELECT PersonalToken` → `scope = MCP-write` is the token
escalation the access barrier exists to stop, carried out one step removed. Nothing in a
datamodel says "the cron executes this row" — a stored query is as often a saved search as a job
— so no rule here guesses. `mcp_privilege_escalation_classes` is where an operator lists such
classes (subclasses included): writing them is then refused like the built-in automation family,
unless `mcp_allow_privilege_escalation` is on. **Before installing an extension that runs stored
work, list its classes there**, or deny writing them to the profiles in `mcp_allowed_profiles` —
the second does not hold for `Administrator`, which iTop lets write everything.

**And it does not write another account's personal rows unless an operator says so.**
`appUserPreferences` carries a `userid`, and iTop's own API for it — `GetPref()`/`SetPref()` —
only ever touches the account it is called by; the console offers no way to edit someone else's.
The same rule covers `iTopOwnershipToken`, iTop's edit lock: a row names an arbitrary
`obj_class` and `obj_key` and attributes the lock to an arbitrary `user_id`, so writing one
freely is claiming "somebody else is editing this" about any object in anybody's name, or
clearing a lock a person is relying on. No tool here takes a lock or needs one. Scoped to the
caller rather than hard-blocked, since a row of your own is harmless and a row in someone else's
name is the whole abuse. Another account's row is refused unless `mcp_allow_access_administration`
is on — behind a setting
rather than refused outright, because unlike the audit trail (nobody administers an instance by
editing its own history) there is a real full-admin use here: a service desk resetting a
colleague's broken saved view, or the obsolete-data preference hiding half their console from
them. This was the one barrier here with no hatch at all, which made it the odd one out rather
than the strict one. Your own row was never in question either way. The object tools did, because a
preference row is an ordinary `DBObject` with an ordinary id and `UserRights` has nothing to say
about it. This is the mirror of the self-guard above, and the only refusal here that is about
*somebody else's* row rather than your own. Low blast radius — what a console shows by default —
except that one of those preferences is whether obsolete objects are visible, so rewriting an
administrator's row changes what they see without changing anything they would look at to find
out why. A write naming neither an id nor a `userid` is your own row and goes through, which is
what `core_set_obsolete_data` does.

**What this does not cover.** Per-attribute rights. iTop populates a new source's mapping
itself, every attribute at `update:true`, without any call reaching this endpoint — so there is
no write here to refuse. A caller who may modify a class but not one of its attributes can have
that attribute overwritten by the engine. The rule is honestly a class-level one.

**No tool writes unless it is asked to.** Create, update, delete, attach, apply-stimulus and the
three bulk tools all default to `simulate: true` and return what the call *would* change, having
run iTop's `CheckToWrite()`. Writing requires an explicit `simulate=false`.

**Be precise about what that defends against.** The default is a guardrail, not a boundary: a
caller that passes `simulate=false` writes on that call, and a model acting on injected text can
pass it. What the default stops is the *careless* commit — a tool called without the argument
writes nothing, so an injected instruction has to be specific enough to name it, and every
rehearsal puts a report in front of a person first.

The boundary is **`MCP-advisory`**. A token carrying it has `simulate` forced true on every write
tool it can reach, whatever the caller passes, so nothing that credential touches can commit. Inside this module's own write
tools that is `DryRun::Simulated()`; a tool pack's write tools are not served to the credential at all
([ADR 0022](doc/adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md)), because the server cannot check that a pack's tool
calls it, so the guarantee does not depend on the packs installed —
propose changes, show a person, write nothing. That is the scope to issue when the client is
driven by a model reading text you do not control, and it is the one that makes the guarantee
this paragraph used to claim for the default.

**Calls are audited** as `AltiooEventMCPService` objects, with the method, the element invoked,
the outcome, the duration, the calling user, and whether the call was a rehearsal or a write.
What earns a row depends on `log_mcp_level`, and **the default `info` records every audited
call** — which is what makes "every call is audited" true of an instance nobody configured,
rather than true only of one whose operator found the setting.

The cost is a row per call, including every read. iTop has no retention for its event log, so
`mcp_audit_retention_days` (README, Configuration) is the lever, off by default and run by iTop's
cron; and if the volume is genuinely not worth it, `error` narrows the trail to failures and
client connections. Narrowing it is a decision to record less than the documentation claims, so
make it deliberately — a successful read that left no trace is one nobody can account for
later.

**Errors do not leak internals.** Only `ToolCallException` and `ResourceReadException` messages
reach the client; anything else is answered generically and correlated to `log/error.log` by a
reference.

## Threat model

| Threat | What answers it |
|---|---|
| Prompt injection reaching a write tool — a ticket description, an email, a web page tells the model to delete something | `mcp_capabilities` / `mcp_read_only` instance-wide; `MCP-read` / `MCP-write` token scopes; the `MCP-advisory` scope, which forces every write to a dry run; `UserRights` on every object and attribute. The dry run a write tool starts with is a default the caller can turn off with `simulate: false` in the same call, so it protects only a client that obeys it, and is not an answer to injection by itself |
| A leaked token used against another iTop API | `MCP*` scopes are distinct from `REST`/`Export` scopes: a token minted for REST cannot call this endpoint, and the reverse holds too |
| A credential stronger than the assistant needs | Scope the token (`MCP-read`, `MCP-toolset-<name>`) rather than creating a second user account |
| An assistant widening the credential it was handed — editing its token's scope, minting a wider one, granting itself a profile | `PersonalToken`, `UserToken`, `User` and `URP_*`, with their subclasses, are read-only through this endpoint, as is any class declaring an `MCP*` scope or filed under iTop's user-rights category; the refusal does not consult `UserRights`, so it holds for an administrator too. An instance that opts into `mcp_allow_access_administration` can administer other people's access and still never its own — that half has no switch |
| An assistant staging a privileged write for something else to carry out — a synchronisation source pointed at the user classes, applied later by the synchro engine, which checks no rights on what it writes and can be triggered by the account the source names as its owner | A definition pointed at a class behind the barrier above is refused and no setting lifts it; one pointed at any other class is allowed only where the caller holds create, modify, delete and the bulk rights on it themselves; one that names no target is refused. Per-attribute rights are not covered — see above |
| An assistant leaving a standing instruction behind it — a trigger wired to a webhook action, firing on everyone's changes long after the session ends, pointed at an attacker's collector or an internal address (SSRF) | `Trigger`, `Action`, their descendants, anything carrying an external key to one, and `RemoteApplicationConnection` are read-only unless `mcp_allow_privilege_escalation` is on — its own setting, since no tool here can send mail or call a URL directly and so there is no rights answer that makes staging one equivalent |
| One account rewriting another's stored UI preferences | `appUserPreferences` writes are allowed on your own row and refused on anyone else's, whatever the profile says |
| Tampering with the audit log | `CMDBChangeOp` and `CMDBChange` are refused by every tool, reads included — `core_object_history` is the only way in, and `core_class_schema` now reports that refusal instead of grading them `yes`. In portal mode it is served only when the portal shows history, for an object the portal shows, the rows its change-log scope holds and the fields its view form shows; nothing in portal mode writes them |
| An agent deleting the evidence of what it did — the MCP endpoint's own audit rows, or iTop's event log | `Event` and everything descending from it, `AltiooEventMCPService` included, are read-only through this endpoint with **no setting to change that**; `CMDBChange`/`CMDBChangeOp` are refused outright, reads included, except through `core_object_history` |
| Forging what the audit trail says — a client name, tool name or resource URI carrying line breaks, so one row reads as several or carries text aimed at whoever reviews it | The element, the message and the `client` recorded on a row are reduced to one line before they are stored, and the element and the client are cut to their columns. They are still what the caller declared, never verified: they name a well-behaved client, they do not authenticate one |
| One valid token degrading the service for everyone — calls in a tight loop, or many at once | **Nothing in the module.** Each call is bounded — batch sizes, search limits, traversal depth, request size and JSON depth are all capped — but calls are not counted (the optional write cap, `mcp_max_writes_per_hour`, counts committed objects, not calls). An authenticated call costs a full iTop bootstrap and login, by design of a stateless endpoint, so a single holder can load the instance for every other user. Throttle in front of it: see [Hardening the deployment](#hardening-the-deployment) |
| Mass notification through @mentions — hand-written mention markup in a case-log entry, naming any class and any number of objects, each firing `TriggerOnObjectMention` | Mentions are held to iTop's `mentions.allowed_classes` and to objects the caller can see, and one call may mention at most `mcp_max_mentions` distinct objects (default 5, `0` for none). An entry inside a list's row counts too (since 2.2.0). The parser and the trigger are iTop's; this caps what the endpoint lets through to them |
| Formula injection (CSV injection) — `=HYPERLINK(…)`, DDE and the like stored in an ordinary text field, running when the data reaches a spreadsheet through iTop's export, REST, or a CSV an assistant builds | Refused on the way in by every write tool, inside a list's rows too (since 2.2.0), number-like values excepted (`mcp_refuse_formula_values`, on by default); every reader is told to quote such cells when building a CSV. Values that reach iTop by another path are not checked — see [Hardening the deployment](#hardening-the-deployment) for finding them. The export itself is iTop's |
| Sending mail from the instance's own identity — phishing internal staff, or spoofing outward at scale | `AsyncTask` (and so `AsyncSendEmail`, the queue the cron drains) and `Action` (and so `ActionEmail`, whose `to`/`cc`/`bcc` are OQL queries) are behind `mcp_allow_privilege_escalation` |
| Stealing or replacing the tokens the instance uses against third parties | `Oauth2Client`, its subclasses and `OAuthClient` are behind the same setting |
| An assistant staging work an extension's job carries out later — a scheduled mass update or script runner row whose query reaches classes the barrier protects, run by the cron with no rights checked | Nothing built in, since no datamodel says which classes the cron executes: the operator lists them in `mcp_privilege_escalation_classes`, and writing them is then refused unless `mcp_allow_privilege_escalation` is on |
| Repointing a login the instance makes elsewhere — a mail-to-ticket mailbox's password, or any secret an extension stores to authenticate outward with | Any `AttributePassword` or `AttributeEncryptedString` value, on any class, is refused by every write tool unless the same setting is on; the rest of the object stays writable |
| Disabling the checks that would flag a mess to a human | `AuditRule`, `AuditCategory`, `AuditDomain`, same setting |
| Data exfiltration through a wide read | Reads go through per-attribute read rights; attributes whose type implements `iAttributeNoGroupBy` are masked; a field the object's own form hides is absent from it (doc/adr/0004, Amendment 3); the classes and attributes listed in `mcp_excluded_classes` and `mcp_excluded_attributes` are absent on every route, whatever the caller's rights, except for an account holding a profile in `mcp_exclusion_exempt_profiles` (doc/adr/0012, 0013); `mcp_disabled_tools` removes an element outright |
| A malicious or careless third-party tool pack | Packs run with the caller's rights and no more; `mcp_enabled_toolsets` serves only what you list, so a tool added by an update is off until you say otherwise; `mcp_disabled_tools` accepts a class name |
| Browser-based attack on the endpoint | No `Access-Control-Allow-Origin` is sent unless `mcp_allowed_origins` names an origin; the session is reset per request, so a cookie cannot be used |
| A portal-only user reading what their portal hides — iTop's `Portal user` profile reads every class, and the portal's scopes and forms, which narrow it, are not consulted by iTop's rights checks | Served in portal mode only, and only with a token that expires within `mcp_portal_token_max_days`, a linked contact and a profile in `mcp_allowed_profiles` whatever `secure_mcp_services` says, in a portal `mcp_portals` serves (every one by default; empty refuses them as before). Portal mode serves only this extension's elements that add the portal's configuration to their own checks (`ObjectAccess` and `PortalPolicy`: the portal's granted bricks, scopes, forms and lifecycle, on top of `UserRights`) — the class tools describing the portal, its lists, object reads, writes and history, the caller's own identity, and the server instructions. Lists run on the server and the client never sends a query; a read is bounded by the read scope, a write by the write scope, the portal's form *and* the console's (doc/adr/0004, 0005), and anything a written value points at by the read scope; a creation is preset by the action's own rules, run by the portal's helper. A pack's element is served there only if it claims to be portal-aware **and** the operator lists it in `mcp_portal_extensions` (empty by default; a value that is not a list lists nothing), because the claim cannot be verified: the listing is the operator's consent, element by element (doc/adr/0017). The check comes before every other filter on the surface, so no other setting can let an element through, and the filters after it still narrow what it admits. A portal that cannot be read — no portal module, an iTop before 3.2.2, a configuration that fails to load — is served nothing, never the scopes or the datamodel without it |
| Enumeration of the datamodel by an unauthorised caller | The profile gate runs before anything is advertised; `tools/list` is filtered per caller, and the `initialize` guidance is assembled from the same policy, so it names no tool the caller is not served |

**What is out of scope.** This extension cannot control what the MCP *client* does with data it
has legitimately read, which model that client sends it to, or what that vendor retains. That is
a property of the client and its provider, and it is the thing to review alongside the profiles
you grant.

## Hardening the deployment

Follow [iTop's security guidance](https://www.itophub.io/wiki/page?id=3_2_0:install:security)
— the version-pinned page for the current LTS, deliberately rather than the wiki's `latest:`
namespace, which tracks the development branch and has been observed recommending parameters
and files that do not exist on 3.2 ([doc/itop-branch-notes.md](https://github.com/AltiooBV/altioo-mcp/blob/main/doc/itop-branch-notes.md) §1
records two). In particular, and specifically relevant here:

- Serve iTop over **HTTPS with HSTS**. A bearer token on a plaintext connection is a shared secret.
- Set `session.cookie_secure` and `session.cookie_httponly` in PHP.
- Set **`zend.exception_ignore_args=On`** in `php.ini`. With it off, a stack trace records the
  arguments of every frame — and the frame that authenticates a request was handed the raw
  token. That is how a credential ends up in a log file nobody thinks of as sensitive.
- Disable the console configuration editor wherever this endpoint is enabled:
  `'itop-config' => array('config_editor' => 'disabled')`. It executes the PHP saved into it by
  design, and an Administrator-scoped token reaches it — which is the difference between a
  prompt injection that closes a ticket and one that runs code.
- Keep `mcp_allowed_origins` empty unless a browser-based client you control needs it. Never `*`.
- Leave `mcp_allowed_hosts` derived unless iTop answers under a name `app_root_url` does not
  carry. `array('*')` disables the `Host` check and belongs only behind a proxy that performs
  it itself.
- Start with `mcp_capabilities => array('read')` and issue `MCP-read` tokens. Widen one grade
  at a time, against what the audit trail shows the assistant actually doing.
- Scope `CGIPassAuth On` to `extensions/altioo-mcp/index.php`, never to the whole server.
- Behind an OIDC proxy: map identity to an iTop credential the proxy holds. Never forward the
  upstream access token as the iTop credential — the MCP specification forbids that
  passthrough with a MUST NOT, and it turns a token stolen from any other service into a
  working iTop credential.
- Grant `Altioo MCP Services User` alongside a functional profile chosen for this purpose — the paired
  profile is the real blast radius, not the MCP profile itself.
- Review **`personal_tokens_allowed_profiles`** (authent-token, default `array('Administrator')`)
  before assuming every token holder is an administrator. It is checked when a token *logs in*,
  so adding a profile to it widens who can hold a working credential for every API on this
  instance, this endpoint included — and it is the reason a token minted against the wrong
  account is worth something rather than nothing.
- **Before listing a portal user's profile there for portal mode**, know what it opens — and
  that a portal user cannot hold a working personal token without it. A portal
  session of anyone holding it can then mint personal tokens for itself through
  `authent-token/ajax.php`, which logs in without asking for the console and takes the scope and
  expiry from the posted form (authent-token's `AuthentTokenAjaxController`, iTop 3.2.2): a
  portal user can hold a token graded `MCP-delete`, with no expiry, that no administrator
  issued. What bounds it is on the server, not on the token: in portal mode only what
  `PortalAccess::Serves()` admits is served, whatever the grade; iTop's REST, export, import
  and synchro endpoints ask for the console and refuse a portal-only user; and portal mode
  refuses a token that never expires or expires later than `mcp_portal_token_max_days` (90 by
  default), so no token a portal user minted stays usable past that. Every such token is
  a `PersonalToken` row naming its user, scope and application, listed under User management →
  Personal tokens, and every call it makes carries its id on the audit row. A console user
  holding the same profile gets the Personal tokens tab of My Account, for every scope.
- Leave `log_mcp_level` at its default `info` in normal operation, and **never leave `debug`
  standing**: `debug` stores raw request parameters and what a tool said when it refused a call, which may
  contain data your users would not expect to find in an audit log — a refused password value or a whole attachment
  among them, readable by anyone who may read the audit rows, through this endpoint too (README, *Audit trail*, says
  what and how to keep it off this channel). Drop to `error` only as a deliberate volume decision,
  knowing successful calls then leave no trace.
- Set `mcp_audit_retention_days` against your own data-retention policy: iTop has none for its event log, and without it the audit table only grows.
- **Forward the audit rows yourself; the module has no forwarder.** It writes `AltiooEventMCPService`
  objects into iTop and sends them nowhere. To feed a SIEM or central log store, have it poll iTop's own
  REST/JSON API: `core/get` on `AltiooEventMCPService` (an OQL `key` such as `SELECT AltiooEventMCPService
  WHERE id > <last id seen>`), from a dedicated account holding `REST Services User` and a profile that
  may read that class, with a REST-scoped token or login — never an `MCP*` token, which cannot call REST.
  Whatever the account reads, a `debug` row carries raw request parameters (README, [*Audit
  trail*](README.md#audit-trail)). Pull before [`mcp_audit_retention_days`](README.md#configuration) purges.
- **Set `mcp_token_max_days` if no console token should outlive a period you choose.** Off by default; above 0 a token
  used in console mode that never expires, or expires later than that many days from now, is refused — an application
  token included, since iTop gives it no expiry — and a malformed value refuses every token login
  ([ADR 0020](doc/adr/0020-an-operator-can-bound-how-long-a-console-token-lives.md)). Portal mode has its own,
  `mcp_portal_token_max_days`, on by default.
- **Set `mcp_max_writes_per_hour` for any credential that can write.** Off by default; above 0 it caps the
  objects one credential (a personal token, an application token, or a login) may create, change, delete or
  attach to in a rolling hour, so a steered agent holding a write-grade token has a ceiling the model does not
  have to obey. A dry run never counts, a bulk call is refused whole, and when the module cannot count (audit
  logging off, `log_mcp_level` at `error`) or the value is malformed it refuses every write and still serves
  reads ([ADR 0019](doc/adr/0019-an-operator-can-cap-committed-writes-per-credential.md)). **It does not replace
  the limit below:** it counts committed objects, not calls, and calls that overlap can overshoot it.
- **Rate-limit and cap concurrency in the web server or proxy in front of the endpoint.** The
  module counts nothing, and it is the wrong place to: by the time its first line runs, iTop has
  already loaded its datamodel, so a limiter there would still pay most of the cost of every call
  it refused, and it would need state shared across stateless PHP workers. A request refused by
  the web server never starts PHP. Cover both paths the file answers at (`env-<env>/` and
  `extensions/`), and key the limit on the credential as well as the address, since one token
  can be used from many addresses. In nginx, for example — adapt the path prefix and the rates:

  ```nginx
  # http {} context - both headers, or switching to Auth-Token walks around the limit
  limit_req_zone  "$http_authorization$http_auth_token" zone=mcp_token:10m rate=5r/s;
  limit_conn_zone "$http_authorization$http_auth_token" zone=mcp_token_conn:10m;
  # a request with no credential has an empty key there, and nginx does not count a request with an empty key
  limit_req_zone  $binary_remote_addr zone=mcp_addr:10m rate=10r/s;

  # server {} context
  location ~ ^/(env-[^/]+|extensions)/altioo-mcp/index\.php$ {
      limit_req  zone=mcp_token burst=20 nodelay;
      limit_req  zone=mcp_addr  burst=40 nodelay;
      limit_conn mcp_token_conn 4;
      limit_req_status  429;
      limit_conn_status 429;
      # ... the PHP handling this location already had
  }
  ```

  Key on both headers a token can arrive in, `Authorization` and `Auth-Token`. **Limit anonymous traffic by
  client address too**, as the second zone does: a request that brings no credential has nothing to key
  on, it is answered `401` and still leaves an audit row (method `exceptions`), so with no address limit an
  anonymous caller can grow the audit table as fast as the server answers; `mcp_audit_retention_days` bounds
  that growth only after the fact. The zone holds
  them in the web server's memory, as the web server
  already does for every request it handles. On Apache, `mod_qos` does the same job. Beyond
  per-token limits, the PHP-FPM pool's `pm.max_children` is what bounds the whole instance: keep
  it at what the database can serve, not what the hardware can fork.
- **Look for formula-shaped values that arrived another way.** `mcp_refuse_formula_values` checks
  what is written through this endpoint, not the console, REST, CSV import or a synchronisation.
  OQL has `REGEXP`, so a text attribute you export can be checked directly — one query per class
  and attribute, in the console's query tool or through `core_object_search_by_oql`:

  ```sql
  SELECT Server WHERE name REGEXP '^ *[-=+@]' AND name NOT REGEXP '^ *[-+]+[0-9 ().-]*$'
  ```

  The second condition leaves out phone numbers, negative numbers and dates, which is what the
  endpoint lets through too. A leading tab or carriage return is not matched by this pattern.

## Dependencies

Runtime dependencies are vendored in the archive and listed in `composer.json` /
`composer.lock`. The notable one is **`mcp/sdk`**, pinned to one minor in `composer.json` — a
pre-1.0 package, so its API can change between minors. The extension pins the minor it was tested against and treats an
SDK upgrade as a release of its own, with the test suite as the gate; nothing on an installed
instance changes until you install a new version of this extension. `composer audit` runs in CI
against the lock file.

The other one worth knowing about is **`nyholm/psr7`**, the PSR-17 implementation every request
and response is built through. No line of this module names it: it is located at runtime by
`php-http/discovery`, which makes it look unused to a reader and to anything that prunes
dependencies. `Psr17AvailabilityTest` fails if it goes missing. Nyholm rather than Guzzle
deliberately — iTop ships `guzzlehttp/psr7` itself, and a Composer autoloader prepends itself
when it registers, so of two in one process the one registered *last* answers first. That is
this module's: iTop registers its own on the first line of `index.php`, while this module's
`vendor/autoload.php` is a datamodel file and is loaded later, during `MetaModel::Startup()`.
So a second copy of that namespace vendored here would be the copy that *wins* — shadowing
iTop's own for every request to the environment, not only for the ones this endpoint serves. A
namespace iTop does not ship displaces nothing. `index.php` explains the ordering.

Seven packages nonetheless appear in both trees, and on that reasoning it is this module's
copies of them that answer. `VendoredDependencyResolutionTest` lists the seven and checks each
against what `composer.json` declares, with the one accepted divergence named in the file and
any eighth failing the test. The reverse question — whether the copies that actually answer
satisfy what *iTop's* own `installed.json` declares — is recorded there as a known gap rather
than answered; the versions cannot simply be pinned to iTop's, because the branches this module
supports do not ship the same ones.
