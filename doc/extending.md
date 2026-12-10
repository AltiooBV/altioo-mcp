# Extending — writing a tool pack

Audience: someone writing an iTop extension that registers its own MCP tools, resources or
prompts into this one. If you are installing or operating the base extension, everything you
need is in the [README](../README.md) and you do not need this file.

[README](../README.md) ·
[Example pack](example-pack/) ·
[Changelog](../CHANGELOG.md) ·
[Client setup](clients.md)

---

An extension adds its own tools, resources, resource templates and prompts by implementing a
**service provider** and registering objects into the registry. It never has to touch this
module's code.

> **A working pack ships in this archive: [`doc/example-pack/`](example-pack/).** Three tools,
> a prompt, the module declaration, the composer settings, the datamodel delta and a contract
> test — everything below, applied once, in a directory you can copy into `extensions/`. If you
> are starting a pack, start by copying that and renaming `acme`.

## 1. Depend on the base module

In your own `module.<your-extension>.php`:

```php
'dependencies' => array(
    'altioo-mcp/2.0.0',
),
```

This is the version check that matters: the setup refuses the install and tells the
administrator why, which is a better place to find out than a log entry on the first request.
For the case that gets past it — a base extension downgraded under a pack already installed —
call `MCPModule::RequireVersion('2.0.0', 'your-pack')` at the top of your provider. It throws,
and a provider that throws is logged and skipped on its own, so the failure mode is "this pack
is missing and the log says why" rather than a fatal error taking the endpoint down for every
other pack. `MCPModule::AtLeast()` is the same question without the exception, for a pack that
would rather hide one element through `isAvailable()` and serve the rest.

**Your autoloader has to produce a classmap.** Not the composer default, and the failure is
silent. iTop's `InterfaceDiscovery` — the mechanism that finds a provider you did not declare —
enumerates candidate classes by reading `env-<env>/<module>/vendor/composer/autoload_classmap.php`.
A PSR-4-only dump leaves that file essentially empty, so nothing is discovered, and any class
the pack fails to autoload fails as "not found". Set both, and list the autoloader first in the
module's `datamodel` array so it is in place before `register.php` names a class:

```json
"config": { "optimize-autoloader": true, "classmap-authoritative": true }
```

**Do not ship `mcp/sdk` — put it in `require-dev`.** It is a genuine *runtime* dependency of
your code: your tools type-hint `Mcp\Schema\ToolAnnotations`, and what they throw is the SDK's exception (made by
`ToolRefusal::Because()`, below), and both have to resolve when a client calls them. `require-dev` is not a mislabelling of that,
it is where the dependency is satisfied from — this module vendors the SDK and loads it from
its own `datamodel` array, and iTop includes a module's datamodel files after those of the
modules it depends on, so `Mcp\*` is already registered by the time anything of yours is
autoloaded. Two copies in one process resolve to whichever autoloader answered first.

**Do not ship any other library this module bundles either.** The release archive's `vendor/` holds the runtime
packages of this module's `composer.lock`, and iTop's `lib/` holds its own copies of some of them. Read on iTop 3.2.3-3
and 3.3.0-1 (2026-12-08):

| Bundled here | iTop's `lib/` | What a pack may do |
|---|---|---|
| `mcp/sdk` | not shipped | The two types named below, at `MCPModule::SDK_CONSTRAINT` |
| `psr/container`, `psr/event-dispatcher`, `psr/http-client`, `psr/http-factory`, `psr/http-message`, `psr/log` | the same versions | Rely on the interfaces of that major version |
| `symfony/deprecation-contracts` | an older minor | Nothing to do: it is one function file, and iTop's copy is the one loaded |
| `doctrine/deprecations`, `nyholm/psr7`, `opis/json-schema`, `opis/string`, `opis/uri`, `php-http/discovery`, `phpdocumentor/reflection-common`, `phpdocumentor/reflection-docblock`, `phpdocumentor/type-resolver`, `phpstan/phpdoc-parser`, `psr/clock`, `psr/http-server-handler`, `psr/http-server-middleware`, `symfony/polyfill-uuid`, `symfony/uid`, `webmozart/assert` | not shipped | **Assume nothing.** They are how this module and the SDK are built: any release may move one to another major or drop it |

**How they load.** iTop registers `lib/`'s autoloader first. Each module's `vendor/autoload.php` listed in its
`datamodel` array is included afterwards and prepends itself, so the last one included answers first. This module's is
classmap-authoritative: for the classes it carries, its copy is the one that runs, not iTop's, and on a stock install it
is included after every stock module's. A module included later that carries the same package takes over from then on.
Your pack is one, being included after this module: a copy you ship would replace the one this module's own code runs
on. So keep these in `require-dev`, as for the SDK. A library of your own that is not in the table is yours to ship, and
if it requires one that is, check that its constraint accepts the version here.

Installing it and deleting `vendor/mcp` before packaging does **not** work:
`classmap-authoritative` has already written those classes into `autoload_classmap.php`, so the
entries outlive the files and the first call fatals on a missing include. Pin the same
constraint this module vendors, published as `MCPModule::SDK_CONSTRAINT`, so that what you
compile against is what will be loaded. The types that are part of the contract described here
are `Mcp\Schema\ToolAnnotations` and `Mcp\Schema\Annotations`. **Exceptions are not on that list any more:
a pack throws `Api\ToolRefusal` and `Api\ResourceRefusal`** ([ADR 0024](adr/0024-the-pack-contract-names-this-modules-exceptions.md)).

