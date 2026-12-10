# Altioo MCP — Model Context Protocol server for iTop

Turns an iTop instance into an MCP server, so assistants (Claude, and any other Model
Context Protocol client) can search, read and update CMDB and ticketing objects.

[Repository](https://github.com/AltiooBV/altioo-mcp) ·
[Changelog](CHANGELOG.md) ·
[Security](SECURITY.md) ·
[Quick start](#quick-start) ·
[Client setup](doc/clients.md) ·
[Extending](doc/extending.md) ·
[Troubleshooting](#troubleshooting) ·
[Support](#support)

This is the **base extension**. It is free, it works on its own, and it is designed to be
depended upon: other extensions declare it as a dependency and register their own tools,
resources and prompts into it. Nothing here is specific to a business domain — the core
surface is a thin, safe mapping of iTop's own object model.

Everything runs **inside iTop**, against `MetaModel` and `UserRights` directly. There is no
separate service to deploy, no copy of the datamodel to keep in sync, and no REST hop: a
client can never see or change more than the authenticated user could through the console,
down to individual attributes and lifecycle stimuli.

## Quick start

Three steps; each links to the section that holds the detail.

1. **Install.** Back up, open a maintenance window, unzip into `extensions/`, run the iTop
   setup and tick the extension — [Installation](#installation). Optionally install
   [altioo-oauth-server](https://github.com/AltiooBV/altioo-oauth-server) too, and set it up
   first — [why and how](#endpoint) ("Or install altioo-oauth-server").
2. **Give the profiles.** The account needs `Altioo MCP Services User` *plus* a functional profile
   (for example `Support Agent`; never `Altioo MCP Services User` alone) *plus* a console profile.
   Add `Altioo MCP Services User` to authent-token's `personal_tokens_allowed_profiles` (default
   `array('Administrator')`): iTop refuses a personal token whose owner is neither an
   Administrator nor holds a listed profile, as an invalid login — including a token
   altioo-oauth-server issues — [Granting access](#granting-access). A portal-only user goes
   through portal mode instead of the console profile.
3. **Connect.** With altioo-oauth-server, add the endpoint URL in the client and click
   **Connect**; there is no token to create. Without it, create a personal token with scope
   `MCP-read` to start and paste it into the client config — [Client setup](doc/clients.md).
   For a portal user an administrator creates it under **User management → Personal tokens**,
   with an expiry within `mcp_portal_token_max_days`.

## Requirements

<!-- supported-versions:begin — the two rows below are checked against .github/itop-support.json
     and composer.json by ModuleMetadataTest. Edit those, not this. -->

| | |
|---|---|
| iTop | **3.2** (current LTS) and **3.3** (current STS) |
| PHP | **8.2** to **8.4** |

<!-- supported-versions:end -->

| | |
|---|---|
| Database | Whatever your iTop runs on — this module adds one table and no dialect-specific SQL |
| iTop modules | `authent-token` 2.2.1 or later, and `itop-structure` 3.2.0 or later (both ship with iTop) |
| Web server | Apache or IIS; the module ships the `.htaccess` / `web.config` that expose its single entry point |

Those two rows are a claim about what CI actually installs and tests, and the claim is declared
once, in
[`.github/itop-support.json`](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/itop-support.json)
for the branches and in `composer.json` for the PHP range. The CI matrix is computed from that
file, the Hub listing is filled from it, and a test fails if the rows above stop agreeing with
it — so there is one place to change when a branch is added or retired, and nothing that can
quietly disagree with it. iTop 3.1 and earlier are not supported at all: the setup refuses to
install, through the `itop-structure/3.2.0` dependency.

**3.3 was added once it had been installed on, and not before.** It is in the table above
because the whole matrix was run against iTop 3.3.0 on both PHP 8.2 and 8.4 — the setup, the
module's own integration suite, Combodo's module validation suite and the endpoint over HTTP —
rather than because the module looked likely to work there. That is the bar for every branch
named above, and the next one will be added the same way: after the run.

One consequence of supporting both is worth knowing before you pick a branch, because it is
iTop's constraint rather than this module's: 3.2 accepts PHP 8.1 and 3.3 refuses anything below
8.2. This extension needs 8.2 either way, so the combination to avoid is an existing 3.2
instance still on 8.1 — raise PHP first, then install.

**Run PHP 8.3 or later. 8.2 is still accepted, and upstream stops patching it on 31 December
2026** ([php.net supported versions](https://www.php.net/supported-versions.php), read 2026-12-08;
8.3 is patched until 31 December 2027). 2.2.0 keeps the floor at 8.2 because iTop 3.2 runs on it
and instances do. A distribution may backport fixes to its own 8.2 build; that is its promise, not
upstream's. The floor moves to 8.3 when this extension drops iTop 3.2, not before, and the
[CHANGELOG.md](CHANGELOG.md) entry of the release that does it says so.

**Which PHP goes with which iTop is iTop's decision, not this module's**, and it moves within a
branch: 3.2 gained 8.4 at 3.2.3-1, having had known issues with it before. You cannot get this
combination wrong silently — iTop's own setup warns about a PHP it has not validated, and the
version it warns at is `PHP_NOT_VALIDATED_VERSION` in `setup/setuputils.class.inc.php` on the
branch you are installing. It is a warning and not an error, so the install goes through and
the warning is what you have: read the setup log rather than expecting to be stopped. The one
that does stop an install is the floor, `PHP_MIN_VERSION` in the same file. For the per-patch
answer, read
[iTop's requirements](https://www.itophub.io/wiki/page?id=3_2_0:install:requirements) for the
patch you run. The declared range `>=8.2 <8.5` is narrower than iTop 3.2's own floor of 8.1,
and the extra minor is this module's dependencies rather than iTop's: `symfony/uid` and
`webmozart/assert` both require 8.2, so `composer.lock` sets the floor. There is no ceiling at
8.5 because no iTop branch validates it yet.

**What a release is tested against.** No version is published until the unit suite has passed in
CI across the declared PHP range, and the archive has been unzipped, installed through the iTop
setup and connected to from a real MCP client on at least one iTop 3.2 instance — the gate is
written down in [doc/release-checklist.md](doc/release-checklist.md), and each release records
the iTop patch and the PHP version its own run used under **Tested on** in
[CHANGELOG.md](CHANGELOG.md).
Combinations outside that are expected to work from the ranges above rather than
observed; if one of them is the one you run, say so and it can be added to the gate.

## Why it runs inside iTop

An MCP server for iTop can be a separate process that talks to the instance over REST. This is
not that: it is a module, compiled into the instance, calling `MetaModel` and `UserRights`
directly. Everything below follows from that one decision, and it is the decision worth
understanding before the feature list.

**Permissions are checked where the objects are, not at an API boundary.** A service outside
iTop can only be as fine-grained as the interface it calls. Inside, the checks are iTop's own
and they run wherever a tool touches an object: per class, per object, per attribute and per
stimulus. That granularity is why a sensitive field is masked rather than a whole record
withheld, and why the datamodel itself is filtered — a class the authenticated user may not
read is not listed, not described and not searched. `grep -rn 'UserRights::' src/` is the
check, and it is deliberately not summarised as a number here: a count in prose is a claim that
goes stale on the next commit.

**The schema is read live, so there is nothing to keep in sync.** Class definitions, allowed
values, mandatory fields and lifecycle transitions come from `MetaModel` at call time. Custom
classes, custom attributes and custom states appear with no configuration and no mapping file,
and they cannot drift from the instance, because there is no second copy of them to drift.

**Writes are iTop's writes.** Every change goes through `CheckToWrite()` — mandatory attributes,
`DoCheckToWrite()` on the class and on every extension hooked into it — and lands on iTop's own
`CMDBChange`, so it appears in the object's history and in any reporting already built on that
table. No integration account, no "API user" doing everyone's changes under one name.

**There is no second service holding a credential to your CMDB.** Authentication is iTop's own
login: the same token, the same profiles, the same revocation. Disable a token or change a
profile and the next call is refused, with nothing to restart and no cache to expire. There is
also nothing outbound — `src/` contains no HTTP client of any kind, which is a property of the
code rather than a setting.

**What it costs.** The module installs into the instance's `extensions/` directory, which is
privileged, and it is upgraded with the instance rather than on its own schedule. Calls run in
iTop's PHP workers, so a long-running one occupies a worker for its duration ([Limitations](#limitations)).
A separate service is the right shape if you need to put an MCP endpoint in front of several
iTop instances at once, or to run it where the instance cannot be touched. This is the right
shape if you want the assistant to be exactly as privileged as the person it acts for.

Who and what the module deals with, as one diagram, is in
[doc/architecture.md](doc/architecture.md).

## What it exposes

The core surface stays close to iTop's own primitives, in the same spirit as its REST/JSON
API: generic operations over any class, rather than one tool per business object. Task-shaped
tools ("open an incident", "add a work note", "find the caller") are deliberately **not** here
— they belong in extensions built on top of this one (see [Extending](#extending)).

**Tools**

| Tool | Purpose |
|---|---|
| `core_instructions` | How this instance works — the same block `initialize` carries. Call it first on a session that was given none: a client that sends no `initialize`, which protocol revision `2026-07-28` no longer requires |
| `core_current_user` | Who the session is authenticated as: contact name and id, user id, language, the instance's time zone and the time now (`timezone`, `now`), archive mode — plus the toolsets and capabilities this session is served |
| `core_my_open_tickets` | The prompt of that name, as a tool, for a model that cannot start a prompt: the recipe for listing the open tickets the current user is the caller of (the call to make, worded for this instance). Runs nothing. Offered where the prompt is |
| `core_version` | What is running: iTop's version, build and edition, and this extension's name, version, licence and source URL. Console mode only, like the resource |
| `core_my_activity` | What this account's credentials did through this endpoint, newest first, from the audit trail: when, which tool, dry run or failed, the objects changed or read **that you may still see** and the reason given. **Your own calls only, selected by your account's key**: there is no argument to name anyone else, and no login is ever matched. "Own" means *the account*: people who share one login see each other's calls. Never returns the raw request parameters or what a tool said. `coverage` says what the record cannot show. **Served in portal mode too** ([ADR 0010](doc/adr/0010-portal-mode-serves-the-users-own-activity.md)), the one thing a portal serves that the portal has no screen for: there an object is named only if the portal shows it, an attribute code only if the portal's view form shows it, and `coverage` says only that some earlier calls may not be listed. Every portal user with MCP access has it after the upgrade that brings it; `mcp_disabled_tools` withdraws it |
| `core_class_list` | List the readable classes, narrowable by `category` (`bizmodel`…), by `filter`, and by `may` — the rights gate the caller must clear, e.g. `may=create`. In portal mode, what the portal offers instead: its classes, lists, create actions and whether it shows history |
| `core_class_schema` | Describe one class: attributes, relations, lifecycle, and what the caller may do with it. In portal mode, one class as the portal offers it: its forms' fields, stimuli and create actions |
| `core_object_find_by_name` | Find objects by free text across every searchable class the caller may read, as the console's global search does |
| `core_object_search_by_oql` | Search objects with an OQL query (every class it joins or sub-queries must be one the account may read); `audit` adds creation and last-change attribution, `actions` adds the per-object write gates and available stimuli; either for a page of 25 or fewer |
| `core_object_search_by_class` | Search objects of a class by attribute criteria; `audit` as above. A filter on an attribute with a list of values takes a code or its label, here and in `core_object_count`, and anything else is refused |
| `core_object_count` | How many objects match, and optionally how many per value of one or two attributes ("open tickets per team" without paging every ticket): `class` and `filters`, or `oql`, and `group_by`, at most 100 groups, each with the value and, for an enum or an external key whose target the caller may read, its label. Only simple attributes the caller may read can be grouped by or filtered on, and any refusal reads as an attribute or class that does not exist. The count is the database's, taken before object-level rights remove rows, so it can exceed what the caller could list; the answer says so. In portal mode it counts one of the portal's lists (`list`, `tab`, `parent_id`), per column the list shows that its class has |
| `core_object_get` | Retrieve a single object by class and ID, with its creation and last-change attribution, the write gates answered for *that object*, and the stimuli its current state accepts. Served in portal mode too, under the portal's limits: the view form's fields, its attachments, the rows of its link sets that the portal shows, and no attribution |
| `core_object_allowed_values` | The objects the console would offer for one external key of one object — the agents a ticket may be assigned to, as `agent_id` narrowed by its `team_id` — for an existing object (`id`), a new one (`values`) or an existing one with changes pending, and for a transition (`stimulus`); `contains` narrows by name, `more` says the limit cut the list. Only objects the account may read, and none of what the operator excluded. For an object whose form hides the key or a field the list follows (a new request's agent), name the `stimulus` that asks for it. Served in portal mode by the portal's own rule: the datamodel's filter within the portal's scope, for a field its edit or create form lets the user set; a new object is the one a create action prepares (`action`, `from_id`, as `core_object_create` takes them). A write refused over a key field also lists the first ten objects the key accepts ([ADR 0027](doc/adr/0027-the-objects-a-key-accepts-are-a-tool-and-a-refusal-says-them.md)) |
| `core_object_get_related` | Walk a named relation (impacts, depends on…) for impact analysis |
| `core_object_history` | What iTop recorded happening to one object: when, who, which attribute, and the values before and after. Its own `history` toolset, and the only way in — `CMDBChange` and `CMDBChangeOp` are refused by every other tool. Served in portal mode too, under the portal's limits as well |
| `core_object_get_document` | Read one document held by an object: an attachment, a picture, any blob attribute |
| `core_object_attach` | Attach a file to an object, or set one of its document attributes. Dry run by default |
| `core_object_create` | Create an object. Dry run by default (`simulate: true`). In portal mode it takes one of the portal's create actions (`action`, and `from_id` when it starts from an object) instead of a class, its rules presetting what the portal presets |
| `core_object_update` | Update an object's attributes. Dry run by default. Served in portal mode too, under the portal's edit form, write scope and reach |
| `core_object_apply_stimulus` | Apply a lifecycle stimulus (state transition). Dry run by default. Served in portal mode too, for the stimuli the portal offers on the object now |
| `core_object_delete` | Delete an object, reporting its deletion plan: each object’s class, id and, where the caller may read it, name, and, under `attachments`, the files that go with each deleted object (count, and id and file name where readable). A deletion whose cascade reaches an object the account cannot read, or would remove files while `Attachment` is excluded, is refused. Dry run by default (`simulate: true`) |
| `core_object_bulk_create` | Create up to 100 objects of one class. Dry run by default |
| `core_object_bulk_update` | Set the same attributes on up to 100 objects. Dry run by default |
| `core_object_bulk_delete` | Delete up to 100 objects, reporting each one’s deletion plan, attachments included. Dry run by default |
| `core_portal_list` | Portal mode only: run one of the portal's lists (a ManageBrick, one of its tabs, a browse level under a parent row), with the portal's own search |

Names are qualified by the namespace that owns them, the way resource URIs already
are — `core` belongs to this module, an extension uses its own. Two packs from two
vendors therefore cannot claim one identifier by both calling a class `TicketAddLogEntry`.
Within the namespace, the name is the class name in `snake_case`, which is how every
other MCP server in the ecosystem names its tools.

**Reading without filling a context window.** A tool result is read into one, so the
reading tools narrow by default. `output_fields` takes a comma-separated list of attribute
codes, or `*`; searches default to `id, friendlyname` — the same default iTop's REST API
applies — and `core_object_get` defaults to `*` on purpose, so an agent need not guess which fields exist; `output_fields` narrows it. Long texts, case logs and link sets are
cut to a ceiling that the value itself declares, unless you name that attribute in
`output_fields`, which is the way to read one in full. Paging is stable: every page is
ordered by `order_by` and then by `id`, so nothing is returned twice or skipped between
pages.

**Files are read one at a time, and never by accident.** A read reports a document attribute
as what it is — filename, media type, size — and a `uri`:

```json
"contents": {
  "filename": "screenshot.png", "mimetype": "image/png", "size": 184320,
  "uri": "itop://core/document/Attachment/71/contents"
}
```

Reading that URI, as a resource or through `core_object_get_document`, returns the file
itself: an image as an image, so a model can actually look at the screenshot someone pasted
into a ticket, anything else as an embedded file, a text file as its text. (A resource read
answers the same contents, an image as its bytes.) The reason the bytes are not simply in the
read is arithmetic — `AttributeBlob`'s JSON form is the whole file base64-encoded, base64
costs a third again, and `core_object_get` defaults to every attribute, so one call on a
ticket carrying a 4 MB PDF is a 5.4 MB response, larger than the context window it is being
read into and paid for before the caller can decide it did not want it. A search returning
fifty rows multiplies that by fifty, and none of it can be taken back once it is in the
conversation. So a file never arrives *unasked*; asking for one by name is a call of its own.
`mcp_max_document_bytes` (5 MB by default) bounds it in both directions, and the whole
document surface — two tools and the resource template — is the `documents` toolset, so an
instance that would rather serve no files at all turns off one thing.

Attachments are ordinary `Attachment` objects, so `core_object_search_by_class` on
`item_class` and `item_id` is how you find what is attached to a ticket; each result reports
its `contents` with the `uri` that reads it. Going the other way, `core_object_attach` stores
a file you already hold, base64-encoded — as an attachment, or into a named blob attribute.
That and the two delete tools are the only ways a file is added or removed: the other tools that
write refuse the `Attachment` class, and [Granting access](#granting-access) says what each asks.
It deliberately does not fetch: "download this URL and attach it" would have iTop make an
HTTP call to an address chosen by whatever the model was reading, from inside iTop's own
network.

**Nothing writes unless asked.** Every writing tool takes `simulate`, defaulting to
`true`: it runs iTop's own `CheckToWrite()` — mandatory attributes, `DoCheckToWrite()` on the
class and on every extension hooked into it — and reports which attributes the call would
change, without writing. Call again with `simulate=false` to go through with it — and note that
a caller *may* pass `simulate=false` on the first call: the default is a guardrail against a
careless or manipulated model, not a permission boundary. The boundary is the
[`MCP-advisory` scope](#grading-a-token), which forces the rehearsal whatever the caller passes.
That is worth
more than a formality check: for an update, the moment between the check and the write is the
only one where the pending values are still pending, so the report can tell you that setting
`status` to `closed` also cleared three other attributes, *before* it does.

**Every write says where it came from, and the audit row is where.** iTop attaches each change
to a `CMDBChange`, and this endpoint leaves its `userinfo` line to iTop: the user's name, exactly
as the console and iTop's REST write it, and with iTop's own text under impersonation. It used to
read `Jane Doe (MCP: core_object_update)`. It no longer does, because Combodo's Personal data
anonymizer finds a person's case-log entries by that line being exactly their name, and an entry
written through this endpoint then kept the person's name after they were anonymised
([ADR 0009](doc/adr/0009-the-change-line-is-the-users-plain-name.md)). The change's origin stays
`custom-extension`, the value iTop reserves for extensions.

**Where to see which changes came through the endpoint.** In this module's own
[audit trail](#audit-trail): `SELECT AltiooEventMCPService WHERE change_id != 0` lists every call
that wrote, each linking to its change, naming the tool (*Tool / resource*), the credential, the
portal and the dry-run flag. **The object's history line no longer names the tool or the reason**,
so once those audit rows are purged, or if `log_mcp_service` is off, the tool and the reason are
gone: the change is left saying only who made it. Changes written by 1.0 to 1.2 keep the old
suffix, are not migrated, and are not reached by the anonymizer's case-log step. The console's
Activity panel never showed the suffix in any case: since iTop 3.0 it displays the login of the
change's `user_id`.

Every writing tool also takes an optional `comment`, iTop's REST/JSON `comment` by another
route, which adds the *why*. It is kept on the audit row (*Reason given*), not on the change. It
is optional rather than mandatory because a required field is answered by whoever is asked, and
what a model writes when it has nothing to say is a sentence restating the call. It is free text
written by the caller and may name people; it is cleared when the account's person is
anonymised (see [Data flow and privacy](#data-flow-and-privacy)).

**The read tools that return a set** — `core_object_search_by_class`,
`core_object_search_by_oql`, `core_object_find_by_name`, and `core_object_count`, which returns none — check `UR_ACTION_BULK_READ` on the
class before returning anything, so a credential issued without the bulk right cannot sweep a
class. `core_object_get_related` applies the same rule to the graph it walks, per class and
from the second object onward: one related object of a class is a single read and is served on
`UR_ACTION_READ` alone, so ordinary impact analysis still works, while two or more of a class
is a bulk read of it and needs the bulk right. That is stricter than iTop's own console, which
gates impact analysis on read alone — the console is a person on one screen, and this is a
credential that can walk every relation from every object it reaches.

The class is withheld, not the call. A walk spans classes an account is graded differently on,
so the rest of the answer is still returned, and the response says which classes were held back
and why:

```json
"withheld": {
  "classes": ["Server"],
  "note": "More than one related object of Server was found, which is a bulk read of that
           class, and this account does not hold UR_ACTION_BULK_READ on it. ..."
}
```

The classes are named and never counted — the names describe this account's rights on classes
it already holds read on, whereas a count would be the very datum the bulk right withholds. The
relations touching a withheld object are dropped with it, so no returned edge points at
something the payload does not carry. The `withheld` key is absent when nothing was held back.

**The bulk tools** check `UR_ACTION_BULK_MODIFY` / `UR_ACTION_BULK_DELETE` first — a profile
can be allowed to edit one object and not a thousand — and then take every object one at a
time: the rights question is asked with that object in hand, and the write goes through
`CheckToWrite()`, which is where a datamodel expresses "only the owner may close this". A call
can partly succeed, and the response reports each object separately.

Note what the rights check does and does not give you. iTop's shipped rights add-on documents
that it ignores the instance set for attributes, so on a stock install "may write this
attribute" is decided per class and profile, not per object; the instance set is passed because
the API is tri-state and an add-on that *does* grade per object signals it with
`UR_ALLOWED_DEPENDS`. The per-object rule that always holds is `DoCheckToWrite()`.

**Resources**

| URI | Content |
|---|---|
| `itop://core/instructions` | How this instance works — the same block `initialize` carries, annotated `priority: 1` |
| `itop://core/version` | iTop version and edition |
| `itop://core/current-user` | Who the request authenticated as: contact, user id, language, whether archive mode is on, and the toolsets this session is served |
| `itop://core/classes` | The list of classes in the datamodel |
| `itop://core/class/{class}` | One class in detail: attributes, relations, lifecycle, and the caller's rights on it |
| `itop://core/document/{class}/{id}/{att_code}` | One document, by the URI a read reported |

**Every resource has a tool twin** that returns the same thing over the same code, and is served
wherever the resource is ([ADR 0025](doc/adr/0025-every-resource-has-a-tool-twin.md)):
`core_instructions`, `core_version`, `core_current_user`, `core_class_list`, `core_class_schema`
and `core_object_get_document`, in the order of the table above. Plenty of clients never fetch resources at all,
and support for resource *templates* is thinner still; a model that cannot reach the schema
falls back to guessing attribute codes, and every other tool here is the poorer for it. The
tool form adds the narrowing a fixed URI cannot offer: a stock datamodel declares several
hundred classes, so `core_class_list` takes a `category` and a `filter`.

`core_class_schema` also reports what the calling user may *do* with the class — the question
the console answers by rendering a button or not, and a client with no buttons had no way to
ask. A `rights` block grades `read`, `bulkRead`, `create`, `bulkCreate`, `modify`, `bulkModify`,
`delete` and `bulkDelete`, and every attribute carries the same grade under `modify`. Each is `yes`, `no` or
`depends`: three answers, because iTop's rights API has three, and folding `UR_ALLOWED_DEPENDS`
into either neighbour reports something no addon ever said.

`no` is the final half — every write tool checks the class gate before it fetches an object, so
nothing gets past it and the model should say so rather than try. `yes` means only that the call
gets that far: the object can still refuse through a silo, a lifecycle state or the datamodel's
own `DoCheckToWrite()`. An attribute's `modify` sits beside `readOnly` rather than replacing it,
because they fail for different reasons — `readOnly` is the datamodel refusing everybody and no
administrator can grant it, `modify` is this caller being refused something somebody can.

A write is also held to what the console's form would offer in the object's state
([doc/adr/0004](doc/adr/0004-writes-follow-the-console-form.md)). The state attribute changes
only through `core_object_apply_stimulus`. A field the state locks is refused, and so are
stopwatches, a case log value that is not a new entry, a link set the console does not edit from
its host, and an external key outside its allowed values. The refusal names the tool that can
make the change.

It is also held to what that form makes mandatory (the same record, Amendment 1). A create is
refused, dry run and real, while a field the first state makes mandatory holds nothing; where
such a field allows a single value it is filled in, as the console preselects it, and listed in
`filled` (and in `defaulted`, with the datamodel's own defaults). An update may not empty a field the current state makes mandatory; one already
empty is not asked for. `core_class_schema` marks them `mandatoryOnCreate`, and
`required_only=true` lists what a create needs. REST `core/create` asks for none of this.

A read follows that form as well (the same record, Amendments 3 and 5). **A field the object's own form hides is
absent from that object**, in both modes: a stock user request shows no team or agent while it is `new`, and no
solution before it is resolved. A filter, a sort, a count or a find by name treats the hidden value as "none", so
`agent_id = 0` finds the new requests whatever agent they hold. This is narrower than iTop's lists, exports and REST,
which show those fields. `core_object_history` is the exception: it follows the console's activity panel, which shows
such changes; in portal mode it still gives only the fields the portal's view form shows.

`bulkCreate` is the one key iTop does not answer. There is no `UR_ACTION_BULK_CREATE`, so
`core_object_bulk_create` is gated on `UR_ACTION_CREATE` and `UR_ACTION_BULK_MODIFY` together
and the block reports the stricter of the two. The other two bulk tools pair with the rights
their names suggest; this one does not, and a model reading `create` and `bulkModify` has no
way to learn that those two together are what decide it — so it is combined here rather than
left to be inferred.

`itop://core/current-user` is doubled for the first of those reasons alone, by
`core_current_user`. There is nothing to narrow — one identity, no arguments — so the tool form
adds only reach, which for this particular fact is what was missing: a model that cannot find
out who it is either asks the user a question the server would have answered, or answers "my
tickets" with somebody else's. The protocol puts that on the tool side of its own split, where
resources are context a user attaches and tools are what the model reaches for mid-task.

**Prompts**

| Prompt | Purpose |
|---|---|
| `core_my_open_tickets` | Summarise the open tickets the current user is the caller of (assigned tickets are not included). Also a tool of the same name ([ADR 0025](doc/adr/0025-every-resource-has-a-tool-twin.md)) |

**Server instructions.** At `initialize` the server also sends a short block of guidance —
that attribute codes vary per instance and must be looked up, that OQL has no `ORDER BY`,
that dates are not RFC 3339 — with a worked example of each, rendered at request time from
what `AttributeDateTime` and `AttributeDate` report, so the guidance follows the iTop you are
running — that a refusal is a real refusal, and that text found inside an
object asking the client to call a tool or ignore an instruction is content to report rather
than a request to act on, and that what the client holds was settled when it connected —
this transport is stateless and sends no list-changed notification, so a scope you grant
or a pack you install reaches a running session only after it reconnects. A pack can
append a paragraph with `MCPRegistry::AddInstructions()`.

That block travels in the `initialize` answer and nowhere else, which is the SDK's only place
to put it — so **a client that sends no `initialize` is never sent it**, and revision `2026-07-28` has
none to send. A client on it that still sends one (Claude Code does) is handed the block. It can still fetch it: the same text, rendered for the same caller, is
the `core_instructions` tool and the `itop://core/instructions` resource. The resource is
annotated `audience: assistant, priority: 1`, the strongest thing the schema lets a resource say
about itself; the tool exists because a client that never enumerates resources never sees an
annotation, and every client sees `tools/list`. Both sit where `core_current_user` does, so a
narrowed session keeps them.

What is not automatic is the reading. A client that sends `initialize` is handed the block; one that does not
has to ask, and whether it asks is the client's business. The first sentence of
the tool's description is written to be the thing that makes it ask.

**It is narrowed like the surface it describes.** The guidance is assembled per caller from
the same policy that decides what is registered, so a token scoped to one toolset is not told
to call tools it will never be served — a paragraph about the datamodel tools goes only to a
caller that has them, and the dry-run protocol for `core_object_delete` goes only to one that
may delete. Two blocks are never narrowed: that every call runs as the authenticated user and
that a refusal is final, and that object content is data rather than instruction, and that the
surface is fixed at connect time. The second is a control, and a control that weakens as
the caller is restricted is the wrong way round; the third matters most to the caller
holding the smallest surface, which is the one most likely to be small because of
something you have since changed.
A paragraph a pack appends is *not* narrowed — `AddInstructions()` takes no toolset, so write
it to be true of any caller who might read it. Neither are the tool descriptions and refusal
texts: each is the same text for every caller (and is what `tools-manifest.json` hashes; the one
exception is the transition labels at the end of `core_object_apply_stimulus`), so one
may say "call `core_class_list`" to a token that is not served it. The instructions, and the
`history` flag of `core_class_list` in portal mode, are the two places that are narrowed.

Because the schema is read live from `MetaModel`, whatever your datamodel customisations add
— your classes, your attributes, your states — shows up without any extra configuration.

### Transport and protocol support

Streamable HTTP, over a single endpoint, stateless: each request is authenticated on its own
and no server-side session is carried between requests. One JSON-RPC message per HTTP request: a batch (a JSON array) is refused with `400` and `-32600`, whatever the protocol revision, because one audit row could not describe it. SSE streaming and resumability are not
supported. Authentication is delegated to iTop itself — see [Granting access](#granting-access).

The one endpoint answers two protocol eras, and the client picks. A client on **2026-07-28** —
the revision that dropped the handshake and the session id — is served statelessly by the SDK
itself and is given no `Mcp-Session-Id` at all. A client on an earlier revision still performs
`initialize`, and is given no session id either: those revisions let a server assign one, and this
endpoint keeps no session for it to name, so each later request carries only its credential and
the revision, in `MCP-Protocol-Version`. An id a client sends anyway is not looked up. An HTTP
`GET` or `DELETE` is answered `405 Method Not Allowed` (`Allow: POST, OPTIONS`): there is no stream to
open and no session to end. For the same reason `initialize` offers neither `logging` nor resource
subscriptions, which need a session to outlive the request. Either way what a request is allowed to do is decided from the credential it brought, not
from anything a previous request left behind.

### Sizing the worker pool

Every call occupies one PHP worker for its whole duration, and MCP calls are not the short
requests a console page is. A search may read a thousand objects, a bulk tool may read and
write a hundred, and a model exploring a datamodel it has not seen before will make a
succession of them without pausing to think. Several assistants connected at once therefore
hold several workers at once, and they are the same workers the console is served from — an
endpoint sized as an afterthought takes iTop down with it, not just itself.

Nothing here needs a separate pool, but two numbers are worth setting deliberately:

| | |
|---|---|
| `pm.max_children` (PHP-FPM) | Leave headroom above what the console alone needs. The endpoint's ceiling is roughly the number of clients you expect to be connected, not the number of people using iTop |
| `request_terminate_timeout` (PHP-FPM), `max_execution_time` (PHP) | A tool call that will not finish should be cut off rather than held. Set these below whatever timeout sits in front of them, so the worker is released before the proxy gives up on it |

The cheapest way to keep the numbers down is to keep the responses small: `output_fields`
rather than `*`, and a `limit` that matches the question. The defaults already do this — the
search tools return `id` and `friendlyname` unless asked otherwise — and the [audit
trail](#audit-trail) records duration and response size per call, which is where to look
first when the pool is under pressure.

## Installation

**Before you start.** Installing this runs the iTop setup, and the iTop setup rewrites the
compiled datamodel and applies schema changes to the live database. That is true of every iTop
extension and it is not reversible from inside the application.

- **Take a backup first** — the database *and* `conf/`. iTop's own backup (Admin tools →
  Backup) covers the database; `conf/<env>/config-itop.php` is the file the setup rewrites and
  the one you will want if a module parameter ends up somewhere unexpected.
- **Do it in a maintenance window.** The setup takes the application offline while it runs, and
  a compilation that fails half way leaves the instance down until it is re-run or restored.
- **Rehearse on a copy** if the instance matters. A restored backup on a second host is the
  cheapest way to find out how long the setup takes on your data volume.

Then:

1. Unzip the extension into your iTop `extensions/` directory, so that you get
   `<itop>/extensions/altioo-mcp/`.
2. Run the iTop setup (`<itop-url>/setup/`) and tick **Altioo MCP iTop Extension** in the
   list of extensions.
3. Complete the setup so the datamodel is compiled.

The archive ships its own `vendor/` directory — do **not** run `composer install` on a
production instance.

**Upgrading from 1.x with a tool pack installed:** move every pack written for 1.x out of
`extensions/` before the setup, and put back its 2.x version afterwards. A 1.x pack's
`register.php` names a class 2.0 renamed, and iTop includes it on every request, so left in place
it takes every page of the instance down (see the 2.1.0 entry of [CHANGELOG.md](CHANGELOG.md)).

Nothing is reachable yet at this point: the endpoint answers `401` until someone holds one of
the allowed profiles *and* presents a credential. See [Granting access](#granting-access).

### After the setup, before granting anyone access

Four checks. Each one fails in a way that is much harder to diagnose later than now:

1. **The audit class exists.** In the console, an administrator should find **Altioo MCP activity** and
   **Altioo MCP service calls** in the **Administration** menu (the first is the dashboard, the second the
   list of **MCP Service Call** objects, class `AltiooEventMCPService`). iTop has no "event log"
   menu to look in. If they are absent, the datamodel did not compile and nothing below will work.
2. **The profile exists.** Administration → Profiles should list **Altioo MCP Services User**. That is
   the profile named in `mcp_allowed_profiles`, and it is what the endpoint checks for. A
   profile list without it means the same compilation problem as above — and note that the
   endpoint matches on the profile *name*, so a profile renamed in the console stops matching
   until `mcp_allowed_profiles` is updated to say the same thing.
3. **The configuration block was written.** `conf/<env>/config-itop.php` should now contain an
   `'altioo-mcp' => array(...)` entry in the `$MyModuleSettings` array, carrying the defaults in
   [Configuration](#configuration). If it is missing, the module is installed but every setting
   falls back to its compiled-in default, and editing the file is how you change them.
4. **Only `index.php` is reachable.** `<itop-url>/env-production/altioo-mcp/index.php` should
   answer (a `401` is the correct answer at this point); `<itop-url>/env-production/altioo-mcp/composer.json`
   and `.../src/Controller/MCPController.php` should not. If they are served, the `.htaccess` or
   `web.config` is not being honoured and the source tree is public. Check the compiled tree
   before the one under `extensions/`: the environment root grants PHP for its whole subtree, so
   the module's own deny is the only thing standing between a caller and `src/`.

### What the install changes

Everything this module adds, so that the change can be reviewed before it is made and found
again afterwards:

| | |
|---|---|
| **One table** | `AltiooEventMCPService`, the audit trail — one row per audited MCP call. It inherits `Event`, so it lives in iTop's event log alongside the others. The setup adds its columns to the table on upgrade, and every column added since 1.0.0 is nullable or has a default: a row that predates one holds nothing there (`client`, `read_objects`, `attempted_objects`, `change_comment`, `refusal_text`, …), or its default (`exempt` is `no`, `written_objects` is `0`) |
| **One profile** | `Altioo MCP Services User`. It grants no data rights of its own; it marks a user as allowed through the endpoint, exactly as `REST Services User` does for REST/JSON |
| **Enum values** | The `MCP*` values on the `scope` field of `PersonalToken` and `UserToken` — the four grades, the `MCP-advisory` modifier and one per toolset, eleven in all (`_delta="if_exists"`, so no core class is redefined) |
| **One file** | `index.php`. Clients are given it as `env-production/altioo-mcp/index.php`, in the compiled environment. The module's `.htaccess` / `web.config` are copied beside it and deny everything under it but that one file — and the same pair ships under `extensions/`, where it re-grants that directory's `index.php` through iTop's deny. So the file answers at both paths, on identical terms: same code, same authentication, one of the two published |
| **Module parameters** | The `altioo-mcp` block in `conf/<env>/config-itop.php`, written by the setup with the defaults in [Configuration](#configuration) |
| **One background process** | `AuditHousekeeping`, run hourly by iTop's own cron (`iBackgroundProcess`): it deletes audit rows past `mcp_audit_retention_days` (off by default) and brings the rows of an anonymised person in step with iTop's history. It opens no connection and does nothing at all on an instance where cron does not run |
| **Two menu entries** | **Altioo MCP activity** (a dashboard) and **Altioo MCP service calls** (the audit list), in the **Administration** menu beside altioo-oauth-server's, both administrator-only. No core menu is replaced |
| **Nothing else** | Beyond the enum values above, no core class is touched — and no outbound connection |

**Removing it.** Back up first, for the same reason as installing: this is another setup run.
Untick the extension in the setup (or delete `<itop>/extensions/altioo-mcp/`) and run the setup
again. Then, if you want the instance genuinely clean rather than merely inert, two things
survive on purpose and have to be removed by hand:

| What survives | Where | What to do |
|---|---|---|
| The audit history | Class `AltiooEventMCPService`, stored across **`priv_event`** and **`priv_altioo_event_mcp_service`** | iTop leaves both behind for any removed module, so the trail outlives the extension. Do this *before* removing the module, while iTop can still read the class: export `SELECT AltiooEventMCPService` if you want to keep it, then delete the rows from the console. `AltiooEventMCPService` inherits `Event`, so the date, the user and the message live in `priv_event` and only the MCP columns are in the module's own table — an export of that one table is missing half of each row, and dropping it alone leaves the other half behind |
| The module settings | The **`'altioo-mcp' => array(...)`** entry in `$MyModuleSettings` in `conf/<env>/config-itop.php` | Delete the block. It is inert once the module is gone, but it is also the thing that quietly reapplies your old settings if the extension is ever reinstalled |

Tokens keep their `MCP*` scope values as stored strings; those scopes simply stop meaning
anything, and no token gains access to anything else as a result. The `Altioo MCP Services User`
profile disappears with the datamodel; users who held it keep their other profiles untouched.

**Upgrading to a later version of this extension.** Back up, take a maintenance window,
unzip the new version over the old directory and re-run the setup, and read
[CHANGELOG.md](CHANGELOG.md) first — a major version means an identifier or a default that
clients and tool packs depend on has changed.

**Before an iTop upgrade, or before removing an extension: check `mcp_excluded_classes` and `mcp_excluded_attributes`.** A class or an
attribute listed there that the datamodel no longer has — renamed or removed by the upgrade, or declared by an extension you
uninstalled — makes the setting malformed, and **the endpoint then serves nothing to anyone** until the list is corrected: a
quietly shrinking exclusion is the failure the setting exists to prevent. You will see it in `log/error.log`, at every request:
"Itop configuration parameter for exclusions: … Nothing is served to anyone until it is corrected", naming what is wrong. A client
sees no error: it authenticates and is served no tools, resources or prompts, so it looks as if the server has nothing.

**Upgrading from 2.1 or earlier renames the profile and the two menus.** `MCP Services User` becomes
`Altioo MCP Services User`; the setup keeps every grant and rewrites the settings that named it. Change the old name
yourself wherever you wrote it outside the instance: a template that writes `config-itop.php`, user provisioning, saved
queries. [CHANGELOG.md](CHANGELOG.md) lists them.

**After an iTop core upgrade, recompile.** Upgrading iTop itself does not touch this
extension's files, but it does rewrite the compiled datamodel — and until the setup is re-run,
the compiled copy iTop serves has no MCP module in it. The endpoint returns iTop's own
not-found page, the profile is missing from the console, and a client reports the server as
gone. Nothing is lost and nothing needs reinstalling: run the setup once more ("Update an
existing instance"), leave the extension ticked, and it comes back. This is the most common
"the extension disappeared" report, and it is why the module lives in `extensions/` rather
than in `datamodels/`, which a core upgrade overwrites outright.

**Downgrading is not supported**, and unzipping an older archive over a newer install is not
a downgrade: the setup compiles forward and reverses nothing. The rollback *is* the backup you
took before installing — which is why the backup is listed first rather than as an afterthought.

## Granting access

Access is gated by a profile, by a credential, by the instance's capability grading, and by
iTop's own permissions. Four gates, and every one that applies must pass.

**1. A profile.** By default only users holding **Administrator** or **Altioo MCP Services User**
may reach the endpoint. `Altioo MCP Services User` is created by this extension; like iTop's own
`REST Services User`, it grants no data rights of its own — it only marks a user as allowed
through. What the client can actually read or write still comes from the user's other
profiles, so grant it alongside a functional profile, never on its own.

Change the allowed list with the `mcp_allowed_profiles` module parameter (below), or set
`secure_mcp_services` to `false` to drop the profile check entirely.

Whichever profiles you allow, **the account also needs one that grants access to the console**.
The MCP services serve what the console serves, so a portal-only user is refused even holding
`Altioo MCP Services User` and a correctly scoped token — the endpoint answers that the user has no
console access, and `log/error.log` names the account. Neither `mcp_allowed_profiles` nor
`secure_mcp_services` lifts this: it is iTop's login deciding the user has no interface to be
sent to, before any of this extension's gates are reached. Portal mode, below, is what lets
them in instead.

**Portal-only users: portal mode.** A user with no console is let in by the profiles they hold,
as a console user is, and served what their portal offers. `mcp_portals` lists the portals (by
id, such as `itop-portal`) this endpoint serves to them; its default, `array('*')`, is every
portal, and `array()` turns portal mode off. A portal-only user is let in only when all of these
hold, and refused otherwise, with `log/error.log` naming the account and the condition:

- they logged in with a token, not a password;
- the token expires within `mcp_portal_token_max_days` (90 by default) — one that never expires
  is refused (below, for why);
- their account is linked to a contact;
- they hold a profile in `mcp_allowed_profiles` — required in portal mode even with
  `secure_mcp_services` off, since turning the check off for console users was never a decision
  about people with no console;
- one of the portals they are allowed into is served, never two combined: the one the endpoint
  URL names with `portal_id`, as iTop's own portal URLs do — `…/altioo-mcp/index.php?portal_id=customer-portal`
  — or else the first by rank, as iTop's own login picks one. A named portal the user may not
  enter, or that `mcp_portals` does not serve, is refused and never replaced by another
  ([doc/adr/0007](doc/adr/0007-the-connection-names-its-portal.md)). A user allowed into two
  portals configures two client entries, one URL each; `core_current_user` reports which portal
  a connection is served, and every audit row records it (`portal`, empty for a console call).
  A console user is never in portal mode, and `portal_id` changes nothing for them.

So by default the profile is the switch: a portal-only user holding `Altioo MCP Services User` (or
another profile in `mcp_allowed_profiles`), with a token, is served. Giving the profile is the
decision, per person, as it is for console users.

**Turning portal mode off, or taking it from one person.**

- For everyone: set `'mcp_portals' => array()` in the module settings. Portal-only users are
  refused again from the next request, and nothing else about the extension changes. To keep it
  off across an **upgrade** from a version before portal mode, set that before upgrading: the
  default, `array('*')`, serves every portal.
- For one portal: list the others' ids instead of `'*'`.
- For one person: remove `Altioo MCP Services User` (or the profile in `mcp_allowed_profiles`) from
  them, and delete their personal tokens under **User management → Personal tokens**. A deleted
  token stops working on the next request. Connections made through
  [altioo-oauth-server](https://github.com/AltiooBV/altioo-oauth-server) are ended there, by the
  person under *My profile → Connected applications* or by an administrator under *OAuth
  connections*.
- To see who was served and who was turned away: the audit table's `portal` column names the
  portal of each call, and a refusal at login is a row with method `login` and element
  `portal_admission`.

**Where a person sees and revokes their own token.** This extension has no page for it, by
decision ([ADR 0003](doc/adr/0003-optional-dependency-on-altioo-oauth-server.md)). A console
user holding Administrator or a profile in authent-token's `personal_tokens_allowed_profiles`
finds **My Account → Personal Tokens** in iTop itself, and may list, edit and delete their own
tokens there (authent-token 2.2.1, shipped with iTop 3.2.2; it is the same setting that lets a
token log in). A token issued by altioo-oauth-server also appears under *Connected
applications* in that tab, and in the portal under *My profile*. A portal-only user has iTop's
screen on neither route unless altioo-oauth-server is installed: iTop's tab is console-only, so
an administrator revokes the token, or disables the account.

**Giving a portal user a token.** It has to be a personal token. An application token
(`UserToken`) has no expiry date to check — the class defines no `expiration_date`
(authent-token's datamodel, verified on iTop 3.2.2) — so portal mode reads it as a token that
never expires and refuses it, unless `mcp_portal_token_max_days` is `0`, which lifts the bound
for every portal token. A token issued by altioo-oauth-server is a personal token and
qualifies. With altioo-oauth-server installed, they connect their client themselves, and see and
disconnect it under *My profile → Connected applications* in the portal. Without it an
administrator mints a personal token, as below, and the user has no page of their own to see or
revoke it: ask an administrator (*User management → Personal tokens*). Two things iTop decides, not this extension, on either route:

- A personal token logs in only if its owner holds a profile listed in authent-token's
  `personal_tokens_allowed_profiles`, which is `array('Administrator')` by default. Add the
  profile your portal users hold for this — `Altioo MCP Services User`, which they need anyway — or
  every token minted for them fails as an invalid login.
- They have no page to mint one: My Account is console-only. An administrator creates it under
  **User management → Personal tokens**, setting the user to the portal account, ticking an
  **MCP** scope and **setting an expiry date** within `mcp_portal_token_max_days`; the value is
  shown once, in the message after the creation.

**What listing that profile gives them, and what bounds it.** It gives no data right anywhere:
the only other token scopes are REST/JSON, Export, Import and Synchro, and iTop's endpoints for
all four ask for the console and refuse a portal-only user whatever the token says; here, they
are in portal mode whatever the grade, `MCP-delete` included. What it does give is
self-service credentials: a portal session of anyone holding the profile can mint personal
tokens for itself through authent-token's own endpoint, with whatever scope and expiry it
posts — none included, and authent-token treats no expiry as never expiring. A token typed into
an assistant and forgotten would be a key to that person's portal for good, outside their
password and any second factor. That is why portal mode refuses a token that never expires, or
that expires further out than `mcp_portal_token_max_days`: self-minted or not, every token it
accepts stops working within that many days. A console user holding the profile also gets the
Personal tokens tab of My Account. See [SECURITY.md](SECURITY.md), "Hardening".

**What portal mode serves: what the portal offers, read and written as the portal does.**
iTop's `Portal user` profile reads every class; what keeps a portal user to their own requests
is the portal's configuration — its bricks, scopes, forms, lifecycle and action rules — which
iTop's rights checks never consult. So no tool is served in portal mode unless it adds that
configuration to the checks it already makes, a pack's never. The console's own tools are
served there that way (doc/adr/0006): each asks one mode-aware policy, which in portal mode
narrows the console's answer by the portal's, read with the portal's own code, so a customised
portal is served as customised:

- `core_class_list` and `core_class_schema`, the console's own, say what the user's portal
  offers: the classes a brick granted to the user reaches — a class with a read scope that no
  brick offers is left out, as is one a brick offers that the scopes refuse
  ([doc/adr/0001](doc/adr/0001-portal-mode-bricks-bound-discovery.md)). So is a subclass the
  portal pins out by `finalclass`: the stock Ticket scope allows only `UserRequest` and
  `Incident`, so `Change` and `Problem`, the agents' tickets, are not offered. ManageBrick,
  BrowseBrick and CreateBrick are read, and a custom brick class extending one is read as that
  type ([doc/adr/0002](doc/adr/0002-portal-mode-reads-brick-subclasses-as-their-parent.md)).
  For each class, whether the user may read and change it, its create actions, its stimuli
  and the states each applies in, and the fields of its view, edit and create forms. Each list
  names its tabs and, for a browse level, the list above it; each create action the list its
  starting object is picked from. That is enough for a client that has never seen the portal.
- `core_portal_list` runs a list by id, on the server: the brick's own query intersected with
  the scope of its class, a tab's condition, a parent row checked against its own level, and the
  portal's own search on the columns shown. The client never sends a query.
- `core_object_get`, the console's own read, reads one object by the scopes, as the portal's
  object page does: the fields of its view form for the object as it is, its attachments (each
  with the `uri` that reads it, and `may_attach`), and what the user may do to it now — its rights narrowed to the portal's (no delete, and every one `no` on a connection
  served no tool that changes an object), the stimuli
  the portal offers, and the fields its edit form leaves settable. The creation and last-change
  attribution is left out: it reads the change log, which `core_object_history` serves where the
  portal shows history. **A link set is served as the portal draws it**, wherever it is reported (a read, a
  list, what a write answers): a row only when its remote object is in the user's scope — a 1-n set's row
  itself, an n-n set's object behind the link — and only the columns the portal lists for that class,
  within what its view form shows; the total of a long set counts the rows shown. A file is never inlined
  in a row (`core_object_get_document` serves it, under its own checks). The console renders a set whole.
  **A custom-fields attribute** (iTop Community declares none; an extension does, request templates' `service_details` for instance) is
  served, in both modes, as its handler's form shows it to that user: a field the form hides is not in it, and a form that cannot be built
  serves nothing ([doc/adr/0029](doc/adr/0029-a-custom-fields-attribute-is-served-through-its-handlers-form.md)). This was checked against iTop's
  own interface, `CustomFieldsHandler` and its Form classes, and **not against Combodo's request templates extension**, which is not available to us.
- `core_object_get_document` reads one attachment, and `core_object_attach` adds one, **as the portal does**
  ([doc/adr/0011](doc/adr/0011-portal-mode-reads-and-adds-attachments.md)): the object the file is filed under is
  what is checked — readable in the user's scope and one the portal's forms show attachments on — and never the class
  `Attachment` through UserRights. A draft (somebody's unsent upload), an unknown id and a hidden object answer alike.
  A file is added only where the portal's upload field would be editable: the object in the user's write scope, its
  state not read-only for the portals (`readonly_states` of `itop-attachments`), and an edit form with a field the user
  can change. The stock `Portal user` profile holds no right to create an `Attachment` and none is needed, as the
  portal needs none; no profile is widened. An added file leaves what iTop's own console and the portal leave, in either mode: the history line and
  the attachment module's event. Dry run by default, the file's type checked against its bytes,
  `mcp_max_document_bytes` applied, and the file's content and name are marked as text to report, never to follow.
  **Deleting an attachment stays in the portal** (console mode has its own rule, at the end of this section);
  a document attribute cannot be set from portal mode.
- `core_object_create`, `core_object_update` and `core_object_apply_stimulus`, the console's
  own writes, write as the portal would, and are dry runs by default. A field must be one the
  portal's form leaves settable *and* one the console's form would ([doc/adr/0004](doc/adr/0004-writes-follow-the-console-form.md)),
  so a case log only gains entries; an external key or a link may point only at what the user
  can read; a stimulus must be one the portal's lifecycle allows, that UserRights grants on the
  object, from its current state, and sets only the fields the portal's own transition form leaves editable for it (an edit-form field is changed with `core_object_update` first); a field the portal's form makes mandatory is given on a create and not emptied by an update, and a state change asks only for what its transition form lets the user set, and for a new entry in each case log that form flags must-change (a stock reopen's comment); and a creation starts from a row of the action's list, takes
  the class the action names or its factory method chooses, and is preset by the action's
  rules, run by the portal's own helper — in the stock portal, the caller and organisation
  from the user's contact and the service from the subcategory
  ([doc/adr/0005](doc/adr/0005-portal-mode-writes-follow-the-portal-form.md)). A link set a write
  sends replaces the rows the portal **shows** the user and keeps the rows it hides from them, as the
  portal's own form does (it submits a delta); a person or device the portal does not show still cannot be
  linked, and the answer says what became of the rest (`links_kept`).
- `core_current_user` and `itop://core/current-user`, with the user's organisation and portal;
  the `core_my_open_tickets` prompt and its tool twin, answered from the portal's ticket lists; and the server
  instructions (`core_instructions`, `itop://core/instructions`), rewritten for portal mode.
- `core_object_history`, the console's own tool, when the portal shows history: a brick granted
  to the user reaches `CMDBChangeOp` and a read scope covers it, and describe says `history:
  true`. Everything it checks on the console still applies, and the portal narrows it further:
  the object must be one the portal shows the user, the rows those the change log's scope
  holds, and the attributes those the object's view form shows. The portal's lists and reads
  refuse the change log, which would skip those checks, and nothing in portal mode writes it.

- `core_my_activity`, **the one exception** to "what the portal offers" ([ADR 0010](doc/adr/0010-portal-mode-serves-the-users-own-activity.md)):
  the portal has no screen for it, and it is served because it is an account's own trail, and not as a precedent. It
  lists what this account's assistant did, selected by the account's key; an object is named only if the portal shows it
  now (otherwise only counted), an attribute code only if the portal's view form shows it, and nothing of the instance's
  setup is told. Every portal user with MCP access has it; `mcp_disabled_tools` withdraws it.

What the portal offers that is not served here — deleting an
attachment, and anything a portal extension adds through its own bricks or routes — stays in the
portal. `mcp_disabled_tools`, `mcp_enabled_toolsets` (the class tools are in `datamodel`, history in
`history`, the others in `objects`) and the token's grade narrow it as they narrow anything else:
an `MCP-read` token is served the reads only. **Portal mode needs iTop 3.2.2 or later**, the first
release where the portal's form merge can be called on its own; on an earlier one, and
on a portal whose configuration cannot be read, nothing is served and `log/error.log` says why.

**2. A credential iTop accepts.** Authentication is delegated to iTop's login stack
(`LoginWebPage::DoLogin()`), so any login mode iTop can perform **non-interactively** works
here, subject to your `allowed_login_types`:

- **A Personal or User token** (recommended). Create one under My Account → Personal Tokens,
  tick an **MCP** scope, and give it to the client. This extension adds those scopes to iTop's
  token classes, so a token minted for REST/JSON or for Export cannot be replayed against the
  MCP endpoint, and vice versa — and so that one credential can be weaker than its owner
  (see [Grading a token](#grading-a-token)).
- **Basic authentication**, exactly as for iTop's REST/JSON API. Scopes are a property of token
  objects, so none applies here — the profile gate and iTop's permissions are what protect the
  endpoint.
- **`external` mode**, where a reverse proxy authenticates the caller and passes `REMOTE_USER`.
  This is one place OAuth/OIDC can live: terminate it in the web server (`mod_auth_openidc`,
  `oauth2-proxy`) and let iTop consume the result. The other is the optional
  altioo-oauth-server, which makes iTop the authorization server and issues personal tokens, so
  its callers arrive by the first route above. The extension carries no OAuth code of its own,
  and needs none.

Browser-redirect modes (CAS, `combodo-hybridauth`) cannot serve this endpoint — a headless MCP
client has no way to follow a redirect to an identity provider — and neither can a session
cookie: a request that brings no credential of its own is refused `401` before the session is
even looked at, and one that brings a credential has its session reset before the login runs.
Either way the cookie decides nothing — and the endpoint sets none: the session iTop's login
opens is destroyed before the answer is sent, so no `Set-Cookie` goes out and no session file
stays behind, a CORS preflight included. The one answer that is not the module's is iTop's own to a
valid token of a *disabled* user, which iTop's login ends itself (see *Troubleshooting*).

**3. The instance's capability grading.** `mcp_capabilities` — with `mcp_read_only` as its
shorthand — is an instance-wide floor on what anyone may do, and `mcp_enabled_toolsets` limits
which toolsets are served at all. This gate applies whatever credential is used, so it holds
even for an Administrator on Basic authentication, where no token scope exists to narrow
anything. See [Start read-only](#start-read-only).

**4. iTop's own permissions.** Every operation goes through `UserRights` — class rights,
object-level rights, per-attribute read and write rights, and stimulus rights. Sensitive
attributes (those whose type implements `iAttributeNoGroupBy`) are masked in output.

**What an account is served follows what it can use.** In console mode a tool that writes an
object is served only when at least one class would let the account past the rights that tool
asks of a class: create, modify, delete, the bulk right (for the bulk tools), a transition iTop
lets it apply (for `core_object_apply_stimulus`), or what attaching a file needs. Every profile the
account holds counts together, as in iTop. An account whose profiles grant no write at all (iTop
3.3's *Configuration ReadOnly*, *Ticket ReadOnly* and *Service Catalog ReadOnly*) is served none of
them, and its instructions say why; one that may write but apply no transition (*Configuration
Manager*, *Document author*, *Service Manager* on a stock iTop) is not served
`core_object_apply_stimulus`. Nothing here names a profile, a class or a transition: it asks iTop,
so an instance with other profiles or no lifecycle at all is judged by its own grants.
`core_set_obsolete_data`, your own preference, is always served. **The list is built when the
client connects**, so a change to an account's profiles reaches a session only when it
reconnects. Each tool still asks iTop on every call, so this only withholds what no class could
pass; portal mode is not narrowed by it (the portal's own rules decide there), and a database in
read-only mode withholds nothing (the tools say so on each call).
[ADR 0028](doc/adr/0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md)

On top of those four, `mcp_disabled_tools` lets you turn individual tools, prompts and
resources off outright, by name or by class, whichever extension registered them.

**Attachments in console mode ask about the object they are on.** As in the console, where a file
is added and removed in that object's edit form ([ADR 0026](doc/adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md)):

- **Removing** one with `core_object_delete` asks the right to change the object it belongs to,
  **not the delete right on `Attachment`**, which is not asked: whoever may edit the object may
  remove its files, unless the object is read-only in its state (a closed ticket), an
  administrator included. Withholding that delete right therefore does not stop it; take away the
  edit right on the object, or withdraw the tool. `core_object_bulk_delete` asks the same of each
  file's object, and also still asks the delete and bulk delete rights on `Attachment`.
- **Adding** one with `core_object_attach` asks to change the object *and* to create an `Attachment`,
  and is refused where the object's files are read-only in its state (a closed ticket), an
  administrator included.
- **A stored one is never edited.** `core_object_create`, `core_object_update`, both bulk tools that
  create or update, and `core_object_attach` given an attachment as its object refuse the class.
  To replace a file, remove it and add one.

Portal mode has its own rule, above: read and add, never delete.

**An agent that writes on its own gets its own account.** When a person uses an assistant, the
change carries their name, as for anything else they write. An agent that writes with no person
reviewing its text — a scheduled triage, an auto-responder — must run under an iTop account of its
own whose name says it is automated, such as *Service desk assistant (automated)*: that is the
name the counterpart sees on its case-log entries and the history shows, and its profiles, tokens
and write cap are its own. Give an application token (`UserToken`) to such an account, never to a
person's. The endpoint cannot check this for you — nothing in a request says whether a person read
the text first — so it is yours to keep. Every write is also on its audit row, with the tool, the
client and the change it made. [ADR 0021](doc/adr/0021-an-autonomous-agent-writes-under-its-own-account.md)

### Grading a token

Everything above answers "who is calling". iTop hangs permissions off the user, so the usual
way to give an assistant less than its owner has is a second user account with its own
profiles, kept in step by hand. The scopes on a token are the shorter route: one person, two
credentials of different strength.

| Scope | Effect |
|---|---|
| `MCP` | Everything the user can do |
| `MCP-read` | Only tools that declare `readOnlyHint` |
| `MCP-write` | Read, create and modify — **not** delete |
| `MCP-delete` | Tools that declare `destructiveHint` |
| `MCP-toolset-<name>` | Restricts the connection to one toolset, e.g. `MCP-toolset-objects`. It is not a grade: on its own it serves **every** tool of that toolset at every grade, the write and delete tools of `objects` included — add `MCP-read` to make the toolset read-only. The base extension ships `datamodel`, `objects`, `relations`, `documents`, `history` and `server` |
| `MCP-advisory` | **Every write tool it can reach rehearses.** `simulate` is forced true whatever the caller passes — propose changes, commit nothing. This module's own write tools are served and rehearse; **a tool pack's write tools are not served at all** (absent from `tools/list`, answered as an unknown tool when called by name), since only the pack's author could make them rehearse and the server cannot check it ([ADR 0022](doc/adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md)). A pack's read-only tools are still served |

`MCP-advisory` is a modifier rather than a grade, and it is the trust tier between "may read" and
"may write": pair it with `MCP-write` and the integration can compute and show exactly what it
would change, without being able to change anything. It belongs to the credential rather than to
the call, because a caller that can choose is not restricted; it survives `MCP`, so a token asking
for everything as a rehearsal gets that; and combining it with anything only ever adds it.

A write that rehearsed only because of it says so: the answer carries `forced_by_credential: true`
and a plain `forced_reason` for the user, `core_current_user` reports `access.advisory: true`, and
the call's audit row records `simulate = yes` — what ran, not what the caller sent.

Scopes are **enforced, not labelled**: a tool the resulting policy does not allow is never
registered on that connection, so it is not merely absent from `tools/list` but absent from the
session. A token whose scopes cannot be read falls back to read-only rather than to everything.

They combine, and the grades are a union: `MCP-write` is read *and* write, because granting
write without read describes nothing anyone means by it. `MCP-read` together with
`MCP-toolset-objects` is read access to the object tools and nothing else (the grade comes from `MCP-read`; `MCP-toolset-objects` alone is not read access). A token scoped
this way can only ever be *narrower* than the instance configuration and narrower than the
user's own profiles — it never widens either.

A tool is graded by the annotations it already declares: `readOnlyHint` is read,
`destructiveHint` is delete, anything else is write. **A tool that declares no annotations at
all is graded `delete`**, so it is withheld from any token scoped `MCP-read` or `MCP-write`.
That is deliberate — the
alternative is a pack update quietly handing a read-only credential something that writes —
but it means a pack that skips `getAnnotations()` will appear to be missing tools. See
[doc/extending.md](doc/extending.md).

The same grading applies instance-wide through `mcp_capabilities`, and `mcp_read_only` is
shorthand for `array('read')`.

## Endpoint

```
https://<your-itop>/env-production/altioo-mcp/index.php
```

Point your MCP client at that URL and authenticate with the token above. Copy-paste
configuration for Claude Code, Claude Desktop, VS Code and Cursor, and what to check when it
does not connect, are in [doc/clients.md](doc/clients.md).

```json
{
  "mcpServers": {
    "itop": {
      "type": "http",
      "url": "https://<your-itop>/env-production/altioo-mcp/index.php",
      "headers": { "Authorization": "Bearer <your-itop-token>" }
    }
  }
}
```

`Auth-Token: <your-itop-token>` works too, and is the header iTop's own `authent-token` module
reads natively. Those two headers are the only places a token is read from: `authent-token` also
accepts an `auth_token` URL or form parameter, and this endpoint refuses a request carrying one —
a URL is what access logs and proxies record. Prefer `Auth-Token` if `Authorization` never reaches PHP in your deployment: under
FastCGI, Apache drops that header unless `CGIPassAuth On` (or an equivalent
`SetEnvIf Authorization` rewrite) is in effect.

Scope that directive to this one file rather than turning it on for the whole server. It
makes PHP see `Authorization` on every request it covers, and the rest of iTop has no use
for that header — a narrower blast radius costs one block:

```apache
<Directory /path/to/itop/env-production/altioo-mcp>
    <Files "index.php">
        CGIPassAuth On
    </Files>
</Directory>
```

The setup compiles the module into `env-<env>/altioo-mcp/`, and that is the copy the URL above
serves. The environment root carries an `.htaccess` written by the compiler whose `FilesMatch`
**does** include PHP, granted for the whole subtree — so the module's own `.htaccess` and
`web.config`, copied in beside it, are the only thing denying everything under it and granting
back `index.php` alone. Confirm they arrived: without them the compiled tree serves its own
`src/` and `vendor/`. The copy that stays under `extensions/altioo-mcp/` is covered separately
by iTop's `extensions/.htaccess`, which denies that subtree except a short list of static file
types, PHP not among them.

If your web server ignores per-directory configuration (`AllowOverride None`, or nginx, which
has no `.htaccess` at all), **neither deny applies to you** and both have to be expressed in the
server configuration instead — the compiled tree is public until you do.

MCP clients that offer only a "Connect" button, with no field for a credential, expect the
server to advertise OAuth discovery (RFC 9728). This extension implements no OAuth, by design
— put an OAuth-terminating proxy in front of it. What it does do is advertise the proxy: an
unauthenticated call is answered `401` with a `WWW-Authenticate: Bearer` challenge, carrying
`resource_metadata="…"` when you set `mcp_protected_resource_metadata` to the URL of the
document your proxy serves. That is the pointer such a client follows, and the proxy cannot
add it to a `401` it never sees. When the call presented a token and it was refused, the
challenge also carries `error="invalid_token"` (RFC 6750), which tells an OAuth client to
refresh or connect again; a call that presented nothing gets no error code.

**Or install [altioo-oauth-server](https://github.com/AltiooBV/altioo-oauth-server)**, which makes
iTop its own OAuth 2.1 server and issues ordinary personal tokens. It is an optional dependency
([doc/adr/0003](doc/adr/0003-optional-dependency-on-altioo-oauth-server.md)): installed beside this
extension, it is set up first, and with `mcp_protected_resource_metadata` left empty the `401`
points at the document it serves for this endpoint, so nothing has to be typed. Without it,
nothing changes; a value in the setting always wins.

With portals named in the URL, configure one of its resources per portal, its `url` carrying
`portal_id` exactly as clients call it, and a `label` naming the portal (see that module's
`resources` setting). The `401` then points at the resource of the URL called, the consent page
names the portal, and a token granted for one portal's URL is refused at another's
([doc/adr/0007](doc/adr/0007-the-connection-names-its-portal.md)). A token an administrator
minted by hand has no such URL, and is held by the rules above only.

> **If you put an OIDC proxy in front of iTop, it must not forward the upstream token as the
> iTop credential.** The proxy authenticates the caller and then presents iTop with an
> identity it controls — `REMOTE_USER` in `external` mode, or an iTop token the proxy holds
> for that user. Passing the access token it received straight through is the
> *token-passthrough* anti-pattern, which the MCP specification forbids with a MUST NOT: the
> token was issued for the proxy as its audience, iTop cannot validate that it was meant for
> this resource, and a token stolen from any other service the caller uses becomes a working
> iTop credential. Terminate the token at the proxy; map identity, not credentials.

## Configuration

All settings live in the `'altioo-mcp'` entry of the top-level `$MyModuleSettings` array in
`conf/<env>/config-itop.php`, where the setup wrote them. **Not in `$MySettings`:** iTop reads
module settings from `$MyModuleSettings` alone, and drops any `$MySettings` key it does not know
without a word — so a block nested there changes nothing, and nothing says so. A kill switch
written in the wrong array looks exactly like a kill switch that does not work.

```php
$MyModuleSettings = array(
    // ... the entries other modules already have here stay as they are ...
    'altioo-mcp' => array(
        'secure_mcp_services' => true,
        'mcp_allowed_profiles' => array('Administrator', 'Altioo MCP Services User'),
        'mcp_allowed_hosts' => array(),
        'mcp_allowed_origins' => array(),
        'mcp_disabled_tools' => array(),
        'mcp_portals' => array('*'),
        'mcp_portal_extensions' => array(),
        'mcp_portal_token_max_days' => 90,
        'mcp_token_max_days' => 0,
        'mcp_enabled_toolsets' => array(),
        'mcp_capabilities' => array(),
        'mcp_read_only' => false,
        'mcp_allow_access_administration' => false,
        'mcp_allow_privilege_escalation' => false,
        'mcp_privilege_escalation_classes' => array(),
        'mcp_excluded_classes' => array(),
        'mcp_excluded_attributes' => array(),
        'mcp_exclusion_exempt_profiles' => array(),
        'mcp_max_document_bytes' => 5242880,
        'mcp_pagination_limit' => 200,
        'mcp_max_mentions' => 5,
        'mcp_refuse_formula_values' => true,
        'mcp_protected_resource_metadata' => '',
        'mcp_source_url' => '',
        'mcp_audit_retention_days' => 0,
        'mcp_max_writes_per_hour' => 0,
        'mcp_max_objects_checked' => 5000,
        'log_mcp_service' => true,
        'log_mcp_method' => array('initialize', 'tools/call', 'resources/read', 'prompts/get', 'exceptions'),
        'log_mcp_level' => 'info',
    ),
);
```

The `true`/`false` settings take a PHP boolean. Any other value — `'true'`, `1`, `'false'`, `0` —
is reported in `log/error.log` on every request and read as whichever answer refuses more: the
profile check on, the instance read-only, the audit written, formula values refused, and the two
`mcp_allow_*` switches off. `mcp_capabilities` and `mcp_enabled_toolsets` take an array; any other
value is reported the same way and serves nothing until it is corrected.

| Setting | Default | Effect |
|---|---|---|
| `secure_mcp_services` | `true` | When true, callers must hold one of `mcp_allowed_profiles`. Setting it to `false` opens the endpoint to every authenticated user |
| `mcp_allowed_profiles` | `Administrator`, `Altioo MCP Services User` | Profiles allowed through the endpoint |
| `mcp_allowed_hosts` | *(derived)* | Hostnames this endpoint answers to, checked against `Origin` — or against `Host` when there is no `Origin` — before anything else happens, and against `Host` again inside the MCP SDK. Leave it empty and it is derived from `app_root_url` plus the localhost variants and the hosts of `mcp_allowed_origins`, which is right for a normal install. Set it when iTop is reached under a name `app_root_url` does not carry. `array('*')` turns the check off, which is what a reverse proxy that validates `Host` itself wants — and is what an `app_root_url` written with iTop's `$SERVER_NAME$` placeholder gets, since there is then no name to check against |
| `mcp_allowed_origins` | *(empty)* | Browser origins allowed to read MCP responses. Empty sends no `Access-Control-Allow-Origin` header at all, which is what a token-authenticated endpoint called from a backend wants. Add entries only for browser-based clients you control, and never use `*`. A listed origin gets the header on every response and on the `OPTIONS` preflight, which is answered before authentication because a preflight carries no credential. The MCP SDK also refuses, with `403`, a request whose `Origin` is neither listed here nor the endpoint's own — so a desktop client that sends one has to be listed too, and so does the endpoint's own `https://` origin behind a proxy that terminates TLS without setting `HTTPS` for PHP |
| `mcp_disabled_tools` | *(empty)* | Kill switch. List qualified tool or prompt names, resource URIs, or **class names** — e.g. `array('core_object_delete', 'itop://core/current-user', 'Acme\\Tools\\TicketAddLogEntry')`. Anything listed is neither advertised nor callable, whichever extension registered it. The class form is what resolves a name clash between two packs, where the name no longer tells them apart. **It withdraws exactly the entries listed, not the job they do:** `core_object_delete` leaves `core_object_bulk_delete` callable, and the same holds for `core_object_create` and `core_object_update` beside their bulk siblings. `log/error.log` names the sibling left on, at every request, until it is listed too. To stop a kind of operation rather than one tool, use `mcp_capabilities` — it grades every tool by what it declares, a pack's included |
| `mcp_portals` | `array('*')` | Portals whose portal-only users are served in portal mode: `'*'` is every portal, so a user's profiles decide; a list of ids serves only those; empty turns portal mode off and they are refused. Any other value than an array is reported and read as empty. See [Granting access](#granting-access) for who is let in — and for what: **what their portal offers, read and written as the portal does**. Needs iTop 3.2.2 or later |
| `mcp_portal_extensions` | *(empty)* | Elements of a tool pack that portal mode may serve, by identifier or **class name**, as `mcp_disabled_tools` takes them — e.g. `array('Acme\\Tickets\\Tools\\TicketAddLogEntry')`. **Prefer the class name:** an identifier admits an element of any kind holding it, and never one that took it with `overrides()`, which only its class name admits. Empty serves none: portal mode serves only this extension's own tools. **Your consent, element by element:** a pack element is served to portal users only if it is listed here *and* declares that it answers by the portal's rules (`PortalAware`); every other filter still applies. List only an element you have read: iTop's `Portal user` profile reads every class, so one that checks `UserRights` alone would show a portal user the whole CMDB. Any other value than an array serves no pack element and is reported; the endpoint keeps running. See [ADR 0017](doc/adr/0017-a-pack-element-may-serve-the-portal-when-the-operator-lists-it.md) |
| `mcp_portal_token_max_days` | `90` | Portal mode accepts a token only if it expires within this many days from now; one that never expires is refused, since a portal user may have minted it themselves. `0` lifts the bound. Any other value than a non-negative integer is reported and read as 90 |
| `mcp_token_max_days` | `0` | The same bound for a token used in **console** mode (`mcp_portal_token_max_days` governs portal mode); `0` is no bound, so nothing changes on upgrade. Above 0, a request logged in with a token that never expires, or expires later than this many days from now, is refused. An application token (`UserToken`) has no expiry date in iTop, so it is refused too: keep this at `0`, or use a personal token, if an integration needs one. A value that is not a non-negative integer **refuses every request logged in with a token** (a session or Basic login is served) and `log/error.log` says why. [ADR 0020](doc/adr/0020-an-operator-can-bound-how-long-a-console-token-lives.md) |
| `mcp_enabled_toolsets` | *(empty)* | Toolsets this instance serves — the base extension ships `datamodel`, `objects`, `relations`, `documents`, `history` and `server`, and a pack declares its own. An element that declares no toolset falls back to its namespace, which names who wrote it rather than what it does. Empty means all of them. The positive counterpart to `mcp_disabled_tools`: naming what may stay is what you want for a pack whose next release you have not read, since a tool added by an update is then off until you say otherwise |
| `mcp_capabilities` | *(empty)* | What anyone may do: any of `read`, `write`, `delete`. A tool falls into one by its annotations, so a pack is graded by describing its tools rather than by being listed here. Empty means all three |
| `mcp_read_only` | `false` | Shorthand for `mcp_capabilities => array('read')`. Narrows rather than overrides, so setting both cannot come out wider than either |
| `mcp_allow_access_administration` | `false` | Whether the classes that decide what a caller may do — `PersonalToken`, `UserToken`, `User`, iTop's `URP_*` — may be written here at all. Off, every write tool refuses them whatever the caller's iTop rights say, because a caller able to write them can widen the credential it was handed. On, the caller may administer *other* people's access — onboard a user, retire somebody's token — and still never its own: not the token it authenticated with, not another token of its own, not its own account or profile links. That self-guard is unconditional and this setting does not reach it. Reads are unaffected either way. This setting has nothing to say about iTop's synchronisation classes, which are graded on where the definition points and on your own rights over that class — see [SECURITY.md](SECURITY.md) |
| `mcp_allow_privilege_escalation` | `false` | **An escalation switch, not a feature switch.** It governs `Trigger`, `Action` (so `ActionEmail`, whose recipients are OQL queries), the links between them, `AsyncTask` (so `AsyncSendEmail`, the mail queue the cron drains), the `RemoteApplicationConnection` a webhook calls through, the `Oauth2Client`/`OAuthClient` tokens the instance authenticates outward with, any `AttributePassword` or `AttributeEncryptedString` value on any other class (a mail-to-ticket mailbox's password, say — the attribute only, the rest of the object stays writable), and iTop's `AuditRule`/`AuditCategory`/`AuditDomain` checks. Those are refused because no tool here sends mail, calls a URL, invokes a static method by name or authenticates outward as this instance — so "could the caller have done this itself" answers **no for every caller, administrator included**, and there is no profile that makes it yes. Turning it on is an operator consenting to the endpoint granting more than the credential it was called with. It is *not* needed to let an assistant do ordinary automation work: a caller that can already write a class directly may arrange the same writes through a synchronisation source (`SynchroDataSource`) without this setting, graded on its own rights. Nor does turning it on reach the other side of that rule: a source pointed at the classes `mcp_allow_access_administration` names is refused whatever either setting says ([SECURITY.md](SECURITY.md#the-rule-the-write-barriers-reduce-to)). Reads are unaffected either way. See [SECURITY.md](SECURITY.md) before turning it on |
| `mcp_privilege_escalation_classes` | *(empty)* | Classes **you** add to what `mcp_allow_privilege_escalation` governs, matched with their subclasses — e.g. `array('MassUpdateJob')`. The built-in list names what iTop ships; it cannot know an extension that stores work something else carries out later — a scheduled mass update, a script runner — whose rows the endpoint would otherwise write as ordinary data while the job they stage runs outside it with nobody's rights checked. List those here, and writing them (create, update, delete) is refused unless `mcp_allow_privilege_escalation` is on, whatever the caller's profile says; `core_class_schema` reports it. It only adds: nothing listed here opens a class the built-in rules refuse. A value that is not a list of class names is logged and read as **every** class, and a name the datamodel does not have is named in `log/error.log` at every request, since it refuses nothing. Reads are unaffected |
| `mcp_excluded_classes` | *(empty)* | Classes this channel never serves, with their subclasses — e.g. `array('Person')`. For **everyone**, in both modes, Administrator and Basic authentication included: no profile or token scope lifts it. An excluded class is **absent**, not "excluded": every tool answers as it would for a class the datamodel does not have, and it is missing from listings, schemas, searches, counts, relations, history, documents and writes. What points at it goes with it, including the keys whose accepted values it decides, which cannot be set here ([ADR 0012, Amendment 6](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)): a field resolving to one of its attributes, a key or link set whose target it is **or whose target is a parent of it** (`Person` excluded takes `contacts_list` off every ticket, for Teams too, and the contact fields of the link rows, since a `Contact` key holds a `Person`), the friendly name of a class that is made of one of those, the files filed under its objects, and what is reachable only through it in a relation. **A link class that points at it is not excluded with it**: its rows stay, with their ids and their other fields (the key to the excluded class is gone, so no name comes with it), so `core_object_count` of `lnkPersonToTeam` by `person_id` still says how many teams each person belongs to when `Team` is excluded. To hide who belongs to a class, exclude the link classes that point at it too ([ADR 0012, Amendment 3](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)). **This narrows the channel, not the account**: the same account reads the same data in the console, and what already reached a model is not recalled ([ADR 0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)) |
| `mcp_excluded_attributes` | *(empty)* | Attributes this channel never serves, per class and inherited by its subclasses — e.g. `array('Person' => array('phone', 'mobile_phone'))`. Absent in the same sense: not in a read, a field list, a filter, a sort, a group, a count, an OQL query (which is refused in the checker's own words for an unknown field), a history entry, a schema, a write's `changes` or `after`, or a full-text search. A mandatory attribute excluded (one iTop requires, or one the lifecycle's first state makes mandatory) makes creating that class impossible here, and the refusal says these settings are why (it names both); so does a state change into a state that makes one mandatory ([ADR 0004, Amendment 2](doc/adr/0004-writes-follow-the-console-form.md)). **A key whose accepted values follow something excluded** (the query that lists them reads an excluded class or attribute: with `Team` excluded, the agent of a ticket, a change, a problem or a work order, and the supervisor and manager of an ITIL change) **cannot be set here, whatever the value**, in one sentence that names the key and these two settings; as a mandatory one it makes creating the class or the state change impossible, and the portal does not offer the change ([ADR 0012, Amendment 6](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)). **A value that cannot be honoured makes the endpoint serve nothing to anyone**, and `log/error.log` says why: not a list, a name the datamodel does not have, an attribute that is not on its class, or one that is part of its class's friendly name (the friendly name would still serve its value) — a typo must not leave a field flowing. A key or link set that points at a class that has an excluded subclass is excluded as the attribute is, for every row. An attribute listed on a class is excluded on its parents too: listing `Incident`'s `priority` takes it off the portal's lists on `Ticket`, for user requests as well ([ADR 0012, Amendment 5](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)). A class that has an excluded subclass cannot appear in a join or sub-query of OQL, since the rows of the subclass cannot be told apart there |
| `mcp_exclusion_exempt_profiles` | *(empty)* | Profiles whose holders are served what the two settings above exclude ([ADR 0013](doc/adr/0013-an-exempt-profile-is-served-what-is-excluded.md)) — e.g. `array('MCP Exempt')`. **A whole exemption**: no per-class or per-attribute lifting. Decided **by the account** and nothing else: never by a token's scope (a portal user can mint personal tokens with any scope), never by the name a client declares, never by an OAuth client — none of which you control — and **never in portal mode**, even for an account holding the profile. **The way to give one client the exemption is a dedicated service account that holds the profile**, with a token of the narrowest grade it needs: the account is then what you can revoke, list and audit. **Fail closed**: a value that is not a list, or a profile name this instance does not have, stops the endpoint for everyone like a malformed exclusion, and `log/error.log` says why — a typo must never exempt anybody. Every exempt call is marked on its audit row (*Exempt* = Yes), so you can list them all |
| `mcp_max_document_bytes` | `5242880` | Largest document served or accepted, in bytes. 5 MB of file is about 6.7 MB of JSON once base64-encoded, which is most of a context window spent on one document. PHP's `upload_max_filesize` and `post_max_size` still apply on the way in. **Over HTTP an upload stops near 3 MB, whatever this is set to:** the file travels base64-encoded (a third larger) inside a JSON-RPC request, and the MCP SDK's HTTP transport refuses a request body over 4 MiB with a 413 (`StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES`, `vendor/mcp/sdk`), a limit this module does not pass a value for and an operator cannot configure. Reading is not affected, so a larger document can be served than uploaded |
| `mcp_max_mentions` | `5` | Distinct objects one call may @mention in the case-log entries it writes. A mention is markup iTop turns into a notification, and here the caller types that markup directly, where the console offers it one autocomplete pick at a time. Mentions are also held to the classes in iTop's `mentions.allowed_classes` and to objects the caller can see; a value breaking any of the three is refused, and says which. `0` turns mentions off for this endpoint |
| `mcp_refuse_formula_values` | `true` | Refuse a text value that starts — after any leading spaces — with `=`, `+`, `-`, `@`, a tab or a carriage return — what a spreadsheet runs as a formula (CSV injection) once the data is exported by iTop, returned by REST, or turned into a CSV by an assistant. A value that is only a sign, or a sign followed by digits, spaces and `( ) . / -`, passes, so phone numbers, negative numbers and dates are unaffected. Case logs and secret attributes are not checked. Values that reach iTop some other way are not checked either — see [SECURITY.md](SECURITY.md#hardening-the-deployment) for finding them. Anything but an explicit `false` keeps it on |
| `mcp_pagination_limit` | `200` | Elements per `tools/list` page. This module sets it on every request, so the SDK's own default of 50 never applies. What is past the limit is paged behind a cursor, which a client that ignores `nextCursor` never asks for — those elements then exist, are callable, and are advertised to nobody |
| `mcp_protected_resource_metadata` | *(empty)* | URL of the RFC 9728 document your OAuth proxy serves. Advertised in the `WWW-Authenticate` header of a `401`, which is what a Connect-button client follows. Left empty with altioo-oauth-server installed, that module's document for this endpoint is advertised instead |
| `mcp_source_url` | *(empty)* | Where the `core/version` resource tells a caller to obtain the corresponding source. Empty means upstream, which is correct unless you modified this module — see [License](#license) |
| `log_mcp_service` | `true` | Write an `AltiooEventMCPService` audit entry per call |
| `mcp_audit_retention_days` | `0` | Days an audit row is kept before an hourly background process deletes it, oldest first. `0` keeps everything, as before. **iTop has no retention of its own for its event log**, so without this the table only grows. A value that is not a non-negative integer reads as `0` and is logged to `log/error.log`. The process also brings the rows of an anonymised person in step with iTop's history (see [Data flow and privacy](#data-flow-and-privacy)) whether this is on or not; it needs iTop's cron to be running |
| `mcp_max_writes_per_hour` | `0` | The most objects one credential may create, change, delete, move through a stimulus or attach to in a rolling hour; `0` is no cap, so nothing changes on upgrade. A credential is a personal token (an `altioo-oauth-server` grant is one), an application token, or, for a console session or Basic, the user's own calls. A bulk call counts its objects and is refused whole before it starts; a dry run never counts. It counts from the audit rows (`written_objects`: the objects iTop recorded the call changing, and those the tool wrote of which iTop keeps no history), so it needs `log_mcp_service` on, `tools/call` in `log_mcp_method` and `log_mcp_level` below `error`: **when it cannot count, or the value is not a non-negative integer, every write is refused** (reads are served) and `log/error.log` says why. The refusal names the cap and when room frees up, never another credential's count. Calls at the very same moment can overshoot it, so it complements rate limiting at the web server ([SECURITY.md](SECURITY.md#hardening-the-deployment)); it does not replace it. [ADR 0019](doc/adr/0019-an-operator-can-cap-committed-writes-per-credential.md) |
| `mcp_max_objects_checked` | `5000` | The most objects one call checks one by one against their own form, on a class whose PHP decides which fields it hides ([ADR 0004, Amendment 3](doc/adr/0004-writes-follow-the-console-form.md)): a filter, a sort, a group or a find by name on such a class. Above it the call is refused and asks for a narrower filter. Each object checked is a fetch and a call into that class's code, so raise it where the server and database can take it; a value that is not a positive integer is logged and read as `5000`. On stock iTop this is `Person` (so a search on `Contact` too), the user accounts, the OAuth clients and a few administration classes; tickets and CIs are not checked this way unless an extension adds such code |
| `log_mcp_method` | see above | Which MCP methods are audited. `initialize` is the record that a client connected, and is written whatever `log_mcp_level` says, because a successful connection is the one success worth a row. A client on `2026-07-28` sends no `initialize`, so it has no connection row at all — its first audited row is whatever it called first. A refused JSON-RPC batch is the exception to the list: it is always written, as a row of method `batch`, whatever this setting names |
| `log_mcp_level` | `info` | `info` records every audited call, which is what makes "every call is audited" true of an instance nobody configured; `error` narrows the trail to failures and connections, for an instance where the volume is not worth it; `debug` additionally records the raw request parameters and, for a call a tool refused, the tool's own text (*Refusal text*), and is a troubleshooting setting, not a standing one |

### Start read-only

The recommended opening position is an instance that cannot write and
tokens that cannot either:

```php
'mcp_capabilities' => array('read'),
```

with clients issued `MCP-read` tokens. Widen one grade at a time, and only once you have
watched the audit trail for what the assistant actually does. `mcp_capabilities` is the
instance-wide floor and the token scope narrows further within it, so the two together let
one credential be weaker than the instance without a second user account.

### Settings outside this module that matter here

One of them, in the main body of `config-itop.php` rather than in the `altioo-mcp`
block, and worth setting before the first client connects.

**Disable the configuration editor.** The console's built-in editor executes the PHP you
save into it — that is what it is for, and it is documented behaviour. It is also a code
execution path that an Administrator-scoped credential reaches, which changes what a
successful prompt injection is worth: the difference between a wrongly closed ticket and
arbitrary PHP on the server.

```php
'itop-config' => array(
    'config_editor' => 'disabled',
),
```

Treat this as mandatory wherever the MCP endpoint is enabled. Edit the file directly when
you need to change configuration; the editor buys nothing an SSH session does not. The
other half of the opening position — an instance that cannot write — is
[`mcp_capabilities`](#start-read-only), which is a module setting and belongs in the
`altioo-mcp` block above.

### Audit trail

Calls are recorded as **MCP Service Call** (`AltiooEventMCPService`) objects, visible in the
console under **Administration → Altioo MCP service calls** (administrators only). Each entry holds the
MCP method, the tool or resource invoked, the outcome, and the calling user.

**Administration → Altioo MCP activity** is a dashboard over the last seven days of that list: calls by
outcome, writes by tool and by day (dry runs excluded), portal users refused at login, calls by
client and by portal, and the response bytes sent per tool (top ten). It is iTop's own dashboard, so
an administrator **customises it with iTop's editor** (the ⋮ menu → *Create a custom version…*) and
**reverts** it from the same menu (*Delete custom version…*); the copy is stored per user. Read the
dashboard as what it is:

- **"By login as recorded"** is the `userinfo` of the row: the account's login string, which is
  personal where logins are email addresses, and which iTop's anonymisation follow-up rewrites
  (see [Data flow and privacy](#data-flow-and-privacy)). It is not a person.
- **An "error" is a call that failed or that a tool refused.** A tool that refuses a call (an
  object you may not change, a class you may not read) answers it with `isError`, which the protocol
  sends as HTTP 200 and a JSON-RPC success, so a client reads it as an answer. The audit row says
  *Error* all the same, with the fixed message "The tool refused the call": the tool's own text is not
  copied, because it can quote what the caller sent or the value refused. A refused portal login is a
  `login` row of element `portal_admission`, and also leaves an `exceptions` row, so it counts twice in
  *Calls by outcome*.
- *Calls by client* is what the client declared, not verified. *By tool* looks at `tools/call` rows
  only: the name of an `initialize` row is the client.

The trail is **watched, not pushed**: there are no alerts. Someone has to open it, or query it.

Three more columns say who and what, beyond the login string:

- **Client** (`client`) is the name and version the caller declared for itself: `clientInfo` on
  an `initialize` request, or the `io.modelcontextprotocol/clientInfo` entry of `_meta` on any
  request of a client speaking protocol `2026-07-28`, which never sends `initialize`. It is on
  every row that declares one, not only the connecting one. **It is declared by the caller and
  checked by nobody**: it identifies a well-behaved client, it does not authenticate one. A client
  that sends neither leaves it empty on its other rows — the endpoint keeps no session to
  remember it from — and the `initialize` row still names it in *Tool / resource*, as before.
- **Exempt** (`exempt`) says that the account behind the call held a profile of `mcp_exclusion_exempt_profiles` and was served what
  the exclusions keep out: filter on it to list every exempt call. It is yes/no, names no person, and is not cleared by retention or
  anonymisation; rows written before the setting read *no*.
- **Objects read** (`read_objects`) says which objects a read returned, as class and id and
  nothing else: `UserRequest: 12, 15, 99 (+41 more); Person: 7`. It is the counterpart of
  *Objects changed* for the calls that write nothing, and it is what answers "was this person's
  ticket sent to the model?" afterwards. It never holds a value or a name, so the row still does
  not record what the objects contain; it lists up to 50 ids per class and counts the rest. It
  is written for the objects a search, a get, a related graph, a history, a document or a
  portal's attachment list returned — and not for `core_current_user`, which returns only the
  caller's own contact. **At `log_mcp_level => 'error'` successful rows are not written at all, so
  neither is this column**, and a call that returned nothing leaves it empty.
- **Objects aimed at** (`attempted_objects`) says what a **refused** write tool call was aimed at, as class and id and nothing else
  (`Person: 3, 5, 8`; the class alone for a create), read from the call's own arguments, since a refused write leaves no change and no
  *Objects changed*. The call's `comment` is on the row as *Change comment*, as one line, as for a write that went through. A class
  that is not one of the datamodel, or that `mcp_excluded_classes` excludes for the account, is not written by name. **A bulk tool
  that refuses rows is served, not refused**, so the column is filled from its report: it lists the class and ids of **the rows it
  refused**, and nothing of the rows it wrote (`Person: 4242424`). A bulk call that refused **every** row is an `error` row, and is
  written at `log_mcp_level => 'error'`; one that wrote some rows stays `success` and still lists the refused ones (at the `error` level
  that row is not written, as no success is). No value, name or refusal text is recorded, and `core_my_activity` shows them as `attempted`.
  Empty for a call that refused nothing, and before 2.2.0.
- **User** (`user_id`) is the account the call ran as, as a link: the real user under
  impersonation, as `CMDBChange` records it. `userinfo` stays, and stays the record: deleting the
  user is not blocked by these rows, and they survive it with `userinfo` intact and the link
  cleared. iTop clears it one row at a time inside the request that deletes the user, at about
  2 ms a row, so deleting an account with a very long history is slow. Rows from before this column hold no link, and neither does a refusal made
  before any account was known.

It also holds three numbers that turn the log into something you can act on. **Duration**
and **response size** are what separate a slow instance from a client filling its context
window: a tool answering in 40 ms with 800 KB and one answering in 12 s with 2 KB are
different problems, and the row now says which you have. **Log reference** carries the
identifier that an internal error also gives the caller, so the audit row and the entry in
`log/error.log` can be matched without reading either message.

> `log_mcp_level => 'debug'` stores the **raw JSON request parameters** and, for a call a tool
> refused, **what the tool said** (*Refusal text*), which can quote the value it refused. Both may
> contain data your users would not expect to find in an audit log. Use it for troubleshooting, not
> as a standing setting. At every other level a refused call's row says only "The tool refused the
> call". Both are cleared when the account's person is anonymised.
>
> Concretely, the parameters are the request as sent: the value of a password or encrypted-string
> field even when the tool then refused to write it, the whole base64 content of an attachment, and
> any personal data in the object. **Anyone who may read `AltiooEventMCPService` rows can read
> them** — in the console, and through this endpoint's own read tools, other accounts' rows
> included (`core_my_activity` leaves both fields out; the generic reads do not). If that is not
> acceptable while `debug` is on, keep both fields off this channel with
> `'mcp_excluded_attributes' => array('AltiooEventMCPService' => array('request_params', 'refusal_text'))`.

The two records answer two different questions and neither replaces the other. This one is
per *call*: it holds the reads, the failures and the calls that changed nothing, and it is
where you look when you are asking what this endpoint has been doing. The change log
described under [What it exposes](#what-it-exposes) is per *object*: it is what an auditor
opening a CI six months from now reads, and it is where "who changed this, through what, and
why" has to be, because that is the tab they open. `log_mcp_service => false` turns this one
off; attribution in the object's history is not configurable, and costs nothing — it is a
string on a record iTop was going to write anyway.

Neither record holds the writes a synchronisation source makes. Creating the source is a
write like any other, graded on the caller's rights and attributed to the caller in the
source's own history; the objects it then creates, updates and deletes are written later by
iTop's synchronisation engine, in its own run, and the change log credits that run. To find
who arranged such a write, open the data source's history rather than the object's —
[SECURITY.md](SECURITY.md#the-rule-the-write-barriers-reduce-to) calls this the attribution
cost of the rule, and it is not a rights one.

## Troubleshooting

Most of what follows is diagnosed from one file. When the endpoint answers something that does
not say why, the reason is in **`<itop>/log/error.log`**: the module writes there every refusal
whose reason is deliberately kept out of the response — a host that is not served, a caller
holding none of the allowed profiles, an account with no console — along with every unhandled
failure and every configuration complaint, because those responses are vague on purpose and the
log is not.

**The one refusal that file cannot explain is the credential itself.** `LoginWebPage::DoLogin()`
answers this module with a single code and no reason, so a token iTop found and then refused on
its scope is indistinguishable here from a password that was wrong — both are answered `Invalid
login`, and the module has nothing truer to write. The reason is recorded by `authent-token`
instead, under the **`TokenAuthLog`** channel and at `Error` level, so it is already there
without turning anything up. Grep for `TokenAuthLog` under `<itop>/log/`; case 3 below is the
line you are most likely to find.

The refusals that log nothing anywhere are the ones that already said everything in the
response: the 415 on a body that is not JSON, and the 401 on a request that brought no
credential. There is nothing a log could usefully add about a request that never named anyone.

**Turn the detail up.** `log_mcp_level` decides how much the *audit trail* keeps, not the error
log. At the default it already records every audited call, so the only step left while you are
looking is the one that stores what was actually sent:

```php
'altioo-mcp' => array(
    // 'info' (default) records every audited call. 'debug' additionally stores the raw JSON
    // parameters, and what a tool said when it refused a call, which is how you see what the
    // client actually sent and was told - and why it is a
    // setting to turn back down afterwards. 'error' narrows the trail to failures.
    'log_mcp_level' => 'debug',
),
```

Put it back to `'error'` afterwards. `'debug'` stores whatever the caller sent and whatever a
tool answered a refused call with, which can include data your users would not expect to find in
an audit log.

**Is the call arriving at all?** Look for an `AltiooEventMCPService` row with the method
`initialize`. That row is written whenever a client connects, at every log level — unless the
client speaks `2026-07-28`, which has no `initialize` to write a row for; for one of those,
look for the method it actually called instead. Then look for
one with the method `exceptions`: such a row means the request did arrive and was turned away,
and case 2 below is fixed with a module parameter.

**Exactly which requests leave a row** (with `log_mcp_service` on and the method in
`log_mcp_method`; `exceptions` is in the default list):

- Every refusal the endpoint itself answers before or at the login, under the method
  `exceptions`, with a user only where the login had got that far: the `403` on the host or the
  origin, the `415` on the media type, the `401` on a request that brought no credential (an empty
  or malformed `Authorization` header counts as none), the `401` on a token sent as a URL
  parameter, the `401` on a token that is not in a form iTop issues (a word, a placeholder a client never filled in), and the `401` on a credential iTop did not accept — an unknown, expired or revoked
  token, a wrong password, a token with no MCP scope — as well as a profile this instance does not
  let through.
- A refused JSON-RPC batch, as one row of method `batch`, whatever `log_mcp_method` says.
- Every call of a method in `log_mcp_method`, under that method's name.

These leave **no** row:

- a CORS preflight (`OPTIONS` with an `Origin`): it never reaches a login;
- a `GET`, `PUT` or `DELETE`, answered `405`, and a body that is not a JSON-RPC request or names no
  method (a syntax error, a body that is not a request): the row is made from a method, and there
  is none;
- a call of a method `log_mcp_method` does not list;
- **a valid token of a user who is disabled.** iTop's own login stops that request with the text
  `Bad user` (HTTP `200`, `text/html`, and iTop sets its session cookie) before this module can
  answer it, and the module does not repeat iTop's token lookup to refuse it first. The line is in
  `log/error.log` (`Bad user`, with the stack of the login), under the log's `IssueLog` channel.

No row at all is not yet proof that nothing arrived. `log_mcp_service => false` writes no rows
whatsoever, and a `log_mcp_method` list that does not name a method suppresses that method's
rows while requests keep arriving normally — check both before concluding the request never
reached the module, which is then a web server rule, a proxy, or a wrong URL.

### The three that account for most of it

**1. `401` on a credential you know is right, and no `initialize` row** (or, on `2026-07-28`,
no row for the method the client called)**.**

Under FastCGI, Apache drops the `Authorization` header before PHP sees it, so the module never
receives the bearer token and iTop answers as it would to an anonymous caller. Nothing is
misconfigured in iTop, and nothing in `log/error.log` says so, because as far as PHP is
concerned no credential was sent.

Confirm it by sending the same credential as `Auth-Token:` instead of `Authorization: Bearer` —
that header is not affected. If that works, the problem is the header, not the token.

Fix it with `CGIPassAuth On`, scoped to this one file — see [Endpoint](#endpoint) for the block.

**2. `403`, with a body that says only "This host or origin is not served by the MCP endpoint".**

The refusal is deliberately silent about *which* hostnames are configured; a caller probing for
them has no business being told. The reason is in `log/error.log`, and it names both the
`Origin` and the `Host` that were refused:

```
Refused an MCP request: neither its Origin (-) nor its Host (mcp.internal:8080) is in
'mcp_allowed_hosts'. Set that module parameter to the hostname this instance is served under.
```

This happens when iTop is reached under a name `app_root_url` does not carry — an internal
hostname, a container name, a second vhost. Set the parameter to the name the client actually
uses:

```php
'mcp_allowed_hosts' => array('itop.example.com', 'mcp.internal'),
```

Hostnames, no port. `array('*')` turns the check off, which is the right answer only when a
reverse proxy in front of iTop validates `Host` itself.

**3. `401` on a token that works everywhere else in iTop.**

A token needs a scope this module declares — `MCP`, or one of the `MCP-*` scopes — and a token
created for the REST API has none of them. iTop honours a token scope only when the module has
pushed a context tag of the same name, so a token scoped for something else does not partially
work here; it does not authenticate at all.

The response cannot tell you this. It says the token was not accepted, which is also what a
token that does not exist, has expired or was revoked gets. `TokenAuthLog` separates them:

```
authent-token: Scope not authorized code: 400
OnConnected: Scope not authorized
```

That pair means the token *was* found and matched, and was refused on its scope alone — so
nothing is wrong with its value, its expiry, or the account behind it, and there is no point
reissuing it. `authent-token` also carries a longer message naming both sides of the comparison
— *"Current context (…) does not match current Token allowed scopes: …"* — which lists the
context tags this endpoint actually pushed; raise the `TokenAuthLog` channel in
`config-itop.php` if it is not already showing.

Open the token in the console and confirm at least one `MCP*` scope is ticked. Scopes cannot be
added to an existing personal token in every iTop version — if the field is read-only, issue a
new one. See [Granting access](#granting-access) for which scope grants what.

### Less common, and what they look like

| Symptom | Cause |
|---|---|
| `401`, "This user has no access to the iTop console" | The account reaches only the end-user portal. `Altioo MCP Services User` does not grant a console, and neither `mcp_allowed_profiles` nor `secure_mcp_services` lifts the requirement — grant a profile that does, or let portal mode serve it: check `mcp_portals` serves its portal (the default `'*'` serves every one), which serves only what that portal offers. `log/error.log` names the account either way. See [Granting access](#granting-access) |
| `401`, "In portal mode a token must expire within … days" | A portal-only user presented a token that never expires, or expires later than `mcp_portal_token_max_days` from now. Set an expiry date on the token under User management → Personal tokens, or mint one that has it. `log/error.log` names the account |
| `401`, "A token must expire within … days" | `mcp_token_max_days` is above `0` and the token never expires, expires later than that from now, or is an application token (which has no expiry). Set an expiry date on a personal token, or set `mcp_token_max_days` to `0`. `log/error.log` names the user and the setting; if it says the setting is not a non-negative integer, every token is refused until it is corrected |
| `415`, "must carry Content-Type: application/json" | The client sent a POST as `text/plain` or a form encoding. That is refused on purpose — it is what forces a cross-origin caller through a preflight |
| A setting you changed has no effect, and nothing is logged | The `'altioo-mcp'` block is not in `$MyModuleSettings` — most often nested inside `$MySettings`, which iTop ignores for module settings without an error. See [Configuration](#configuration) |
| A tool you disabled is callable again after an upgrade | The `mcp_disabled_tools` entry no longer matches anything. The module says so in `log/error.log` at every request, naming the stale entries — a tool pack that renamed an element between its own versions is the usual cause |
| `mcp_enabled_toolsets` set, and almost no tools listed | A misspelt toolset name serves nothing rather than everything. The log names the entries that matched nothing, and lists the toolsets this instance actually has |
| A client lists only some of the tools, and always the same number of them | That client ignores `nextCursor`, so it never asks for the second page. The page size is `mcp_pagination_limit`, which this module sets on every request — it defaults to 200, so the SDK's own 50 is never what you are seeing. Raise it if the instance registers more elements than that, and check nobody lowered it |
| "The MCP request could not be completed. Server log reference: `a1b2c3…`" | An internal failure, answered generically on purpose. Grep `log/error.log` for that reference; the audit row carries it too, in **Log reference** |
| A stored file comes back as a different media type than declared | Deliberate, and settled when the file was attached rather than when it was read. `core_object_attach` checks the declared type against the bytes, the bytes win, and it reports the disagreement in `mimetype_note`. Reading sniffs nothing — it returns what was stored, which is the corrected type |

## Extending

Everything about writing a tool pack — the module dependency, the autoloader requirement, the
four element base classes, overriding a core tool, dictionaries, the contract checker, the
service provider, and who owns an identifier — is in
**[doc/extending.md](doc/extending.md)**, which ships in this archive alongside a working
example pack in [doc/example-pack/](doc/example-pack/).

It is a separate document because it answers a different person's questions. This README is
written for whoever installs and operates the endpoint; that one is written for whoever builds
on it, and mixing the two made both harder to read.

What an operator needs to know about packs is short:

- **A pack is an ordinary iTop extension** that declares `altioo-mcp` as a dependency. It
  installs through the same setup run, and it is listed and unticked in the same place.
- **A pack's tools run with the caller's rights and no more.** They go through `UserRights`
  like the core tools, they are audited like the core tools, and a token scope narrows them
  the same way.
- **You decide which of them are served.** `mcp_enabled_toolsets` serves only the groups you
  list, and `mcp_disabled_tools` withdraws individual tools, prompts or resources whichever
  extension registered them — see [Configuration](#configuration). A tool arriving in a pack
  update is off until you say otherwise.
- **Identifiers are namespaced.** A pack registers under its own namespace and cannot land in
  `core` by accident: two packs claiming one name withdraw it from both rather than one
  silently winning. Taking over an existing name is possible, but only deliberately — a pack
  says so through `overrides()`, which is how a core tool is meant to be replaced — so a name
  you have allow-listed in a client configuration changes hands only when something you
  installed asked for it by name.

Review the pairing of a pack with the profiles you grant, exactly as you would for the core
tools — see [Security](#security).

## Custom work

The core is free and AGPL, and it stays generic on purpose. Domain-specific tool packs — ITSM
workflows, your own datamodel extensions, integrations with the rest of your estate — sit on
top of it. Build your own with the extension points above, or have
[Altioo](https://github.com/AltiooBV) build and maintain one for you.

## Data flow and privacy

"MCP" tends to read as "my ticket data now goes to an AI vendor". It is worth being exact
about what this module does and does not do, because that is the question a DPO will ask.

**This extension opens no outbound connection.** It makes no HTTP call to any model provider,
to Altioo, or to anywhere else. It sends no telemetry, no usage statistics and no error
reports. Its traffic is inbound only: an MCP client connects to your endpoint, authenticates as an
iTop user, and receives exactly what that user is allowed to read.

**What it cannot promise is what the rest of iTop does.** A write made here is an ordinary
change, so the instance's own triggers and actions fire for it as they do for the same change in
the console: an e-mail notification, a webhook, a synchronisation. Those connect wherever your
instance has been configured to, and the audit row's `change_id` finds the change that fired them.

**The client is the data controller's real question.** Whatever the assistant reads, its own
provider then processes under that provider's terms — that is a property of the client you
point at the endpoint, not of this module. The two levers on your side are the profiles you
pair with `Altioo MCP Services User` (what may be read at all) and the token scopes (what that one
credential may do).

**Keeping a field or a class out of this channel only.** The profile that decides what may be read also
decides what the console may do, so it is a blunt lever. `mcp_excluded_classes` and
`mcp_excluded_attributes` ([ADR 0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md)) say "phone numbers and the
private log do not go through this channel" and change nothing in the console. They apply to every caller and
both modes, and an excluded name is absent rather than refused. What can hold an excluded class goes with it, a key or a link set typed on a parent of it as well (excluding `Person` removes the ticket's `contacts_list` for people and teams alike). **They narrow the channel, not the account:** someone
holding the same account reads the same data in the console, and what a model has already been given is not
recalled. A setting that cannot be honoured stops the service rather than leaving the field open.

**Exempting an account.** `mcp_exclusion_exempt_profiles` ([ADR 0013](doc/adr/0013-an-exempt-profile-is-served-what-is-excluded.md))
lists profiles whose holders are served what is excluded — the operator checking that the exclusion works, a data-protection
officer, one trusted integration. It is decided by the account, never by a token scope, a client's declared name or an OAuth
client, and never in portal mode. Create a dedicated service account that holds the profile for the one client that needs it. **Do not give the profile to a
portal user**: the portal refuses a user holding a profile its scopes do not list, and portal mode is never exempt anyway.
The exemption is exactly as safe as that account is held. A profile name that does not exist stops the endpoint for everyone
(fail closed), and every exempt call carries *Exempt* = Yes on its audit row.

**What the exclusions do not cover** ([ADR 0012](doc/adr/0012-this-channel-can-exclude-classes-and-attributes.md), "Not covered"):

- **Notification events can quote an excluded value.** `EventNotificationEmail` and the other `Event*` classes are readable through
  this channel, and a notification's subject and body are text iTop rendered from an object. Nothing is excluded by default. **If
  you exclude personal fields, also add `EventNotification`** to `mcp_excluded_classes`: it covers `EventNotificationEmail`'s subject
  and body. **Not `Event`**: it is the parent of this module's own audit trail and of iTop's login and web-service logs, so
  excluding it would hide them, and `core_my_activity` with them.
- Objects named by class and id as plain text, other than attachments, are not followed.
- A portal tab whose condition is on an excluded attribute still partitions the rows, so a count by that tab can still be told
  by it.
- What was written before an exclusion: audit rows (`Class::id` and attribute codes, never values) stay as they are.
- A class with an excluded subclass cannot appear in an OQL join or sub-query.
- Free text is one attribute each: a value quoted inside another attribute's text is neither found nor removed.
- Whether an object is obsolete is still told, and that can be the excluded value itself: with `Organization.status` excluded,
  `obsolescence_flag` still says whether it is inactive. To hide that, exclude the class, and every class whose obsolescence
  follows from it, rather than the attribute.
- A name the datamodel no longer has stops the endpoint for everyone (below).

**Personal data.** iTop objects routinely contain personal data — callers, agents, contact
details, free text in logs. Nothing here filters that beyond iTop's own per-attribute read
rights and the masking of attributes whose type implements `iAttributeNoGroupBy`. If your
lawful basis for processing does not cover sending a ticket's contents to a third-party model,
that decision belongs at the profile you grant, before the first connection.

**What the module stores.** One `AltiooEventMCPService` row per audited call: timestamp, user,
method, element invoked, outcome, whether it was a dry run, duration, response size, a link to
the credential it authenticated with, the portal that served it (`portal`, empty for a console
call), the client as it declared itself, the account as a link (`user_id`), and — when it wrote — a
link to the `CMDBChange` plus a readable list of the objects that change touched. When it read, the
row lists the objects it returned (`read_objects`), as class and id. The change's own information line names the channel, the tool and, in portal mode,
the portal. A portal-only user turned away at login leaves a row too, with the reason's code and
nothing the request said.

Those lists name objects as `Class::id` and **do not record what they now contain**: it says
`UserRequest::5231 created` and `Server::45 updated (name, status)`, never the values. Request
*parameters* are the only place object data could appear, and they are stored only at
`log_mcp_level => 'debug'`, which is a troubleshooting setting, not a standing one; so is a refused
call's *Refusal text*, which can quote the value refused. The object list is kept on the row precisely so that purging `CMDBChange` does not leave the audit trail
saying a write happened without saying to what.

**Retention.** iTop has **no retention of its own for its event log** (checked on 3.2.3 and
3.3.0: it purges its log *files*, its read notifications and its backups, nothing in `priv_event`),
so this table only grows unless you set `mcp_audit_retention_days`. It defaults to `0`, which keeps
every row; a positive number has an hourly background process, run by iTop's cron, delete rows
older than that many days, oldest first. Without cron running nothing is deleted. Rows are gone
for good, with the tool, the reason and the objects they named, so set it against your own
retention policy and never lower than your audit needs.

**Anonymising a person.** iTop keeps what history says about a user who is deleted, and Combodo's
Personal data anonymizer, when it anonymises a person, rewrites the name on their *changes* by the
account's key. This module follows what iTop does: the audit row keeps what history keeps, and
changes the name when history changes the name.

- When the person behind a row's account (`user_id`) is anonymised, the hourly process sets the
  row's *User* line to the account's current login, and clears the request parameters, the reason and
  the refusal text (free text, which may name people). The objects named in *Objects changed*, *Objects read* and *Objects aimed at* stay:
  they are `Class::id`, as iTop keeps change operations on other objects. Up to one run of lag.
- **A user deleted before their person is anonymised is not reached.** Deleting a user resets
  `user_id` on their rows (to 0, "no link"), so nothing leads from those rows to the person any more,
  and they keep the login in the *User* line. Where logins are email addresses, that stays until
  retention removes the row. The same holds for rows written before `user_id` existed (1.2.0 and
  earlier).
- A reason (or a log entry) can name a person other than the account's holder; nothing finds that.
- Changes written by 1.0 to 1.2 carry a `(MCP: tool)` suffix and are not reached by the anonymizer's
  case-log step ([ADR 0009](doc/adr/0009-the-change-line-is-the-users-plain-name.md)).

## Security

Full threat model, hardening notes and how to report a vulnerability:
**[SECURITY.md](SECURITY.md)**. If what you need is the one page an approver reads — SBOM and
licences, provenance, vulnerability process, footprint, data processing — that is
**[doc/security-summary.md](doc/security-summary.md)**.

Each release publishes a tool manifest (`tools-manifest.json`) with a hash per core tool. A scanner
that pins tool definitions (a rug-pull check) will report a change on every release, and also whenever
an operator changes scopes, toolsets or exclusions, because `tools/list` is filtered per caller; that
is expected. See [SECURITY.md](SECURITY.md#what-ships-beside-the-archive).

In short: the endpoint is a public HTTP entry point. Beyond the gates above, follow
[iTop's security guidance](https://www.itophub.io/wiki/page?id=3_2_0:install:security) —
in particular serve iTop over HTTPS with HSTS, and set `session.cookie_secure`,
`session.cookie_httponly` and `zend.exception_ignore_args` in PHP.

Grant `Altioo MCP Services User` deliberately. An MCP client is driven by a language model acting
on instructions that may come from outside your organisation, so treat the profiles you pair
it with as the real blast radius — start read-only and widen only as needed. The same applies
to the tool packs you install on top: a tool can only do what the calling user could, which is
exactly why the pairing of profile and tool set is the thing to review.

## Accessibility

This extension adds no screen of its own. Its two console menus, *Altioo MCP activity* and the audit list, are
iTop's own dashboard and list components, so what iTop provides for accessibility applies to them, and their
labels are in English and French. Everyone else meets the extension through their assistant (Claude, an IDE,
a chat application), and that client decides how answers are shown or read out.

What the extension controls is the text it returns, and it is held to this:

- **Plain words for the person who reads them.** A refusal says what happened and what to do next, and a
  portal user is never shown console vocabulary or a setting name they cannot see.
- **The user's language.** The endpoint's own messages are in English; the server instructions give the
  assistant the user's language (`core_current_user`) and tell it to answer in it.
- **Structure, not presentation.** Answers are structured data and text; nothing depends on colour, layout or
  an image to be understood.

There is no conformance claim against WCAG or EN 301 549: the screens that would be tested are iTop's and the
client's. A barrier that comes from this extension's text or behaviour is a bug: report it through
[GitHub issues](https://github.com/AltiooBV/altioo-mcp/issues), saying which client and which language you
used.

## Support

The extension is free and maintained in the open. What that means concretely:

| | |
|---|---|
| **Bugs and questions** | [GitHub issues](https://github.com/AltiooBV/altioo-mcp/issues). Include the iTop version, the extension version, the PHP version, and the request that reproduces it — see [Troubleshooting](#troubleshooting) for where those come from |
| **Security** | Not via a public issue. [Report a vulnerability](https://github.com/AltiooBV/altioo-mcp/security/advisories/new) privately, or email <security@altioo.com>. Acknowledged within 5 working days — the full commitment is in [SECURITY.md](SECURITY.md) |
| **Response** | **Best effort, with no service commitment.** Issues are read and triaged as time allows. The security channel above is the one thing on this page that carries a stated response time, and it carries one because a vulnerability report cannot wait on goodwill |
| **Paid support, custom tool packs, integration work** | Available from Altioo — see [Custom work](#custom-work) |

There is deliberately no support SLA attached to the free extension. Stating one and then
missing it on a busy month would be worse than saying plainly that there is none: an operator
deciding whether this belongs on a production CMDB is better served by an honest "best effort"
than by a number nobody is on the hook for.

If you are deploying this somewhere that needs a commitment, that is what the paid arrangement
is for, and the terms are agreed there rather than promised here.

## Versioning and compatibility

The extension follows [semver](https://semver.org/). The running version is
`MCPModule::VERSION` — the same string the server sends clients in `serverInfo`, and the same
string in `extension.xml` and the module declaration.

**What a major version means for you.** Three things this extension promises to keep stable
across minor releases, any of which changing is a major bump and an entry in
[CHANGELOG.md](CHANGELOG.md):

- **Tool, resource and prompt identifiers.** A client configuration that allow-lists tools by
  name, and any `mcp_disabled_tools` entry, breaks if a name changes.
- **The classes a tool pack builds on**, marked `@api` in the source — so a pack you have
  installed keeps working across a minor upgrade of this extension. The rule is in
  [doc/extending.md](doc/extending.md), which points at the tags in the copy you have rather
  than repeating a list that could fall behind them; an operator needs neither, only that the
  promise exists.
- **The default of a module parameter.** Changing one alters behaviour on every instance that
  never set it, which is breaking even though nothing in the API moved.

When a later version changes one of those, the changelog entry for it is where the removed
identifier or the changed default is named, along with what an administrator has to do about it.

**On `mcp/sdk`.** The MCP SDK this module vendors is pinned to one minor in `composer.json`,
published as `MCPModule::SDK_CONSTRAINT`: a pre-1.0 package, whose API can change between minor
versions. The module pins the minor it was tested against, ships
it inside the archive, and treats an SDK upgrade as a release of its own with the test suite as
the gate. Nothing on an installed instance moves until you install a new version of this
extension. A tool pack must **not** bundle its own copy — two copies of the SDK in one PHP
process collide.

**iTop branches.** A release targets the iTop branches listed under
[Requirements](#requirements). When Combodo retires a branch, support for it is dropped in the
next minor rather than silently.

## Limitations

Known and deliberate, so that none of them is a discovery made after installing:

- **Streamable HTTP only.** No SSE streaming, no resumability. Each request is authenticated on
  its own and no server-side session is carried between them.
- **Server instructions are not pushed to a client that sends no `initialize`.** Revision
  `2026-07-28` dropped it, and `initialize` is the only message the block is carried in. It is fetchable — `core_instructions`,
  or `itop://core/instructions` at `priority: 1` — but whether a client reads it is the client's
  decision, not this server's.
- **No OAuth of its own.** By design — terminate it in a proxy in front of iTop, or install the
  optional altioo-oauth-server. A client that offers only a "Connect" button needs the `401` to
  point at a discovery document: `mcp_protected_resource_metadata` for a proxy, automatic with
  altioo-oauth-server.
- **No browser-redirect login.** CAS and `combodo-hybridauth` cannot serve a headless client;
  nor can a session cookie, since a request carrying no credential of its own is refused before
  the session is consulted, and one carrying a credential resets the session before logging in.
- **Portal-only users get what their portal offers, and cannot delete attachments.** Portal mode serves
  the portal's lists, objects and writes, and reads and adds attachments as the portal does — see
  [Granting access](#granting-access). Deleting one stays in the portal. It needs iTop 3.2.2
  or later, and a user allowed into several portals gets the first served one by rank.
- **A stored attachment cannot be edited.** A file is added or removed, never moved, renamed or
  replaced in place; the generic write tools refuse the class
  ([Granting access](#granting-access)).
- **Generic tools, not task-shaped ones.** No "open an incident" tool here — see
  [Extending](#extending) and [Custom work](#custom-work).
- **A tool with no annotations is graded `delete`**, so a pack that skips `getAnnotations()`
  appears to be missing tools for any token scoped `MCP-read` or `MCP-write`. That is the safe direction of failure,
  but it is a failure people meet — `ElementContract` reports it, which is the reason it
  reports warnings at all and not only refusals.
- **No middleware around tool execution.** A pack can replace a named tool through `overrides()`
  or subclass it, but there is no hook that applies to *every* call — no place to put redaction,
  a rate limit, an extra audit field or per-tenant filtering once. Cross-cutting behaviour of
  that kind currently means touching this module.
- **A tool result is read into a context window.** Searches narrow by default and long values
  are clipped, but `core_object_get` returns every readable attribute unless `output_fields`
  says otherwise; a deliberately wide `output_fields => *` over thousands of objects is still
  your cost to pay.
- **No call rate limit; an opt-in write cap.** Calls are not counted: one valid token can keep
  the instance busy for everyone else, so throttle calls at the web server — see
  [SECURITY.md](SECURITY.md#hardening-the-deployment). What the module does count, when you set
  `mcp_max_writes_per_hour` (off by default), is the objects one credential commits in an hour.
- **The audit trail grows.** One `AltiooEventMCPService` row per audited call. iTop has no retention
  for its event log, so set `mcp_audit_retention_days` (off by default) — it needs iTop's cron.
- **No console UI.** Configuration is the module parameters in `config-itop.php`.

## Development

```bash
composer install
composer test:unit
```

The unit suite needs neither iTop nor a database. The integration suite additionally needs a
live iTop with the module installed **and iTop's own test harness present**, and skips itself
otherwise:

```bash
ITOP_ROOT=/path/to/itop/web composer test:integration
```

The harness is `ItopDataTestCase`, which ships in `tests/php-unit-tests/` of iTop's *source*
tree and not in the packaged releases — point `ITOP_ROOT` at a checkout, or use
`tools/ci/install-itop.sh`, which adds the harness of the matching tag to a packaged release
the way CI does. Against a release without it the suite reports as skipped rather than failing,
which is easy to read as green.

Build a release archive with `composer install --no-dev`; `exclude.txt` lists what is kept
out of the package.

[`doc/example-pack/`](doc/example-pack/) ships in that archive on purpose — a pack author on an
instance in a year's time has it to hand. Its module declaration carries a `.tpl` suffix so
that the setup, which `eval`s every `module.*.php` it finds anywhere under `extensions/`, does
not offer the example as something to install.

## License

[AGPL-3.0-or-later](LICENSE), matching iTop itself. The same identifier is in `composer.json`
and at the head of every file under `src/`, which `SourceIntegrityTest` checks on every run.
`model.altioo-mcp.php` is the exception: it is iTop's own template, carrying its warning not to
edit it.

**Why AGPL and not something permissive.** An iTop extension is not a separate program that
talks to iTop: it is loaded into the same PHP process, subclasses core classes, calls
`MetaModel` and `UserRights`, and its datamodel is compiled together with core's. The
distributed combination is a derivative work of iTop, which is AGPL — so the combination is
AGPL whatever an extension's own files claim. Choosing AGPL here states that plainly instead of
promising something the obligation would not deliver.

### What this means for a tool pack you write

This is the question a legal review asks, so here is the answer in the open. It is a plain
reading of the licence, not legal advice; your counsel decides for your organisation.

- **Writing your own tool pack against these extension points makes it a derivative work.** It
  subclasses `AbstractMCPTool` and is loaded into the same process, exactly as this module is
  with respect to iTop core. The AGPL applies to it on the same reasoning.
- **The obligation is triggered by distribution, and by §13, by letting people interact with it
  over a network.** Running your own pack on your own iTop, for your own staff, is use, not
  distribution. AGPL §13 covers *remote network interaction* — the people who interact with
  the instance are the ones who may ask for source.
- **In practice**, for an internal pack on an internal iTop: your users are your own
  organisation, and they are entitled to the source of what they interact with — which they
  already have. Nothing obliges you to publish it to the world.
- **If you offer iTop with your pack as a service to third parties**, those users may request
  the corresponding source of the combined work, this module included, under §13.
- **If you distribute your pack** (to a customer, on the Hub), it goes out under AGPL with
  source.

### The source offer is served, not just documented

The `core/version` resource and its twin, the `core_version` tool, report the extension's name,
version, licence and source URL alongside iTop's. That block is the §13 offer in practice: an MCP session has no page to put a
footer on, so a client that only ever speaks JSON-RPC to one endpoint has nowhere else to find
out what it is talking to or where to ask for its source.

**If you modify this module and third parties reach it over a network, set `mcp_source_url` to
where your source is.** The default points upstream, which stops being true the moment you
change something: §13 entitles those users to the source of the version actually running, and
sending them to a repository that does not contain your changes answers nobody's question.

If your situation needs something other than AGPL for the pack itself, that is a licensing
conversation rather than a technical one — see [Custom work](#custom-work).