**Raising a refusal.** `throw ToolRefusal::Because('Ticket 42 is read-only.')` in a tool, and
`throw ResourceRefusal::Because('...')` in a resource or a resource template. The message reaches the client as the
tool's error and is what a model acts on, so it says what to change. The SDK declares its `ToolCallException` and
`ResourceReadException` `final`, so these are not exception types that extend them: `Because()` returns the SDK's own
exception, which is what the SDK catches, and `ToolRefusal::Is($e)` asks whether something caught is one. The point is
where the SDK's name is written: it moved in 0.10 (from `Mcp\Exception` to `Mcp\Server\Exception`) and the SDK says it is
being split into packages, so a pack that names it is rewritten by every such move and one that goes through `Api\` is not.

**A pack written for 2.0 or 2.1 before this keeps working until 3.0.** The names `mcp/sdk` 0.9 gave its exceptions
(`Mcp\Exception\ToolCallException`, `ResourceReadException` and 22 others) are aliases of the new classes, loaded before any
pack code, so a `throw` or a `catch` of the old name behaves as it did. They are deprecated and removed in 3.0:
`Testing\ElementContract` warns about a pack that names one, or throws the SDK's class directly.

**The dev pin is `^0.10.0`** (`MCPModule::SDK_CONSTRAINT`). A pack still pinned to `^0.9.0` compiles and tests against
the SDK the module no longer ships, and the aliases hide that from its own CI until 3.0.

**Parameters.** From SDK 0.10 a nested JSON object reaches an `execute()` parameter typed `mixed`, `object`, `\stdClass` or
not at all as a `\stdClass`, where 0.9 gave an array. Type the parameter `array` (the SDK then hands arrays at every level,
as the core tools get them), or an `is_array()` check on it passes the object by. `ElementContract` warns.

**Versioning, and what it applies to.** The extension follows semver over the surface a pack
touches, and that surface is defined in the source rather than in this paragraph. **A class
you may depend on carries `@api` on its class docblock**, with an `@since` saying which version
it first appeared in. **Every other class says `@internal`**, and may change in a patch, move
folder, or disappear.

```bash
grep -rl '@api' src/          # the definitive list, in the copy you have
```

It is everything under `src/Api/`, and outside it every class the core tools, resources,
templates and prompts under `src/Core/` depend on, plus the types those classes' public
signatures hand you ([ADR 0016](adr/0016-what-the-core-tools-use-is-public.md)). A pack may build
with what a core tool builds with. `PublicSurfaceTest::EXTRA_SURFACE` lists the classes outside
`Api`, and a test fails when `src/Core` starts to use a class that is not on it:

| Folder | On the surface |
|---|---|
| `Api\*` | the element base classes you extend, `iMCPServiceProvider`, `MCPRegistry` and `MCPExtensionCollector`, `MCPModule`, `ToolOutput`, `ResourceOutput`, `ChangeTracking`, and `Testing\ElementContract` |
| Rights | `Service\Rights\ExclusionPolicy`, `Service\Rights\ExclusionSearches`, `Service\Rights\AccessGrants`, `Service\Rights\ChangeLogReservation`, `Service\Rights\AttachmentReservation`, `Service\Rights\AccessPolicy`, `Service\Rights\GateGrades`, `Service\Rights\ServedAccess`, `Service\Rights\WriteCap`, `Service\Rights\FormHiding` |
| Access | `Service\Access\ObjectAccess`, `Service\Access\DocumentFetch`, `Service\Access\AllowedValues` |
| Read | `Service\Read\ObjectQuery`, `Service\Read\ObjectSerializer`, `Service\Read\OutputFields`, `Service\Read\UntrustedMarker`, `Service\Read\ObjectHistory`, `Service\Read\ObjectGrades`, `Service\Read\DocumentAccess`, `Service\Read\DatamodelReader`, `Service\Read\ClassCatalog`, `Service\Read\AttributeDescription`, `Service\Read\CurrentUserReader`, `Service\Read\NameSuggestion`, `Service\Read\ShownSet` |
| Write | `Service\Write\DryRun`, `Service\Write\WritePlan`, `Service\Write\WriteValues`, `Service\Write\WriteOutcome`, `Service\Write\EditPolicy`, `Service\Write\MentionPolicy`, `Service\Write\DeletionCascade` |
| Portal | `Service\Portal\PortalPolicy`, `Service\Portal\PortalBricks`, `Service\Portal\PortalRows`, `Service\Portal\PortalDescription`, `Service\Portal\PortalAware` |
| Audit | `Service\Audit\ReadSummary`, `Service\Audit\WriteSummary` |
| Helper | `Helper\Settings`, `Helper\SettingNames`, `Helper\ErrorReport`, `Helper\FilterDate`, `Helper\ClassRefusal`, `Helper\JsonPayload`, `Helper\ObjectId`, `Helper\PortalMode` |
| Exception | `Exception\MCPDocumentException`, `Exception\MCPPortalException` |

**What stays internal**: the controller and its gates, the server, the background process, the
core tools themselves (subclass one, as below; do not call it), and every class not listed. A
member of a surface class marked `@internal` is internal too: the `Remember()` and `Forget()`
methods that hold a request's state belong to `Service\Server\RequestScope`, and a pack never
calls them. Read the tags rather than this table: the tags are what a test enforces.

**Use the checks a core tool uses, in your own source** ([ADR 0014](adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md)):

- **Exclusions.** The operator's `mcp_excluded_classes` and `mcp_excluded_attributes` apply to your
  routes as to the core's ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md)),
  and nothing applies them for you. A pack that returns object data asks
  `ExclusionPolicy::Serves($sClass)` before it answers for a class, drops what
  `ExclusionPolicy::ExcludesAttribute()` names, and narrows a search with
  `ExclusionSearches::Narrowed()`. Reading through `ObjectSerializer`, or extending
  `AbstractObjectSearch` as the example pack does, already does the attribute half.
- **Conditions.** A tool that lets a caller name an attribute in a filter, a sort, a group or an OQL condition refuses
  one `ObjectSerializer::IsUnsearchable()` names (a masked value, a custom-fields value, a key's label whose target the
  account may not read) as it refuses a name the class does not have: a condition on a value the read withholds reads it
  one prefix at a time. A search by name through `ExclusionSearches::AddFullText()` passes it as the third argument;
  the two-argument call leaves out only what is excluded. Extending `AbstractObjectSearch` does the filter and sort half.
- **Keys a write sets.** A tool that writes an external key asks `ExclusionPolicy::RefusalToSetKeys($sClass, array_keys($aValues))`
  (or `RefusalToSetKey()` for one) before it looks at any value or object, and throws what it returns: a key whose accepted values
  follow what the operator excluded is refused whatever the value, so that accepting or refusing one tells nothing about data this
  channel never serves ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 6).
- **A transition.** A tool that applies a stimulus asks `ExclusionPolicy::RefusalToTransition($sClass, $sStimulus, $sTargetState, $sOriginState)`
  before it reads the object, and then `ObjectAccess::Current()->MandatoryForStimulus($oObject, $sStimulus, $aAmong)` for the fields
  this mode asks the caller to have filled; a transition into a state that makes an excluded attribute mandatory is refused for every
  object, and portal mode asks only for what the portal's transition form lets the user set
  ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 2).
- **What the object's form hides.** A field the object's own form hides, by its state or its class's PHP, is absent from
  it and never matched there ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 3). Reading through
  `ObjectSerializer` leaves it out. A tool that runs a search it built from the caller's input calls
  `FormHiding::Guard($oSearch)` once its conditions are in, and reads its page with
  `ShownSet::Page($oSearch, $aOrderBy, $iLimit, $iOffset, $aGuarded)`, throwing the `refusal` it may return.
- **The objects a key accepts.** A tool that lists them with `AllowedValues::Choices()` first asks `AllowedValues::Refusal($sClass, $sAttCode)`,
  then, with the object in hand, `AllowedValues::HiddenRefusal($oObject, $sAttCode, $sStimulus)`, and throws what either returns: `Choices()`
  asks neither, and the list can tell a field the object's form hides, as the agents of a new request tell its team
  ([ADR 0027](adr/0027-the-objects-a-key-accepts-are-a-tool-and-a-refusal-says-them.md); ADR 0004, Amendment 5).
  `AllowedValues::ChoicesFor()`, the sentence for a refusal, asks both itself.
- **Access-granting classes and the change log.** A write asks `AccessGrants::RefusalFor()` and
  `ChangeLogReservation::IsReserved()`, as every core write does.
- **Attachments.** A write tool that takes a class from the caller refuses `AttachmentReservation::IsReserved($sClass)`,
  as every core write of an object does ([ADR 0026](adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md),
  Amendment 1): nothing on the `Attachment` itself asks whether its caller may change the object it belongs to. A tool
  that adds or removes a file asks that of the object, as `core_object_attach` and the delete tools do.
- **The files that go with a deleted object.** iTop's attachments module removes the files of a host object that is deleted, outside
  the deletion plan, so a plan that leaves them out says less than what happens. A tool that deletes asks
  `DeletionCascade::PlanAttachments($oPlan, 'Class::id')` after `CheckDeletionRights()` and **before** the write (what it removes cannot
  be read afterwards), exactly as it asks `PlanNames()`: it throws a `ToolRefusal` when files would go and `Attachment` is excluded on
  this channel, and answers the entries to hand to `SerializeDeletionPlan()` (`attachments`) and, once the write is done, to
  `NoteAttachmentsRemoved()` (the audit row). `SerializeDeletionPlan()` called without the entries asks the same question itself rather
  than answering "none", which is right for a dry run and finds nothing once the object is gone, so ask before. A tool graded as a delete
  that never calls `PlanAttachments()` is warned about by `ElementContract::Violations()`, as the write summary is
  ([ADR 0026](adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 4); one that deletes nothing that can host a
  file passes its plan, or null, to the same method.
- **A bulk tool's refused rows.** A bulk tool built on `AbstractBulkTool` answers through `report()`, which also tells the audit row
  which rows were refused: their class and ids go to `attempted_objects`, and a call that refused every row is an `error` row
  ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 8). A pack that builds its own per-row answer
  without `report()` does not get that.
- **The write cap.** When the operator sets `mcp_max_writes_per_hour` ([ADR 0019](adr/0019-an-operator-can-cap-committed-writes-per-credential.md)),
  a write tool asks `WriteCap::RefusalFor($iObjects)` once it knows the call will commit (never for a
  dry run), with the number of objects it is about to create, change, delete or attach to, and
  throws the string it gets back as a `ToolRefusal`. A bulk tool asks once for the whole batch.
  What a call wrote is counted from the change iTop recorded, so a tool that does not ask is still
  counted, and the credential's next call is refused; asking is what keeps it from going over.
- **What iTop keeps no history of.** iTop records no change for a class below `CMDBObject` (`Attachment`, `KeyValueStore`,
  `InlineImage`, among others), nor for an attribute it is told not to track, so only your tool knows it wrote one. Once the
  write is committed (never for a dry run), say so: `WriteSummary::Note($sClass, $iId, WriteSummary::CREATED)`,
  `WriteSummary::NoteUpdate($sClass, $iId, array_keys($oObject->ListChanges()))` with the list taken before `DBUpdate()`, or
  `WriteSummary::NoteDeletion($oDeletionPlan)` with the plan `DBDelete()` filled. A file added to or removed from an object is
  said of that object (`ATTACHED`, `DETACHED`). The audit row adds what the change log does not already name, so saying it for
  a tracked class counts nothing twice ([ADR 0019](adr/0019-an-operator-can-cap-committed-writes-per-credential.md), Amendment 1).
  An unsaid write of such a class is not counted and not listed. **Every write tool says it, and the contract checks it**
  ([ADR 0019](adr/0019-an-operator-can-cap-committed-writes-per-credential.md), Amendment 2): a static check cannot tell which
  classes a tool writes, so `ElementContract::Violations()` warns about a tool that writes (annotated not read-only) whose own
  source, and that of its parents outside this module, never calls `WriteSummary::Note()`, `NoteUpdate()` or `NoteDeletion()`,
  and a pack that asserts an empty list in its own suite fails on it. A tool that writes no iTop object at all (a preference
  of its own) says so with `WriteSummary::NoteNothing()`, which counts nothing and satisfies the check; a tool that writes an object says what it
  wrote instead, and `NoteNothing()` is the author's word that it wrote none ([ADR 0019](adr/0019-an-operator-can-cap-committed-writes-per-credential.md), Amendment 2).
- **The dry run, and the advisory scope.** A write tool calls `DryRun::Simulated($simulate)` first, before anything
  reads `$simulate`, and uses its answer from then on. For a caller that asked to rehearse it answers true; for a token
  scoped `MCP-advisory` it answers true **whatever the caller sent**. An advisory credential is **not served a pack's write-graded
  tools at all** ([ADR 0022](adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md)): they are absent from `tools/list`
  and answered as unknown when called by name, because the server cannot tell whether a pack's tool rehearses. So your write tool
  is invisible to such a credential whatever it does; the call is still what makes the audit row (`simulate`, `forced_by_credential`) true, and
  `ElementContract::Violations()` warns about a tool that writes (annotated not read-only) and never calls it. A pack's read-only
  tools are served. Answer through
  `ToolOutput::StructuredWrite()` and declare `DryRun::ForcedSchemaProperties()`, so a rehearsal by force says so. An
  `AbstractBulkTool` does not do this for you either: its `execute()` is yours.
- **The caller's view of an object.** `ObjectAccess::Current()` answers in the mode the request is
  served in; `Readable()`, `Hides()` and the `RefusalTo…()` methods are what the core tools ask
  instead of `UserRights` alone.

Portal mode serves a pack's element only when it implements `PortalAware` and the operator lists
it: see [Serving your element in portal mode](#serving-your-element-in-portal-mode).

A breaking change to a tagged class is a major bump. A new optional hook with a default
implementation is a minor one. A tagged class or member that is to go is marked `@deprecated`
naming its replacement for at least one minor first, and the change appears in
[the changelog](../CHANGELOG.md). 2.0.0 moved most classes and kept no aliases for the old
names: the changelog's 2.0.0 entry maps each to its new one.

**Tool, resource and prompt identifiers are part of the same surface**: a client
configuration that allow-lists a tool by name, and any `mcp_disabled_tools` entry, breaks when
a name changes, so a rename is a major bump too.

The running version is `MCPModule::VERSION` — the same string the server sends to clients in
`serverInfo`, and the same string in `extension.xml` and the module declaration. Guard against
an older base with `MCPModule::RequireVersion()` or `MCPModule::AtLeast()`, above.

## 2. Write a tool

Extend `AbstractMCPTool`. `getNamespace()` is yours to pick — a vendor or module name,
`[a-zA-Z0-9-]`, and not `core`, which belongs to this module. `getName()` defaults to the
class short name in `snake_case`, the shape every MCP server in the ecosystem uses and the
one a model has seen thousands of examples of. What the client sees and calls is the two
joined by `_`, so `acme` + `TicketAddLogEntry` is advertised as
`acme_ticket_add_log_entry`. That composition is `final`: an extension cannot put itself
back into the shared space by accident.

The parameter names of `execute()` **must match the properties of the input schema** you
declare: the server binds arguments by name, so a property with no matching parameter is
dropped and a mandatory parameter absent from `required` makes every call fail. Registration
checks this for you (see [What registration checks](#what-registration-checks)). The core
tools declare `execute()` static; an instance method works equally well.

```php
use Altioo\iTop\Extension\MCP\Api\AbstractMCPTool;
use Altioo\iTop\Extension\MCP\Api\ToolOutput;
use Altioo\iTop\Extension\MCP\Api\ToolRefusal;
use Mcp\Schema\ToolAnnotations;

class TicketAddLogEntry extends AbstractMCPTool
{
    public function getNamespace(): string
    {
        return 'acme';
    }

    public function getTitle(): ?string
    {
        return 'Add a log entry to a ticket';
    }

    public function getDescription(): ?string
    {
        return 'Append an entry to the public or private log of a ticket.';
    }

    public function getInputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id'      => ['type' => 'integer', 'description' => 'Ticket ID.'],
                'message' => ['type' => 'string',  'description' => 'Text to append.'],
            ],
            'required' => ['id', 'message'],
        ];
    }

    public function getAnnotations(): ?ToolAnnotations
    {
        return new ToolAnnotations($this->getTitle(), false, false, false, false);
    }

    public static function execute(int $id, string $message): mixed
    {
        // Always go through UserRights / MetaModel — never raw SQL.
        // Throw ToolRefusal::Because('...') for anything the caller should be told.

        return ToolOutput::Json(['id' => $id, 'added' => true]);
    }
}
```

**Annotate your tools.** `getAnnotations()` is optional to PHP and not optional in practice:
`readOnlyHint` and `destructiveHint` are what grade a tool as read, write or delete, and a
tool that declares nothing is graded `delete` — withheld from every token scoped with
`MCP-read` or `MCP-write`, and from any instance running with `mcp_capabilities`. The
symptom is a tool that works for an administrator and is invisible to everyone else.

**A tool that writes should take a `comment`.** Attribution itself is not yours to remember —
every change made during a request already carries the tool that made it, yours included, set
before any tool runs. What a pack has to offer is the *why*, and there is one spelling of it
so that a model does not meet three:

```php
use Altioo\iTop\Extension\MCP\Api\ChangeTracking;

// In getInputSchema(), beside 'simulate':
'comment' => ChangeTracking::CommentSchemaProperty('the entry is being added'),

// In execute(), immediately before the DBUpdate()/DBInsert()/DBDelete():
ChangeTracking::Explain($comment);
```

Call it before the write and not after — iTop builds the change record from what was last
said, at the moment the write happens. Call it once per batch rather than per object: one
call is one decision, and the objects it touches share one record. On a dry run it costs
nothing, since nothing is written for it to describe.

**Return `ToolOutput::Json()` rather than an array.** Both work, but an array is JSON-encoded
into the text content *and* copied into `structuredContent`, pretty-printed — the whole result
twice, in a response a model pays for by the token. Returning a `TextContent` takes both
branches away. If you do want structured content, declare `getOutputSchema()` so that the
duplicate is at least validated against something.

**Declare a `getToolset()`** if your pack has more than one kind of tool in it. It defaults to
your namespace, which lets an operator turn the pack on or off as a whole; naming groups lets
them turn on the half they use, through `mcp_enabled_toolsets`.

**A toolset token scope needs a line of datamodel as well.** `getToolset()` alone gets you the
configuration setting and nothing else — it does *not* give you an `MCP-toolset-<name>` token
scope. A scope is a value of the `scope` enum on `PersonalToken` and `UserToken`: one that is
not declared there cannot be selected when a token is created, and because iTop honours a scope
only when a context tag of the same name was pushed before login, a token carrying an
undeclared scope **cannot log in at all**. So a pack that wants its toolset grantable per
credential ships the delta itself:

```xml
<class id="PersonalToken" _delta="if_exists">
  <fields>
    <field id="scope" _delta="if_exists">
      <values>
        <value id="MCP-toolset-acme-servicedesk" _delta="define">
          <code>MCP-toolset-acme-servicedesk</code>
        </value>
      </values>
    </field>
  </fields>
</class>
```

Both token classes, since either kind can carry it. This module reads the declared enumeration
rather than a list of its own — `TokenScopes::DeclaredContextTags()` — precisely so that it
needs to know nothing about your name. [`doc/example-pack/datamodel.acme-servicedesk.xml`](example-pack/datamodel.acme-servicedesk.xml)
is the whole file, dictionary entries included.

Two optional hooks, available on **all four kinds** — tools, resources, resource templates
and prompts — and applied to all four when the server is built:

- `isAvailable()` — return `false` to hide the element entirely, e.g. when a module it depends
  on is not installed on this instance.
- `requiredProfiles()` — return a list of profiles the caller must hold for the element to be
  advertised and served. An empty list (the default) means it is offered to everyone who got
  through the endpoint gates. This is a *visibility* filter on top of `UserRights`, not a
  replacement for it.

`requiredProfiles()` is an **AND**: the caller must hold *every* profile listed. That is the
opposite of the endpoint gate `mcp_allowed_profiles`, which is an OR, and the difference is in
the words — *allowed* means any of these lets you in, *required* means all of these are needed.
For any-of semantics on a single element, override `isAvailable()` and test the profiles
yourself.

Writing values back to iTop, from a tool of your own, goes through one function:

```php
use Altioo\iTop\Extension\MCP\Service\Write\WriteValues;

[$aValues, $aIssues] = WriteValues::Validated($oObject, $sClass, [$sAttCode => $value], $oInstanceSet);
```

`WriteValues::Validated()` is what every core write tool asks, and it holds in one place what a hand-written copy
forgets: the operator's excluded attributes (answered as an unknown attribute), the right to modify the attribute on
this object, what the console's form would let the user change in the object's state, external keys, the mention cap,
the spreadsheet-formula rule, secrets, a set that would lose what was sent, and the conversion itself. It returns the
values ready to `Set()` and the reasons for each one it refused. Converting with `RestUtils::MakeValue()` yourself
is a second validator, and the bulk tools once did exactly that and skipped the exclusions. The conversion
needs care the SDK makes necessary (a nested object reaches a tool parameter typed `array` as an array at every level, while
`RestUtils` branches on `stdClass`; and from SDK 0.10 one typed `mixed`, `object`, `\stdClass` or not at all receives a
`\stdClass`, which an `is_array()` check passes by), and `Validated()` does it: `RestValue`, which did it, is
internal since 2.1.0 and a pack no longer calls it.

**Two base classes worth extending instead of `AbstractMCPTool`**, both in `Api\` and
both covered by the versioning policy above:

| Extend | When | What you stop having to write |
|---|---|---|
| `AbstractObjectSearch` | Your tool returns a set of objects | Paging, ordering, field selection, and `has_more` / `next_offset` |
| `AbstractBulkTool` | Your tool acts on a list of ids | The bulk right check, the per-object right check, id validation, the per-attribute checks of a write (`validatedValues()`, which is `WriteValues::Validated()`: exclusions, attribute rights, the lifecycle, mentions, formulas), and the shape of the report. **Not** the dry run and not the write cap: your `execute()` asks `DryRun::Simulated()` and `WriteCap::RefusalFor()` itself, as the core bulk tools do (see "Use the checks a core tool uses" above) |

Neither declares a namespace — that is yours, and the registry refuses `core` from anything
outside this module. The reason to prefer them over copying is not brevity in either case.
`AbstractObjectSearch` knows that object-level rights remove rows from a page *after* the
database counted them, so a short page is not the end of the set and a caller that reads it as
one stops early and silently. `AbstractBulkTool` knows that `UR_ACTION_BULK_MODIFY` is a
separate grant from `UR_ACTION_MODIFY`, and that the class-level answer is never the end of it.
A bulk tool that checks the class once and then loops is an escalation with a progress counter,
and it passes every test written by a developer whose own account holds both rights.

## Serving your element in portal mode

By default portal mode serves only this module's own tools. Your element is a console element:
iTop's "Portal user" profile reads every class through `UserRights`, so a tool that checks access
with `UserRights` alone would show a portal user the whole CMDB. It reaches the portal only when
both of these hold ([ADR 0017](adr/0017-a-pack-element-may-serve-the-portal-when-the-operator-lists-it.md)):

1. **Your element implements `Service\Portal\PortalAware`** and answers by the portal's rules. For
   every object it reads or writes it asks `ObjectAccess::Current()`, which in portal mode is the
   portal's access and in console mode the console's, so one code path serves both:
   `Readable()`, `Bounded()`, `Hides()`, `RefusalToSet()` and the other `RefusalTo…()` methods, never
   `UserRights` alone. A portal attachment is read and added, never deleted
   (`ObjectAccess::RefusalToAttach()`, ADR 0011).
2. **The operator lists it** in `mcp_portal_extensions`, by identifier or class name. The default is
   empty. Implementing the interface without being listed serves nothing, and being listed without
   implementing it serves nothing. Every other filter (`mcp_disabled_tools`, toolsets, capabilities,
   token scopes, exclusions) still applies.

**Tell your users to list the class name.** It is the precise form. An identifier is a name, not a
pack's property: one entry admits a `PortalAware` element of *any kind* (tool, prompt, resource,
template) that holds that identifier, whichever pack it came from. An element that took its
identifier with `overrides()` is never admitted by the identifier, so the operator's consent to
`acme_ticket_search` does not pass to a later pack that replaces it; it is admitted by its own class
name only. The log says when an entry serves nothing, and why.

`ElementContract::Violations()` warns when a portal-aware element's own source never calls
`ObjectAccess::Current()`. A parent class of yours counts, but this module's own classes do not: a
subclass of a core tool that replaces `execute()` is held to asking for itself, and one that leaves
`execute()` to core passes. That catches the tool that never asks, not the one that asks and
ignores the answer, so the listing is the control and the check is your help. Tell your users to
list the element; do not list it for them.

## Augmenting a core tool

`overrides()` replaces an identifier wholesale. The commoner want is smaller — the core tool is
right except for one thing — and the way to get it is to **subclass the core tool and declare
the override**, which works because the registry validates *your* schema against *your*
`execute()`, not against the parent's:

```php
class ObjectGet extends \Altioo\iTop\Extension\MCP\Core\Tools\ObjectGet
{
    public function getNamespace(): string { return 'acme'; }

    /** Take over the identifier clients already use. */
    public function overrides(): ?string { return 'core_object_get'; }

    public function getInputSchema(): ?array
    {
        $aSchema = parent::getInputSchema();
        $aSchema['properties']['include_history'] = [
            'type' => 'boolean', 'default' => false,
            'description' => 'Also return the last ten changes to this object.',
        ];

        return $aSchema;
    }

    public static function execute(
        string $class, int $id, string $output_fields = '', bool $include_history = false
    ): mixed {
        $oResult = parent::execute($class, $id, $output_fields);

        return $include_history ? self::withHistory($oResult, $class, $id) : $oResult;
    }
}
```

Three rules make this hold. New parameters go **last and with defaults**, so the arguments the
model already sends still bind by name. The declared override is what stops the registry
treating your class and the core one as an accidental clash and withdrawing the name from both.
And `parent::execute()` returns a `TextContent`, not an array — post-processing means decoding
it, which `ToolOutput::Decode()` does.

**In portal mode, an override removes the core tool from portal users until it is listed.** Your
class takes the identifier, and portal mode serves a pack element only when the operator lists it,
so an unlisted `core_object_get` override leaves portal users with no `core_object_get` at all
(console users are unaffected). What serves it is its **class name** in `mcp_portal_extensions`;
neither `core_object_get` (an override is not admitted by the identifier it took) nor your own
identifier does. Whatever your tool adds must itself go through `ObjectAccess::Current()`:
`ElementContract` does not take core's `parent::execute()` as your answer, and warns
until your own code asks, as in [Serving your element in portal mode](#serving-your-element-in-portal-mode).
A pack that subclasses a core tool and overrides a step of `execute()` owns that code: the core
tool's portal checks do not cover what you replaced, so in portal mode your step must ask
`ObjectAccess::Current()` itself ([ADR 0017](adr/0017-a-pack-element-may-serve-the-portal-when-the-operator-lists-it.md)).

What this does not give you is a change applied across *every* tool — redaction, an extra audit
field, a rate limit. There is no middleware pipeline; see [Limitations](../README.md#limitations).

## Translating what a person reads

`getTitle()` on all four kinds resolves through iTop's dictionary, falling back to what
`defaultTitle()` returns. So override `defaultTitle()` with the English literal, and add
dictionary entries if you want it translated:

```php
protected function defaultTitle(): string { return 'Add a Log Entry to a Ticket'; }
```

```xml
<entry id="MCP:tool:acme_ticket_add_log_entry:title"><![CDATA[Add a Log Entry to a Ticket]]></entry>
```

The key is `MCP:<kind>:<qualified name>:title`, with `<kind>` one of `tool`, `resource`,
`resource_template` or `prompt`; `titleDictionaryKey()` returns it if you would rather not
spell it. A key nobody wrote falls back silently, so a pack that ships no dictionary reads
exactly as it did before.

**Descriptions are deliberately not translated.** A title is read by a person; a description is
read by the model deciding whether to call the tool. English is what those models have seen
thousands of examples of, and a description that changed with the caller's language would change
what the model does — a French-speaking user and an English-speaking one would get different
tool selection from the same instance. Write descriptions in English and leave them there.

## Testing your pack

`ElementContract` runs the same checks the registry runs at boot and returns them instead of
throwing, so a pack's whole contract suite is one assertion per element:

```php
use Altioo\iTop\Extension\MCP\Api\Testing\ElementContract;

self::assertSame([], ElementContract::Violations(new TicketAddLogEntry()));
```

It needs neither iTop nor a database, and it references no dev dependency of this module —
which is why it ships in the production autoload rather than under `tests/`, where
`autoload-dev` and iTop's own path exclusions would both put it out of your reach. Nothing that
serves a request refers to it, and the autoloader is a classmap, so an instance that never calls
it never reads the file.

Alongside the refusals it reports the things that register cleanly and then disappoint — chief
among them a tool with no `getAnnotations()`, which works for an administrator and is invisible
to every scoped token. `MCPRegistry::Check()` is the underlying single-shot version, if you want
the exception rather than the list.

## 3. Write a resource or a prompt

**Give a resource a tool twin.** Plenty of clients never fetch resources, and fewer still read
templates, while every client reads `tools/list`. The core does this for every resource it serves
([ADR 0025](adr/0025-every-resource-has-a-tool-twin.md)): a tool in the same toolset that calls the
same function as `read()` and returns it with `ToolOutput::Json()`, so the two cannot drift apart.
A pack is not held to it; its clients are better served by it.

Resources extend `AbstractMCPResource` and expose `read()`; resource templates extend
`AbstractMCPResourceTemplate` and take the URI variables as arguments; prompts extend
`AbstractMCPPrompt` and expose `get()`.

The URI is assembled from `getResourceNamespace()` and `getResourcePath()` as
`itop://<namespace>/<path>`. **Use your own namespace** — `core` belongs to this module.
That is the same namespace tools and prompts declare through `getNamespace()`; resources
had it first, and it is why they never had the collision problem.

```php
class MyThing extends AbstractMCPResource
{
    protected function getResourceNamespace(): string { return 'acme'; }
    protected function getResourcePath(): string      { return 'things'; }
    public function read(): mixed { return json_encode([...]); }
}
```

## 4. Register everything from a service provider

```php
use Altioo\iTop\Extension\MCP\Api\iMCPServiceProvider;
use Altioo\iTop\Extension\MCP\Api\MCPRegistry;

class AcmeMCPExtensions implements iMCPServiceProvider
{
    public static function RegisterServiceProvider(): void
    {
        MCPRegistry::RegisterTool(new TicketAddLogEntry());
        MCPRegistry::RegisterResource(new MyThing());
        // RegisterResourceTemplate() and RegisterPrompt() likewise
    }
}
```

Providers are collected once at the start of every MCP request. The documented way to declare
yours is to call `MCPExtensionCollector::RegisterServiceProvider(AcmeMCPExtensions::class)`
from a file listed in the `datamodel` array of your module declaration — exactly what this
module's own `register.php` does:

```php
'datamodel' => array(
    'vendor/autoload.php',
    'register.php', // calls MCPExtensionCollector::RegisterServiceProvider(...)
),
```

Providers are also discovered automatically through iTop's `InterfaceDiscovery` (3.0+, cached),
so a class implementing `iMCPServiceProvider` is usually found without being declared. That
mechanism ignores anything under `/vendor/`, `/lib/`, `/test/`, `/tests/` and `/node_modules/`,
so put your provider in your module's `src/`. Declaring it explicitly always works and does not
depend on where the file lives; a provider that is both declared and discovered still runs
exactly once.

A provider that throws is logged and skipped — one broken pack does not take the endpoint down
for the others.

## What registration checks

`MCPRegistry` validates each object as it is registered, and throws `MCPRegistrationException`
naming your class and the defect. This is the boot-time half of the contract the abstracts
cannot express: an abstract method forces a method to *exist*, not to agree with the schema
declared next to it. Every one of these otherwise stays invisible until a client calls the
element, and then surfaces as an empty listing or an unrelated error from inside the SDK.

| Kind | Checked |
|---|---|
| all | `getToolset()` matches `[a-zA-Z0-9-]{1,64}`; `getNamespace()` matches `[a-zA-Z0-9-]{1,64}` and is not the reserved `core` unless you *are* core; the composed identifier matches `[a-zA-Z0-9_-]{1,128}`; `overrides()` returns null or another element's identifier, never its own; `requiredProfiles()` returns a list of non-empty strings; the handler (`execute()` / `read()` / `get()`) exists and is public |
| tools | non-empty `getDescription()`; input schema is a JSON Schema of type `object`; every `required` entry is declared under `properties`; every property maps to a parameter of `execute()`; every parameter of `execute()` without a default is listed under `required` |
| resources | the URI carries no `{variable}` |
| resource templates | the URI template carries at least one `{variable}`, and each one matches a parameter of `read()` |

`MCPRegistry::Check()` runs exactly these against one element without registering it, and
[`ElementContract`](#testing-your-pack) wraps it for a test suite — so a pack can meet all of
this in CI rather than on an instance.

## Who owns an identifier

Namespacing makes a collision between two unrelated packs unlikely, not impossible — two
vendors can still pick the same namespace. When one identifier is claimed by two different
classes, the registry does not pick a winner:

- **Same class registered twice** — nothing happens. That is what a provider both declared in
  `register.php` and found by discovery looks like.
- **One of them declares `overrides()`** — it takes the identifier, whichever order the two
  registered in, and the replacement is written to the log. This is how you deliberately
  replace a core tool: return `'core_object_delete'` from `overrides()` and keep the name the
  clients already use. It is the only way to claim an identifier that is not yours.
- **Neither declares anything** — an accident, and it is treated as one. The identifier is
  **withdrawn**: it is served to nobody, and every class that claimed it is logged. The
  alternative, awarding it to whoever loaded last, would have a client call the tool whose
  description it was shown and run a different vendor's code. The rest of both packs is
  unaffected; only the disputed name goes.

The operator resolves a withdrawal with `mcp_disabled_tools`, which accepts a class name for
exactly this reason — the identifier no longer tells the two apart, and the class does.

## What the framework guarantees you

- Authentication, the profile gate, token scope checking and CORS are handled before your code
  runs. Inside `execute()` / `read()` / `get()` you have an authenticated iTop session.
- Exceptions are caught at the entry point. What `ToolRefusal::Because()` and `ResourceRefusal::Because()` make
  reaches the client with its message; anything else is answered generically and correlated to
  `log/error.log` by a reference, so internal detail (SQL, class names) does not leak.
- Your call is audited as an `AltiooEventMCPService` under the same rules as the core tools.
- Your element is registered only if it honours the contract above, and only if the operator
  has not disabled it through `mcp_disabled_tools`.

What it does **not** do for you: enforce your business rules, or the operator's exclusions on
data you read yourself. Check `UserRights` for anything you read or write, ask the checks under
"Use the checks a core tool uses" above, and mask what should not be shown.
