# Architecture — system context and containers

Levels 1 and 2 of the [C4 model](https://c4model.com/): who and what Altioo MCP deals with, one
dynamic view of how a client comes to hold its credential, then the folders under `src/`, the
order they depend on each other in, and the path one request takes through them. It is for
whoever has to place the module in an estate — an approver, an operator, a contributor seeing it
for the first time — before reading the README's reasons for that shape, in
[Why it runs inside iTop](../README.md#why-it-runs-inside-itop).

The diagram names things and points; it does not describe them. Every fact behind a box or an
arrow has its home in a file linked under it, and that file wins when the two disagree.

```mermaid
C4Context
  title System context — Altioo MCP

  Person(user, "Console or portal user", "Has an assistant work in iTop on their behalf")
  System_Ext(client, "MCP client", "Claude Code, Claude Desktop, VS Code, Cursor, any other")
  System_Ext(provider, "Model provider", "The client's, under the client's terms")
  Person(admin, "iTop administrator", "Installs, grants, configures, audits")
  System_Ext(proxy, "OAuth / OIDC proxy", "Optional, in front of iTop")

  Enterprise_Boundary(itop, "iTop instance") {
    System_Ext(oauth, "altioo-oauth-server", "Optional: iTop as its own OAuth 2.1 server")
    System(mcp, "Altioo MCP", "iTop module: one HTTP entry point serving MCP tools, resources and prompts")
    System_Ext(packs, "Tool packs", "iTop extensions depending on altioo-mcp")
    System_Ext(core, "iTop core", "MetaModel, UserRights, authent-token, CMDBChange, portal configuration")
  }

  Rel(user, client, "Asks")
  Rel(client, provider, "Sends what it read")
  Rel(client, mcp, "MCP over HTTPS, ?portal_id= names a portal", "token or Basic, portal: personal token")
  Rel(client, oauth, "Authorizes, per portal", "found through the 401")
  Rel(mcp, oauth, "Asks what a token was granted for", "in-process, ADR 0007")
  Rel(client, proxy, "Authenticates")
  Rel(proxy, mcp, "Forwards an identity it controls")
  Rel(packs, mcp, "Register elements into")
  Rel(mcp, core, "Authenticates, reads, writes through")
  Rel(oauth, core, "Issues personal tokens")
  Rel(admin, core, "Grants access, configures, audits")

  UpdateRelStyle(admin, core, $offsetX="-60", $offsetY="-55")
  UpdateRelStyle(client, oauth, $offsetX="-60", $offsetY="20")
  UpdateRelStyle(client, provider, $offsetX="-45", $offsetY="-20")
  UpdateRelStyle(packs, mcp, $offsetX="-15", $offsetY="-15")
  UpdateRelStyle(mcp, oauth, $offsetX="-30", $offsetY="-100")
  UpdateLayoutConfig($c4ShapeInRow="3", $c4BoundaryInRow="1")
```

## Reading it

- **No arrow from Altioo MCP leaves the iTop instance.** Its only outgoing arrows end at iTop
  core and at altioo-oauth-server, both inside the boundary, because the module opens no
  outbound connection ([README, Data flow and privacy](../README.md#data-flow-and-privacy)). The
  one to the OAuth server is a PHP call within the same request, not a network one
  ([ADR 0007](adr/0007-the-connection-names-its-portal.md)). The arrow to the model provider
  starts at the client, and what crosses it is out of this module's reach
  ([SECURITY.md, Threat model](../SECURITY.md#threat-model), "What is out of scope").
- **The client authenticates as an iTop user**, by token, Basic authentication or a proxy in
  `external` mode, and portal mode narrows that to a personal token. Which credential is
  accepted where is in [README, Granting access](../README.md#granting-access).
- **Altioo MCP has no store and no identity of its own.** Accounts, tokens, profiles, rights,
  the datamodel and the change log are iTop core's; the one table the module adds is in
  [README, What the install changes](../README.md#what-the-install-changes).
- **The user is one person in one of two modes.** A console user is served through `UserRights`;
  a portal-only user through what their portal offers, one portal per connection, which the URL
  may name ([ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md),
  [ADR 0007](adr/0007-the-connection-names-its-portal.md)).
- **The two optional boxes are alternatives** for a client that can only "Connect": the proxy
  must map identity, never pass the upstream token through, and the OAuth server is an
  optional dependency, whose consent names the portal when the URL does
  ([README, Endpoint](../README.md#endpoint);
  [ADR 0003](adr/0003-optional-dependency-on-altioo-oauth-server.md),
  [ADR 0007](adr/0007-the-connection-names-its-portal.md)).
- **Tool packs run inside the same boundary, with the caller's rights**
  ([doc/extending.md](extending.md)).

## How a client gets its credential

A dynamic view of the same elements: the two ways a client comes to hold an iTop token, and what
every call then goes through. OAuth is optional. Without altioo-oauth-server the first way is the
only one, and nothing else changes.

```mermaid
sequenceDiagram
  autonumber
  actor P as Person
  actor A as Administrator
  participant C as MCP client
  box iTop instance
    participant M as Altioo MCP
    participant O as altioo-oauth-server
    participant I as iTop core
  end

  alt Token given directly
    alt Console user
      P->>I: My Account, Personal tokens: MCP scope, and an expiry when the operator requires one
    else Portal user
      A->>I: User management, Personal tokens: MCP scope and an expiry
    end
    I-->>P: Token value, shown once
    P->>C: Configures it as a header, Bearer or Auth-Token
  else OAuth, altioo-oauth-server installed
    C->>M: MCP request with no credential
    M-->>C: 401, resource_metadata for the URL called
    C->>O: Metadata, then registration
    C->>O: Authorization request with PKCE
    O->>P: iTop sign-in, then consent naming the portal when the URL does
    P->>O: Consents
    O->>I: Creates a personal token, one hour, refreshed
    O-->>C: Access and refresh token
  end

  C->>M: MCP request, Bearer token
  M->>I: Login through authent-token, held to the MCP scopes
  M->>I: Portal mode admission, then the profile gate
  opt altioo-oauth-server installed and the token came from a grant
    M->>O: Granted for the URL called? (in-process)
  end
  opt mcp_token_max_days above 0, console mode
    M->>I: Does the token expire within that many days?
  end
  M->>I: Each tool: UserRights, or in portal mode the portal's rules
  alt Accepted
    M-->>C: Result
  else Token refused
    M-->>C: 401 invalid_token, so an OAuth client refreshes or connects again
  else Token lives too long, or in portal mode longer than mcp_portal_token_max_days
    M-->>C: 401 without invalid_token: a token with an expiry is needed, not a refresh
  end
```

- **The direct way needs no OAuth at all.** Basic authentication works the same way for a
  console user, and a proxy in `external` mode replaces both ways with its own; portal mode
  accepts only a personal token. All of it is in
  [README, Granting access](../README.md#granting-access), and the headers and the `401` in
  [README, Endpoint](../README.md#endpoint).
- **The OAuth way is the OAuth server's to describe** — discovery, registration, consent, token
  lifetime and refresh are in altioo-oauth-server's README,
  [How a connection is made](https://github.com/AltiooBV/altioo-oauth-server#how-a-connection-is-made). What
  this module adds is the `401` that starts it and, with
  [ADR 0007](adr/0007-the-connection-names-its-portal.md), the check that a granted token is
  used only at the URL it was granted for.
- **Every call passes the same gates whichever way the token came**; the list and its order are
  `Controller\MCPController::GATES`, and "How one request flows" below says what each answers.
  [doc/security-summary.md](security-summary.md), "The gates a call passes", is the operator's view
  of what the gates and the tools together enforce.

## Inside the module — the folders and their order

Level 2: the parts of `src/`. The layout is Combodo's: layer folders, with a feature folder
for each responsibility under `Service/`
([ADR 0015](adr/0015-2-0-lays-out-src-as-itop-does.md)). The arrows run one way, from the top
of the list to the bottom: a class imports its own folder and the ones below it, never one
above. `Api` is outside the order, and any folder may import it.

```mermaid
flowchart TB
  Api["<b>Api</b><br/>what a pack extends or calls<br/>(any folder may import it)"]
  subgraph L1 [" "]
    direction LR
    Controller["<b>Controller</b>"]
    Hook["<b>Hook</b>"]
  end
  Server["<b>Service\Server</b>"]
  Core["<b>Core</b>"]
  Portal["<b>Service\Portal</b>"]
  Write["<b>Service\Write</b>"]
  Access["<b>Service\Access</b>"]
  Read["<b>Service\Read</b>"]
  Rights["<b>Service\Rights</b>"]
  Audit["<b>Service\Audit</b>"]
  Bottom["<b>Helper · Model · Exception</b><br/>may import each other"]

  L1 --> Server --> Core --> Portal --> Write --> Access --> Read --> Rights --> Audit --> Bottom
```

Top to bottom, as `LayerDependencyTest::LAYERS` ranks them (`Controller` and `Hook` share the
top rank, `Helper`, `Model` and `Exception` the bottom one):

| Folder | Holds |
|---|---|
| `Controller` | The endpoint, `MCPController`, with `CallRequest`, `CallLog`, `MCPResponse` and `PreparedAnswer` (the answer, held back until the audit row is written), `BatchRefusal` and `RequestSession`; each check a request passes is one class under `Controller\Gate`, run from one ordered list |
| `Hook` | What iTop calls into: `AuditHousekeeping`, the background process |
| `Service\Server` | Builds the MCP server for one request from the registry (`MCPService`), opens and closes the request's state (`RequestScope`), what a caller is served (`ServedElements`), the warnings about stale settings (`SettingsWarnings`), and the answer to a `DELETE` (`NoSessionTeardownMiddleware`): the endpoint keeps no session |
| `Core` | The core tools, resources, resource templates and prompts, and `ServerInstructions` |
| `Service\Portal` | The portal: `PortalPolicy` and what it is compiled from (with `PortalLists`, the columns it lists), `PortalAccess` (the portal's `ObjectAccess`, which also decides the rows of a link set), the description and the rows a list is built from |
| `Service\Write` | Turning a caller's fields into a checked write: `DryRun`, `WritePlan`, `WriteValues`, `DeletionCascade`, `WriteOutcome` and the rules a value must pass (`EditPolicy`, `MentionPolicy`, `FormulaPolicy`, `ExternalKeyPolicy`, `UnservedColumns`, `RowValues`, `RowChecks`) |
| `Service\Access` | The question every tool asks of an object: may this caller see it, change it? `ObjectAccess` answers by the console's rules; `DocumentFetch` is the rights half of reading a document, and `AllowedValues` the objects a key accepts |
| `Service\Read` | Reading objects out: `ObjectQuery`, `ObjectSerializer` (with `ObjectGrades`, `UntrustedMarker`, `OutputFields`, `ValueCeilings` and `LinkedRows`, where a link set asks which of its rows the mode shows), `ObjectHistory`, `DocumentAccess`, `CurrentUserReader`, and the datamodel description (`DatamodelReader`, `ClassCatalog`, `AttributeDescription`, `AttributeFormat`) |
| `Service\Rights` | The rules everything above asks: `TokenScopes`, `AccessPolicy`, `ServedAccess`, `ExclusionPolicy` (with `ExclusionSettings` and `ExclusionSearches`), `SecretPolicy`, `FormHiding` (what an object's own form hides), the barrier on access-granting classes (`AccessGrants` and its parts) and the grading of a class's rights |
| `Service\Audit` | The audit trail: `AuditRetention`, `ChangeSummary`, `ReadSummary`, `WriteSummary` (what a tool says it committed) and `AttemptSummary` (what a refused write was aimed at) |
| `Helper`, `Model`, `Exception` | Small stateless utilities and per-request facts (`Settings` and its catalogue `SettingNames`, `MCPLog`, `PortalMode`, `ObjectId`, `MCPHttp`), the value object `MCPResult`, and the exceptions |
| `Api` | What a pack extends or calls: the abstract elements, `iMCPServiceProvider`, `MCPRegistry`, `MCPExtensionCollector`, `ToolOutput`, `ResourceOutput`, `ToolRefusal`, `ResourceRefusal`, `ChangeTracking`, `MCPModule` and `Testing\ElementContract`; the classes beside it that a pack may call are on the `@api` surface below. iTop has no equivalent folder |

### How one request flows

The arrows above are import rules; this is the order things happen in, for a call that
succeeds.

1. **`Controller\MCPController`** receives the request. Before any gate runs, `Controller\RequestSession`
   records whether the PHP session iTop opened at start-up is one a browser's cookie named and that holds
   something, a console user's session, which this request must not end. It then runs `Controller\Gate`'s gates in the
   order of its `GATES` list: `PreflightGate`, `HostIsServedGate`, `BodyIsJsonGate`,
   `CredentialPresentedGate`, `TokenNotAParameterGate`, `LoginGate`, `McpProfileGate`,
   `TokenLoginAccountedForGate`, `TokenAudienceGate`, `ConsoleTokenLifetimeGate`. Each lets the request go on or answers
   it. The list is the code's (`MCPController::GATES`), the order is the security property, and
   the reason is on `Controller\Gate\iGate`: each gate stands where it does because of a side effect
   it must come before. What each one answers is the R1–R13 rows, and R21 for the last, of the table under
   [Troubleshooting](#1-the-request-path). `PortalAdmission`,
   which `LoginGate` uses, calls `Service\Server\RequestScope::EnterPortal()` for a portal-only
   user, which sets the portal and the access that answers for it together. However the request
   ends (a gate's answer, a preflight, the batch refusal, the served answer, an exception) the
   controller ends the session the login opened and withdraws the cookies, and leaves a resumed
   console session as it found it.
2. The controller decides the caller's `Service\Rights\AccessPolicy`, opens the request with it
   (`RequestScope::Open()` remembers it and the token's identity), and drops the credential. Only
   then, with the caller known, it refuses a body that is a JSON array (`Controller\BatchRefusal`: R22),
   so that one audit row never stands for N calls.
3. **`Service\Server\MCPService::run()`** builds the MCP server for the request: it takes the
   elements `Api\MCPRegistry` holds, the core ones from `Core\CoreExtensions` and a pack's from
   its `iMCPServiceProvider`, and leaves out those the operator disabled or the caller's
   `AccessPolicy` does not serve. The server has no session store (`mcp/sdk` 0.10): the transport
   serves a handshake-era client without sessions, issues no `Mcp-Session-Id`, and answers `GET` and
   `DELETE` with `405`; around it sit the SDK's CORS and DNS-rebinding middleware and
   `NoSessionTeardownMiddleware`.
4. The server hands the call to a **`Core`** tool, or to a pack's tool extending `Api\AbstractMCPTool`.
   The tool states its own security checks in its own source
   ([ADR 0014](adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).
5. The tool asks **`Service\Access\ObjectAccess::Current()`** whether the caller may see or
   change the object. That is `ObjectAccess` itself, the console's rules through `UserRights`,
   or `PortalAccess` when the request entered portal mode; with nothing entered in portal mode
   it refuses rather than answering as the console.
6. A read goes through `Service\Read` (`ObjectQuery`, `ObjectSerializer`); a write through
   `Service\Write\DryRun` and the write classes beside it, which check each value, simulates by default and applies the
   change only when asked. Both ask `Service\Rights` what is excluded, secret or barred
   (`ExclusionPolicy`, `SecretPolicy`, `AccessGrants`).
7. `Controller\MCPResponse` builds the answer as a `PreparedAnswer` and writes nothing; `Controller\CallLog`
   records the audit row from it, and only then the controller writes the answer
   (`PreparedAnswer::Emit()`), so a client that hangs up cannot leave a committed write with no row.
   The row's summaries come from `Service\Audit` (`ChangeSummary`, `ReadSummary`). Later,
   iTop's cron calls `Hook\AuditHousekeeping`, which applies `Service\Audit\AuditRetention`.
8. **`Service\Server\RequestScope::Close()`** forgets every per-request slot, whichever way the
   request ended: the controller calls it in a `finally`, after the audit row, as the audit task
   does and a test's teardown. The state stays static, as iTop's helpers keep theirs;
   `RequestStateTest` fails for a static property that `Close()` does not clear and that is not
   listed as registration for the life of the process.

### Which test holds what

- **The order** is `LayerDependencyTest` (`tests/php-unit-tests/Unit/`). It reads each file's
  imports and same-namespace references from the PHP tokens and fails on a class importing a
  layer above its own. Its baseline of accepted violations is empty, and an entry is removed
  in the commit that fixes it.
- **The `@api` surface** ([ADR 0016](adr/0016-what-the-core-tools-use-is-public.md)) is
  `PublicSurfaceTest`: a class carries `@api` under `src/Api/`, when an element under `src/Core/`
  depends on it, or when a public signature of one of those names it as a type; every other class
  says `@internal`. The test fails when the surface and the elements' dependencies disagree, and
  [doc/extending.md](extending.md) lists what a pack may call.
- **A tool's security checks** (ADR 0014: the barrier, the change-log reservation, the gate order of the
  controller, the policies before every value conversion) are contract tests that read PHP tokens through
  `Support\SourceCalls`, resolving `X::m(` through the file's `use` lines, so a comment or a string that
  names a call does not count and a rename needs no edit.
- **The order of a request** (the gate list, the audit row written before the answer, the session ended
  on every path) is `RequestPipelineOrderTest`; the token-lifetime gate's own calls are
  `ConsoleTokenLifetimeTest`.
- **The version** is `ModuleMetadataTest`; the tool packs' contract is `Api\Testing\ElementContract`.

## Troubleshooting: where a request stops

Five flowcharts for whoever has a client reporting an error and has to find which step said it.
Each stop is a red box with a number; the table under the diagram gives, for that number, what the
client sees, the class and method that produced it, and what the operator finds in `log/error.log`.
The order of the gates is `Controller\MCPController::GATES` and the reason for it is on
`Controller\Gate\iGate`; the folders the
classes live in are in [Inside the module](#inside-the-module--the-folders-and-their-order); this
section does not repeat either. The texts are copied from the source of this branch, and
the source wins where they differ. Names carry no namespace: `Controller\Gate\LoginGate` is written
`LoginGate`, and the folder is in the first column of the list under
[How one request flows](#how-one-request-flows).

A refusal from a gate is **not** a JSON-RPC error. It is a plain JSON body
`{"code": 1, "message": "…"}` with the HTTP status in the table
(`MCPResponse::PrepareException`, `MCPController::buildErrorResult`), and a `401`
adds `WWW-Authenticate: Bearer realm="iTop MCP"`, with `error="invalid_token"` and
`resource_metadata="…"` where the table says so. Everything from R15 on is the MCP SDK's own
JSON-RPC, or a tool's result; R22, the refusal of a batch, is the controller's own and is
JSON-RPC-shaped.

### 1. The request path

```mermaid
flowchart TD
  start(["HTTP request to the module's index.php<br/>MCPController::handleRequest"])
  g1{"PreflightGate<br/>OPTIONS with an Origin?"}
  g2{"HostIsServedGate<br/>Origin host, else Host,<br/>in mcp_allowed_hosts?"}
  g3{"BodyIsJsonGate<br/>a POST carries JSON?"}
  g4{"CredentialPresentedGate<br/>a bearer, a well-formed Basic,<br/>Auth-Token or login?"}
  g5{"TokenNotAParameterGate<br/>token in the URL?"}
  g6{"LoginGate<br/>LoginWebPage::DoLogin"}
  adm{"PortalAdmission::Admit<br/>a portal-only user"}
  g7{"McpProfileGate<br/>holds an mcp_allowed_profiles profile?"}
  g8{"TokenLoginAccountedForGate<br/>login mode matches a token?"}
  g9{"TokenAudienceGate<br/>token granted for this URL?"}
  g10{"ConsoleTokenLifetimeGate<br/>console token within mcp_token_max_days?<br/>0 means not asked"}
  pol["ServedElements::AccessPolicyOfCurrentRequest<br/>capabilities, read-only, token scopes"]
  mal{"AccessPolicy::SettingsAreMalformed<br/>capabilities, toolsets or exclusions?"}
  bat{"BatchRefusal::IsBatch<br/>body is a JSON array?"}
  run["MCPService::run<br/>builds the server from the registry"]
  sdk{"SDK transport<br/>method, body, JSON-RPC"}
  look{"tools/call<br/>tool served to this caller?"}
  val{"arguments match<br/>the tool's input schema?"}
  tool["the tool runs<br/>ToolCallException or a result"]
  ok(["200: result<br/>or isError result"])

  pre204(["R1: 204 and CORS headers<br/>MCPResponse::EmitPreflight"])
  r2["R2: 403"]:::stop
  r3["R3: 415"]:::stop
  r4["R4: 401 no credential"]:::stop
  r5["R5: 401 token in the URL"]:::stop
  r6["R6: 401 login refused"]:::stop
  r7["R7: 401 no MCP profile"]:::stop
  r8["R7 for a portal user, R8 to R11"]:::stop
  r12["R12: 401 token not accounted for"]:::stop
  r13["R13: 401 wrong URL for the token"]:::stop
  r21["R21: 401 console token lives too long"]:::stop
  r22["R22: 400 batch refused"]:::stop
  r15["R15 to R17: JSON-RPC or SDK error"]:::stop
  r18["R18: 200 isError, see diagram 2"]:::stop
  r19["R19: -32603, R20: 500"]:::stop

  start --> g1
  g1 -- yes --> pre204
  g1 -- no --> g2
  g2 -- no --> r2
  g2 -- yes --> g3
  g3 -- no --> r3
  g3 -- yes --> g4
  g4 -- no --> r4
  g4 -- yes --> g5
  g5 -- yes --> r5
  g5 -- no --> g6
  g6 -- refused --> r6
  g6 -- "no console access" --> adm
  adm -- "refused" --> r8
  adm -- "admitted: RequestScope::EnterPortal" --> g7
  g6 -- "console login ok" --> g7
  g7 -- no --> r7
  g7 -- yes --> g8
  g8 -- no --> r12
  g8 -- yes --> g9
  g9 -- no --> r13
  g9 -- yes --> g10
  g10 -- no --> r21
  g10 -- yes --> pol
  pol --> mal
  mal -- "yes: AccessPolicy::Nothing, nothing is served (R14)" --> bat
  mal -- no --> bat
  bat -- yes --> r22
  bat -- no --> run
  run --> sdk
  sdk -- "refused" --> r15
  sdk -- "accepted" --> look
  look -- no --> r15
  look -- yes --> val
  val -- no --> r15
  val -- yes --> tool
  tool -- "ToolCallException" --> r18
  tool -- "any other exception" --> r19
  tool -- "result" --> ok

  classDef stop fill:#fde8e8,stroke:#b42318,color:#7a1a12
```

Where the diagram says "refused", the row is in the table. A row carries the number of the box it
belongs to, so a client's symptom is found by the text or the status in the first column.

| # | The client sees | At step | Produced by |
|---|---|---|---|
| R1 | `204`, CORS headers, no body. Not a refusal: the browser's preflight | `PreflightGate` | `PreflightGate::Check` → `MCPResponse::EmitPreflight` |
| R2 | `403`, `{"code": 2, "message": "This host or origin is not served by the MCP endpoint."}`. Log: *Refused an MCP request: neither its Origin (…) nor its Host (…) is in 'mcp_allowed_hosts'. Set that module parameter to the hostname this instance is served under.* The name that was refused is only in the log | `HostIsServedGate` | `HostIsServedGate::Check` (`MCPHttp::IsAllowedHost`, `Settings::GetAllowedHosts`); status by `MCPController::buildErrorResult` |
| R3 | `415`, code `2`, *A POST to the MCP endpoint must carry Content-Type: application/json.* | `BodyIsJsonGate` | `BodyIsJsonGate::Check` (`MCPHttp::IsJsonMediaType`) |
| R4 | `401`, code `1`, *No credential was sent. The MCP endpoint needs one on every request: a bearer token in the Authorization header, an Auth-Token header, or a login. A browser session does not count.* An `Authorization` header that is neither a bearer token nor a `Basic` value decoding to `user:password` (`Bearer` alone, `Basic !!!!`) counts as no credential and is answered here, not by iTop's login. The challenge carries `resource_metadata` when an OAuth resource is configured | `CredentialPresentedGate` | `CredentialPresentedGate::Check` (`MCPHttp::CarriesACredential`); challenge by `MCPResponse::BearerChallenge` |
| R5 | `401`, *Remove the auth_token request parameter from the URL and send the request again with the credential in its headers alone. A request carrying that parameter is refused even then: a URL is written to access logs.* It is reached only with a credential in the headers (without one, R4 answers). Log: *Refused an MCP request carrying auth_token as a request parameter.* | `TokenNotAParameterGate` | `TokenNotAParameterGate::Check` (`MCPHttp::CarriesATokenAsAParameter`) |
| R6 | `401` with `error="invalid_token"`: *The token was not accepted: it is unknown, has expired or been revoked, or carries no MCP scope. Refresh it, or connect again.* For a login and password instead of a token: *The login or password was not accepted.* An unexpected iTop answer reads *Unknown authentication error (retCode=…)* | `LoginGate` | `LoginGate::Check` → `AuthRefusal::CreateAuthException` → `AuthRefusal::createWrongCredentialsException` |
| R7 | `401`, *This user is not authorized to use the MCP services. (By default, the profile "Altioo MCP Services User" or "Administrator" is required; the profiles this instance accepts are set by the mcp_allowed_profiles module parameter.)* Log: *Refused an MCP request: '\<user>' holds none of the profiles in 'mcp_allowed_profiles' (…)*, saying when the list is empty | `McpProfileGate`, and `PortalAdmission` for a portal-only user without the profile | `McpProfileGate::Check` (`Settings::IsAccessRestricted`, `AllowedProfiles::UserHasMCPProfile`) → `AuthRefusal::createProfileException` |
| R8 | `401`, *This user has no access to the iTop console. The MCP services serve what the console serves, so a portal-only user cannot reach them - the account needs a profile granting console access in addition to whatever lets it through the MCP gate, or an administrator has to serve its portal in portal mode (the mcp_portals module parameter).* Log: either *the URL names the portal 'x', which '\<user>' may not enter or 'mcp_portals' does not serve*, or *'\<user>' is allowed into none of the portals in 'mcp_portals'* | `LoginGate` → `PortalAdmission`: `mcp_portals` is empty, `portal_id` names a portal the user may not enter or the setting does not serve, or no portal fits | `PortalAdmission::Admit` (`PortalMode::Choose`, reason `PortalMode::REFUSED_NO_SERVED_PORTAL`) → `AuthRefusal::createNoConsoleAccessException`; audit row by `CallLog::AuditAdmissionRefusal` |
| R9 | `401`, *A user without console access is served with a token only. Send it in the Authorization header (Bearer) or the Auth-Token header.* | `PortalAdmission`, a portal-only user who did not log in with a token | `PortalAdmission::Admit`, reason `PortalMode::REFUSED_NOT_A_TOKEN` |
| R10 | `401`, *In portal mode a token must expire within N days. Ask for a personal token with an expiry date no later than YYYY-MM-DD, or set one on this token.* Log names `mcp_portal_token_max_days` | `PortalAdmission`, token without an expiry or too far off | `PortalAdmission::Admit`, reason `PortalMode::REFUSED_TOKEN_UNBOUNDED` (`PortalMode::TokenIsBounded`, `Settings::GetPortalTokenMaxDays`) |
| R11 | `401`, *This account is linked to no contact, which an iTop portal requires. Ask an administrator to link it to the person it belongs to.* | `PortalAdmission` | `PortalAdmission::Admit`, reason `PortalMode::REFUSED_NO_CONTACT` |
| R12 | `401`, *Send the token in the Authorization header (Bearer) or the Auth-Token header.* Log: *iTop logged it in under login mode '…' with a token this module was not shown, so the token's scopes could not be applied.* | `TokenLoginAccountedForGate` | `TokenLoginAccountedForGate::Check` (`TokenScopes::LoginIsAccountedFor`) |
| R13 | `401`, *This token was granted for another URL of this endpoint, such as another portal's. Connect again from this URL to consent to it.* Log names the OAuth resource the token was granted for and the URL called ([ADR 0007](adr/0007-the-connection-names-its-portal.md)). Only when altioo-oauth-server is installed | `TokenAudienceGate` | `TokenAudienceGate::Check` (`OAuthResource::CalledEndpointUrl`) |
| R14 | **No error.** The client authenticates, then finds no tools, resources or prompts, and `tools/call` answers as R15. Log, once per request: *Itop configuration parameter for exclusions: … Nothing is served to anyone until it is corrected.* (or *Itop configuration parameter 'mcp_capabilities' should be an array instead of …. Nothing is served until it is corrected.*, and the same for `mcp_enabled_toolsets`). This is how a setting that cannot be honoured stops the endpoint ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 2) | `ServedElements::AccessPolicyOfCurrentRequest` | `AccessPolicy::SettingsAreMalformed` (`Settings::AccessListsAreMalformed`, `ExclusionPolicy::IsMalformed`) → `AccessPolicy::Nothing`; the log line by `ExclusionPolicy::state` |
| R15 | JSON-RPC `-32602`, *Tool not found: "name".* The tool is unregistered, or hidden from this caller: in portal mode, not `PortalAware` or a pack's element the operator did not list in `mcp_portal_extensions` ([ADR 0017](adr/0017-a-pack-element-may-serve-the-portal-when-the-operator-lists-it.md)), a toolset or grade the policy or token does not serve, an `MCP-advisory` credential and a pack's tool that is not read-only ([ADR 0022](adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md)), named in the disabled list, a console account no class lets past the rights a write tool asks ([ADR 0028](adr/0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md)), or a required profile the caller lacks. Also `-32602` *Invalid parameters for tool 'name': …* for an argument the input schema refuses | `MCPService::registerTools` leaves it out; the SDK answers | `ServedElements::isHidden`; `Mcp\Server\Handler\Request\CallToolHandler::handle` (in `vendor/mcp/sdk`) |
| R16 | The SDK's own transport answers: `-32700` parse error (HTTP `400` on the stateless leg), `405` *Method Not Allowed* with `Allow: POST, OPTIONS` for a GET (the endpoint keeps no session, so the SDK serves it sessionless, since 0.10) and for a DELETE, which `NoSessionTeardownMiddleware` answers before the transport, `413` for a body over the limit, `400` for malformed JSON or a header that does not match the body (`-32020`). The SDK refuses a JSON array (a batch) too, `400` and `-32600`, but the controller's own refusal, R22, comes first and is the one a client reads. | the SDK transport | `MCPService::run`, `MCPService::middleware`, `NoSessionTeardownMiddleware`; `Mcp\Server\Transport\StreamableHttpTransport` (in `vendor/mcp/sdk`) |
| R17 | `403`, `Content-Type: text/plain`, body *Forbidden: Invalid Host header.* or *Forbidden: Invalid Origin header.* Not skipped unless `mcp_allowed_hosts` holds `*` | the SDK's `DnsRebindingProtectionMiddleware`, a second check after `HostIsServedGate` | `MCPService::middleware`; `Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware` (in `vendor/mcp/sdk`) |
| R18 | HTTP `200`, JSON-RPC success, `result.isError: true`, the tool's own text. The audit row says only *The tool refused the call*; the text is kept at `log_mcp_level` `debug` | the tool | A tool throws `Api\ToolRefusal::Because()`, which returns the SDK's `Mcp\Server\Exception\ToolCallException` ([ADR 0024](adr/0024-the-pack-contract-names-this-modules-exceptions.md)); the audit row is made by `MCPResponse::buildResultFromBody`. For `core_object_get` see [diagram 2](#2-what-core_object_get-checks) |
| R19 | JSON-RPC `-32603`, *Error while executing tool* | the tool: an exception that is not a `ToolCallException`, which is a bug in the tool | `CallToolHandler::handle` (in `vendor/mcp/sdk`) |
| R20 | HTTP `500`, `{"code": 100, "message": "The MCP request could not be completed. Server log reference: <ref>"}`. Log: *[\<ref>] Unhandled <Class>: …*. An unexpected failure before or after the SDK answered | `MCPController::serve`, the `catch (Throwable)` | `MCPController::buildErrorResult`, `ErrorReport::NewReference`, `MCPResponse::PrepareException` |
| R21 | `401`, code `1`, and **no** `error="invalid_token"`: a refresh would not help. *A token must expire within N days. Ask for a personal token with an expiry date no later than YYYY-MM-DD, or set one on this token.* · for an application token, which has no expiry: *An application token has no expiry date, so it cannot be used while tokens must expire within N days. Ask for a personal token with an expiry date no later than YYYY-MM-DD.* · for a malformed `mcp_token_max_days`: *Tokens are refused until an administrator corrects this endpoint's token lifetime setting.* Log names the account and `mcp_token_max_days`. Only for a console-mode request logged in with a token, and only when the setting is not `0`, its default ([ADR 0020](adr/0020-an-operator-can-bound-how-long-a-console-token-lives.md)); portal mode has R10 | `ConsoleTokenLifetimeGate` | `ConsoleTokenLifetimeGate::Check` (`Settings::GetTokenMaxDays`, `PortalMode::TokenIsBounded`, `PresentedToken::Expiration`, `PresentedToken::CanExpire`) |
| R22 | HTTP `400` with a **JSON-RPC** body, `{"jsonrpc": "2.0", "id": null, "error": {"code": -32600, "message": "Batch requests are not accepted. Send one JSON-RPC request per HTTP request."}}`, not the plain shape of the gates. One audit row, method `batch`, always audited. Only for a caller that passed every gate: an unauthenticated batch is R4 to R13 | the controller, after the policy is decided and before `MCPService::run` | `BatchRefusal::IsBatch` → `BatchRefusal::Refuse` → `MCPResponse::PrepareBatchRefusal`; the row by `CallLog::LogIfConfigured` |

Two things the diagram cannot show:

- **R2 and R17 are two host checks** on the same `mcp_allowed_hosts`, with different rules, so a request
  that passes the first can still fail the second. `HostIsServedGate` looks at the `Origin` host and,
  with none, the `Host`; the SDK's middleware also compares the origin with the host. A `403` whose body
  is plain text, not `{"code": 2, …}`, came from the middleware.
- **Console and portal share the path as far as `LoginGate`.** Only a user the console refuses for lack of console
  access (`LoginWebPage::EXIT_CODE_PORTALUSERNOTAUTHORIZED`) is sent to `PortalAdmission`; a console
  user never reaches it. What changes after it is the object access every tool asks
  (`ObjectAccess::Current`), which diagram 2 follows.

### 2. What `core_object_get` checks

[ADR 0014](adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md) keeps the checks in the
tool's own source, so every branch below starts at `Core\Tools\ObjectGet::execute`, in the order it
makes them. The settings behind the exclusion boxes are in
[ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md) and
[ADR 0013](adr/0013-an-exempt-profile-is-served-what-is-excluded.md). Portal mode is
[ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md): the same tool with
`PortalAccess` in place of `ObjectAccess`.

```mermaid
flowchart TD
  arg(["tools/call core_object_get<br/>class, id, output_fields"])
  ex{"account holds an<br/>mcp_exclusion_exempt_profiles profile<br/>and is not in portal mode?"}
  lift["exclusions lifted for this call<br/>ExclusionPolicy::state"]
  keep["exclusions apply<br/>a token scope, a client name,<br/>an OAuth client or a portal user<br/>never lifts them"]
  c1{"ExclusionPolicy::Serves<br/>class known and not excluded?"}
  c2{"ChangeLogReservation::IsReserved<br/>the change log?"}
  c3{"UserRights::IsActionAllowed<br/>read the class?"}
  c4{"ObjectAccess::Current<br/>portal access set?"}
  mode{"which mode?"}
  oc{"ObjectAccess::Readable<br/>console rules"}
  op{"PortalAccess::Readable<br/>the portal's read scope"}
  oex{"object of an excluded class,<br/>or filed under one?"}
  fl{"output_fields<br/>fieldsOf"}
  fc["console: every attribute,<br/>or the ones named"]
  fp["portal: the fields of the<br/>view form for this object"]
  ser["ObjectSerializer::Serialize"]
  drop1["attribute excluded, or a key or link set typed<br/>on the parent of an excluded class:<br/>left out, no trace"]
  drop2["attribute the account may not read:<br/>left out, no trace"]
  drop3["attribute this object's own form hides:<br/>left out, no trace: FormHiding::HiddenOn"]
  drop4["name or field of a key's target the<br/>caller may not read: left out, no trace"]
  mask["sensitive attribute:<br/>shown as *****"]
  cust["custom fields: only what the handler's form<br/>shows this user: CustomFieldsView::Of"]
  lnk["link set, portal mode: only the rows whose remote<br/>object is in the read scope, only the columns<br/>the portal lists: LinkedRows::Of"]
  lnc["link set, console: without the children whose form<br/>hides their key to this object, and without the columns<br/>a read of the row leaves out: StoredValue::OfLinkSet"]
  aud["audit block<br/>console only"]
  rt["rights and stimuli<br/>for this object, now"]
  ext["Extras<br/>portal: attachments,<br/>may_attach, settable_fields"]
  unt["untrusted_text marker"]
  out(["200: requested_class, class, object"])

  s1["S1"]:::stop
  s2["S2"]:::stop
  s3["S3"]:::stop
  s4["S4"]:::stop
  s5["S5"]:::stop
  s6["S6"]:::stop

  arg --> ex
  ex -- yes --> lift
  ex -- no --> keep
  lift --> c1
  keep --> c1
  c1 -- no --> s1
  c1 -- yes --> c2
  c2 -- yes --> s2
  c2 -- no --> c3
  c3 -- no --> s1
  c3 -- yes --> c4
  c4 -- no --> s3
  c4 -- yes --> mode
  mode -- console --> oc
  mode -- portal --> op
  oc --> oex
  oex -- yes --> s4
  oc -- "no right, or no such object" --> s4
  op -- "outside the scope, or no such object" --> s4
  op -- "in scope" --> oex
  oex -- no --> fl
  fl -- "console" --> fc
  fl -- "portal" --> fp
  fc -- "unknown or excluded code named" --> s5
  fp -- "code not on the form named" --> s5
  fc --> ser
  fp --> ser
  ser --> drop1
  ser --> drop2
  ser --> drop3
  ser --> drop4
  ser --> mask
  ser --> cust
  ser --> lnk
  ser --> lnc
  ser --> aud
  aud --> rt
  rt --> ext
  ext --> unt
  unt --> out
  op -- "portal could not be read" --> s6
  fp -- "form could not be read" --> s6

  classDef stop fill:#fde8e8,stroke:#b42318,color:#7a1a12
```

Every refusal here is `HTTP 200` with `result.isError: true` and the text below as the tool's text
(R18 above). The **same sentence** answers an unknown class, an excluded class and a class the
account may not read, and the same *Object … not found.* answers a missing object, one the caller
may not see, one of an excluded class and one outside the portal's scope. That is deliberate: an
answer that differed would say which classes and objects exist
([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md), "Excluded is absent").

| # | The client sees | Step | Produced by |
|---|---|---|---|
| S1 | Console: *Unknown class 'X': either this datamodel has no such class, or this account may not read it. iTop reserves its rights model, its credentials and its automation for administrators, so if you named one of those, no profile you can be granted changes this. core_class_list shows the classes you can reach.* Portal: *Unknown class 'X': the portal does not offer it. core_class_list shows the classes it offers you.* A value that is not shaped like a class name gets *That is not a class name: a class name is letters, digits and underscores, and does not start with a digit. …* | class unknown or **excluded** (`ExclusionPolicy::Serves`), or the account has no read right on the class (`UserRights::IsActionAllowed`) | `ObjectGet::execute`; text by `ClassRefusal::Unreadable`; exclusion by `ExclusionPolicy::Serves` → `ExclusionPolicy::ExcludesClass` |
| S2 | *Class 'X' is the change log, which is served by core_object_history only.* | the change log classes | `ObjectGet::execute`; `ChangeLogReservation::IsReserved`, text `ChangeLogReservation::RESERVED_REFUSAL` |
| S3 | *This request is in portal mode, but its portal access was never set: nothing is served.* A request in portal mode refuses rather than answers by the console's rules | no portal access for a portal request | `ObjectAccess::Current` (as `MCPPortalException`, turned into the tool's text by `AbstractMCPTool::portalRefusal`) |
| S4 | *Object X::id not found.* Whatever the reason: no such object, no read right on this object, a subclass the caller may not read, an object of an excluded class or one filed under one (an `Attachment` whose host is excluded), outside the portal's read scope, or the change log | the object gate, before the object is read | console `ObjectAccess::Readable` (`UserRights::IsActionAllowed`, `ExclusionPolicy::ExcludesClass`, `ExclusionSearches::IsFiledUnderExcluded`); portal `PortalAccess::Readable` (`ChangeLogReservation::IsReserved`, then `PortalPolicy::Readable`); message thrown in `ObjectGet::execute` |
| S5 | *Unknown attribute 'code' on class 'C'. Call core_class_schema for the attribute codes of the class.* (plural for several). For a code that is excluded, not on the portal's form, or not an attribute at all, the text is the same | `output_fields`, or `core_class_schema`'s `attributes`, names something the caller cannot have | console `OutputFields::ParseFieldList` (`ExclusionPolicy::ExcludesAttribute`), `DatamodelReader::requestedAttributes`; portal `ObjectGet::fieldsOf`; text by `OutputFields::UnknownAttributes` |
| S6 | *Could not read portal '\<id>'* or *Could not read the '\<mode>' form of C in portal '\<id>'*, followed by *Server log reference: \<ref>* and a pointer to the audit row. The log has the cause. [ADR 0001](adr/0001-portal-mode-bricks-bound-discovery.md): a portal that cannot be read serves nothing, never the scopes alone | portal configuration | `PortalLoader`, `PortalForms::Fields`, `PortalPolicy`, through `ErrorReport::OpaqueFailure`; `AbstractMCPTool::portalRefusal` |
| S7 | *The filter on 'f' takes one of its values, by code or label: new (New), … .* Past 100 values it says how many instead. A portal tab made of a value gets *This list has no such tab.* before it. The value sent is not quoted | a filter on an attribute with a list of values names none of them; an excluded class is not one of them | `AttributeDescription::FilterRefusal`, thrown by `ObjectSearchByClass`, `ObjectCount` and `PortalRows::TabQuery` |

What a successful answer leaves out or adds, with no error and no marker in the answer:

| In the answer | Rule | Produced by |
|---|---|---|
| An excluded attribute is **absent**, for a named field list as for "all" | [ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md) | `ObjectSerializer::Serialize` → `ExclusionPolicy::ExcludesAttribute` |
| An attribute the account may not read is absent; one graded "depends" is asked again on this object | iTop's `UserRights` | `ObjectSerializer::MayReadAttribute` |
| An attribute **the object's own form hides**, by its lifecycle state or its class's PHP, is absent from that object, in both modes: a new request's agent | [ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 3 | `ObjectSerializer::MayReadAttribute` → `FormHiding::HiddenOn` |
| A key's `_friendlyname` and every other field taken through a key are absent where the caller may not read the object the key points at, in both modes | [ADR 0030](adr/0030-a-keys-label-is-served-only-where-its-target-is-readable.md) | `ObjectSerializer::MayReadAttribute` → `ObjectSerializer::NamesUnreadableTarget` (`TargetReadable`) |
| A custom-fields attribute shows only the fields its handler's form shows this user, and nothing when that form cannot be built | [ADR 0029](adr/0029-a-custom-fields-attribute-is-served-through-its-handlers-form.md) | `ObjectSerializer::Value` → `CustomFieldsView::Of` |
| A sensitive attribute is `*****`, converted before its value is read | password and secret types, and the outbound tokens `AccessGrantFamilies` names | `ObjectSerializer::Value`, `ObjectSerializer::IsSensitive` (`AccessGrantFamilies::IsOutboundSecret`) |
| **Portal: a link set shows only the rows the portal shows**, with the columns the portal lists for the remote class; the total counts the rows shown, never those hidden. Console: the datamodel's own set, without the children of a 1-n set whose form hides their key to this object, and without the columns a read of the row itself leaves out (ADR 0004, Amendments 3 and 5). The same holds wherever a write or `core_portal_list` reports a link set | [ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md) | `ObjectSerializer::Value` → `LinkedRows::Of` → `PortalAccess::LinkedRows`; console `StoredValue::OfLinkSet`, `StoredValue::IsListed` |
| An excluded class is not among the allowed values of an attribute that holds class names (`AttributeClass`, `AttributeFinalClass`): the schema (`core_class_schema`), the filter value check of the search and the count, and the portal's field description leave it out, and a value naming it is refused as one the datamodel does not have | [ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md) | `AttributeDescription::ServedValues` → `ExclusionPolicy::ExcludesClass` |
| Console: every attribute the above leaves. **Portal: only the fields the portal's view form shows for this object**, with the friendly name of an external key | the portal's form bounds what its user reads ([ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md)); of the console's form, a read follows only what it hides | `ObjectAccess::VisibleFields` (`null`: all); `PortalAccess::VisibleFields` (`PortalPolicy::Fields`, `PortalAccess::Shown`) |
| `audit`: created and last changed, by whom. Not in portal mode | | `ObjectAccess::Attribution`; `PortalAccess::Attribution` answers `null` |
| `rights` and `stimuli`: what may be done to *this* object now. In portal mode every gate but `modify` is `no`, `modify` needs the portal's write scope and a connection served a tool that changes an object, and the stimuli are the portal's. A connection served no tool that changes an object gets no `stimuli`, `settable_fields` or `may_attach` | | `ObjectAccess::RightsOn`, `StimuliOn`; `PortalAccess::RightsOn`, `StimuliOn`; `ServedAccess::ServesWrites` |
| `attachments`, `may_attach`, `settable_fields`. Portal only; the console lists `Attachment` objects through `core_object_search_by_class` | [ADR 0011](adr/0011-portal-mode-reads-and-adds-attachments.md) | `ObjectAccess::Extras` (empty); `PortalAccess::Extras` → `PortalAccess::AttachmentsOf` |
| `untrusted_text`: which text came from outside the organisation | | `UntrustedMarker::UntrustedText` |

The exemption (box at the top) is decided from the account that authenticated, outside portal mode
(`ExclusionSettings::holdsOneOf`, called from `ExclusionPolicy::state`); with it, `state()` hands
back empty lists, so `ExcludesClass` and `ExcludesAttribute` answer no and the rest of the path is
unchanged. The call is marked on its audit row (`CallLog::LogIfConfigured`, column `exempt`).

### 3. What the write tools check

`core_object_update`, `core_object_create` and `core_object_apply_stimulus` make the same checks
in nearly the same order, each in its own source
([ADR 0014](adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md)), so they are one
chart; the box says where one of them differs. A field is held to the **console's form** in the
object's state ([ADR 0004](adr/0004-writes-follow-the-console-form.md)) and, in portal mode, to the
**portal's form** as well
([ADR 0005](adr/0005-portal-mode-writes-follow-the-portal-form.md)); the schema `core_class_schema`
returns is not the test. The tools are served in both modes
([ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md)). `core_object_delete` and the bulk
tools are not `PortalAware`, so portal mode does not serve them (R15). The bulk tools run the same
validator (`WriteValues::Validated`) and ask the same write cap (W22), once for the whole call.

```mermaid
flowchart TD
  inv(["tools/call<br/>core_object_update, _create or _apply_stimulus"])
  hid{"served to this caller?<br/>ServedElements::isHidden"}
  sim["DryRun::Simulated<br/>simulate=true by default,<br/>and forced by an advisory credential"]
  arg{"arguments<br/>id, fields or stimulus present"}
  prep["create, portal mode:<br/>ObjectAccess::Current then Prepared<br/>runs the portal's create action"]
  cls{"class gates<br/>Serves, IsReserved,<br/>RefusalToCreate, AccessGrants::RefusalFor,<br/>read right, and for update and create<br/>AttachmentReservation::IsReserved"}
  env{"environment gates<br/>DBIsReadOnly, IsAbstract,<br/>lifecycle, modify or create right"}
  obj{"update, stimulus: the object<br/>Hides, final class, modify right on it,<br/>IsReadOnly: update asks it after the portal form check,<br/>stimulus before it, with an empty state"}
  mode{"RefusalToChange, RefusalToApply,<br/>RefusalToSet<br/>portal mode only"}
  obs{"update, stimulus<br/>WritePlan::RefuseHiddenObsolete"}
  stim{"stimulus only<br/>transition from this state,<br/>one a person applies,<br/>IsStimulusAllowed"}
  trx{"stimulus only<br/>ExclusionPolicy::RefusalToTransition"}
  keys{"ExclusionPolicy::RefusalToSetKeys<br/>update asks it before IsReadOnly<br/>and the obsolete check"}
  val{"WriteValues::Validated<br/>each field in turn, and the values<br/>in a list's rows: RowValues"}
  reach{"RefusalsForExternalKeys,<br/>RefusalsForReach"}
  mand{"stimulus only<br/>mandatory in the target state?"}
  chk{"DryRun::Check: iTop's CheckToWrite, then<br/>RowChecks::Issues for the rows of a link set<br/>WritePlan::CheckRequested"}
  simq{"simulate?"}
  out1(["200: simulated true,<br/>after, changes, overridden, defaulted,<br/>forced_by_credential, forced_reason"])
  cap{"WriteCap::RefusalFor<br/>1 + the link rows this write touches<br/>mcp_max_writes_per_hour, off by default"}
  chg["ChangeTracking::Explain: origin custom-extension,<br/>userinfo left to iTop, the plain name"]
  wr["DBUpdate, DBInsert<br/>or ApplyStimulus"]
  out2(["200: simulated false,<br/>the same fields, and links_kept in portal mode"])

  w19["W19: Tool not found"]:::stop
  w20["W20: portal create action refused"]:::stop
  w1["W1 to W4, W25"]:::stop
  w5["W5 to W8"]:::stop
  w9["W9 to W11"]:::stop
  w12["W12: portal form or lifecycle"]:::stop
  w13["W13: stimulus not offered"]:::stop
  w14["W14: argument missing"]:::stop
  w15["W15: obsolete"]:::stop
  w16["W16: a field refused"]:::stop
  w17["W17: mandatory missing"]:::stop
  w18["W18: not writable as described"]:::stop
  w26["W26: the target state needs something excluded"]:::stop
  w27["W27: a key that follows something excluded"]:::stop
  w23["W23, W24: the form's mandatory fields"]:::stop
  w22["W22: write cap"]:::stop
  w21["W21: write failed"]:::stop

  inv --> hid
  hid -- no --> w19
  hid -- yes --> sim
  sim --> arg
  arg -- refused --> w14
  arg --> prep
  prep -- "refused" --> w20
  prep --> cls
  cls -- refused --> w1
  cls --> env
  env -- refused --> w5
  env --> obj
  obj -- refused --> w9
  obj --> mode
  mode -- refused --> w12
  mode --> obs
  obs -- refused --> w15
  obs --> stim
  stim -- refused --> w13
  stim --> trx
  trx -- refused --> w26
  trx --> keys
  keys -- refused --> w27
  keys --> val
  val -- refused --> w16
  val --> reach
  reach -- refused --> w16
  reach --> mand
  mand -- missing --> w17
  mand --> chk
  chk -- refused --> w18
  chk -- "create or update: mandatory empty or emptied" --> w23
  chk --> simq
  simq -- yes --> out1
  simq -- no --> cap
  cap -- refused --> w22
  cap --> chg
  chg --> wr
  wr -- failed --> w21
  wr --> out2

  classDef stop fill:#fde8e8,stroke:#b42318,color:#7a1a12
```

Every row is `HTTP 200` with `result.isError: true` and this text (R18), except W19. A tool skips the boxes marked for another. `core_object_apply_stimulus` asks `IsReadOnly` before the portal form check, and `core_object_update` asks `RefusalToSetKeys` before `IsReadOnly`, as their boxes say. Rows that
speak of a class or an object use the same words as diagram 2, so that an excluded class and an
unknown one cannot be told apart.

| # | The client sees | Step | Produced by |
|---|---|---|---|
| W19 | The write tool is **not there**: `tools/list` omits it and a call gets `-32602` *Tool not found: "core_object_update".* No refusal text exists for a read-only instance (`mcp_read_only`), a token without a write grade, a toolset that is not served, or, for a pack's write tool, an `MCP-advisory` credential ([ADR 0022](adr/0022-an-advisory-credential-is-not-served-a-packs-write-tools.md); this module's own write tools are served to it and rehearse). Nor for a console account that no class lets past the rights the tool asks ([ADR 0028](adr/0028-a-write-tool-is-served-only-where-some-class-lets-the-account-use-it.md)) | `ServedElements::isHidden` → `AccessPolicy::allowsTool`, `WriteReach::SomeClassPasses`; the policy is decided by `ServedElements::AccessPolicyOfCurrentRequest` | see R15 |
| – | **Nothing changed and no error:** `simulated: true`. `simulate` defaults to `true`; a token carrying the `MCP-advisory` scope rehearses every write whatever `simulate` says, and the answer then says so with `forced_by_credential: true` and a plain-words `forced_reason` (empty otherwise). The audit row's `simulate` is the effective value, not the one sent | `DryRun::Simulated` (`AccessPolicy::isAdvisory`, `AccessPolicy::FromScopes`, `MCPContext::SCOPE_ADVISORY`); `DryRun::AnnotateForced` through `ToolOutput::StructuredWrite`; `CallLog::effectiveSimulate` | the three `execute()` methods |
| W20 | Create in portal mode: *This connection is offered no create action by the portal, so no new object can be prepared here.* (first, when the portal lists none) · *In portal mode a creation runs one of the portal's create actions: pass action, from core_class_list, and from_id when it starts from an object.* · *The portal offers no such create action. Call core_class_list for the ones it offers.* (the action named is not one of those listed) · *This create action starts from nothing: leave from_id out.* · *This create action starts from a \<kind>: from_id must be one listed by core_portal_list on \<list>.* (the id is not a row of the action's `from_list`, or of a list above it) · *The portal does not let you create what this action creates.* In the console, `action` or `from_id` gives *action and from_id are a portal's create action, and this connection is not served in portal mode: pass class and fields.* | the start of `ObjectCreate::execute` | `ObjectAccess::Prepared`; portal `PortalAccess::Prepared` → `actionOf`, `startingPoint` (`PortalRows::RowOf`, `PortalPolicy::MayCreate`) |
| W1 | The class sentence of S1 (unknown class, **excluded class**, no read right). For update, create and stimulus alike | class gate | `ExclusionPolicy::Serves`, `UserRights::IsActionAllowed`; text `ClassRefusal::Unreadable` |
| W2 | *Class 'X' is the change log, which is served by core_object_history only.* | class gate | `ChangeLogReservation::IsReserved` |
| W3 | Create only: *Creating X is not possible through this channel: a field iTop requires is excluded by 'mcp_excluded_attributes'. Create it in the iTop console.* It does not name the field. A field the first state makes mandatory counts as required | class gate | `ExclusionPolicy::RefusalToCreate` |
| W4 | The access-granting barrier, one text per family, each naming the class: *Class 'X' decides who may reach this endpoint and what they may do with it, so it cannot be written here unless mcp_allow_access_administration is on. …*, *… is a record of something that happened … cannot be written or deleted here at all …*, *… arranges something no tool here can do at all … unless mcp_allow_privilege_escalation is on …*, and the others in `AccessGrantRefusals` | class gate | `AccessGrants::RefusalFor` (texts: `AccessGrantRefusals::*_REFUSAL`) |
| W25 | Update and create: *Class 'Attachment' holds the files attached to objects, and an attachment is not created or changed as an object: add a file to an object with core_object_attach (leave att_code out), and remove one with core_object_delete.* Only the tools this connection is served are named | class gate, after the read right ([ADR 0026](adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 1) | `AttachmentReservation::IsReserved`, text `AttachmentReservation::Refusal` |
| W5 | *The database is in read-only mode, cannot update objects.* (`create objects`, `apply stimulus on objects`) | environment gate | `MetaModel::DBIsReadOnly` in each `execute()` |
| W6 | *Class 'X' is abstract, cannot update.* · *Cannot create an instance of abstract class 'X'.*, followed where the account may create one by *Name one of its subclasses: A, B.* (the first ten, then *, and N more (core_class_list with may=create lists them)*) · *Class 'X' is abstract, cannot apply stimulus.* | environment gate | `MetaModel::IsAbstract`; `ClassCatalog::AbstractCreateRefusal` |
| W7 | Stimulus: *Class 'X' does not have a lifecycle, cannot apply stimulus.* Also said when the **state attribute is excluded** (it is absent, not refused) | environment gate | `ObjectApplyStimulus::execute`, `ExclusionPolicy::ExcludesAttribute` |
| W8 | *Access denied: cannot modify objects of class 'X'.* · *Access denied: cannot create objects of class 'X'.* · on the object: *Access denied: cannot update objects of class 'X'.* · *Access denied: cannot apply stimulus 's' to this object of class 'X'.* | environment gate, then the object | `UserRights::IsActionAllowed`, `UserRights::IsStimulusAllowed` |
| W9 | *Object X::id not found.* No such object, an excluded class or the change log, outside the portal's read scope, or a subclass the caller may not read | object gate | `ObjectAccess::Hides`; `PortalAccess::Hides` (`ChangeLogReservation::IsReserved`, `ExclusionPolicy::ExcludesClass`, `PortalPolicy::Readable`) |
| W10 | *Object X::id is of class 'F'. Rerun the update with the correct final class.* (`apply stimulus`). Said only when F is readable and not excluded; otherwise W9 | object gate | `ObjectUpdate::execute`, `ObjectApplyStimulus::execute` |
| W11 | *Object X::id is in read-only mode, cannot update object.* (`apply stimulus on object`); a stimulus on an object with no state also says *Object X::id is in an invalid state, cannot apply stimulus.* For an update the portal's W12 check is asked first | object gate | `DBObject::IsReadOnly` |
| W12 | Portal mode: *The portal lets you read C id but not change it.* (the object is outside the write scope) · *The portal does not offer 's' on C id in state 'st'. It offers: a, b.* or *It offers none in this state.* · *'f' is not a field the portal's <create, edit or transition> form lets you set. Fields you may set: …* A key that is not an attribute code reads *A key is not a field …*. The console's answer to the same fields is W16 | portal form and lifecycle | `PortalAccess::RefusalToChange`, `RefusalToApply`, `RefusalToSet` (`PortalPolicy::WriteSet`, `PortalPolicy::StimuliOn`, `PortalAccess::Settable`) |
| W13 | Stimulus (W8 for the right): *Invalid stimulus 's' on C::id in state 'st'. Available: a, b.* or *… No transitions available.* · *Stimulus 's' is one iTop applies by itself, so it cannot be applied to C::id. Available: a, b.* (only a `StimulusUserAction` is applied or listed, [ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 6) · *Access denied: cannot apply stimulus …* (W8) | the transition | `ObjectApplyStimulus::execute` (`MetaModel::EnumTransitions`) |
| W26 | Stimulus: *Stimulus 's' cannot be applied through this channel, because the state it leads to requires a field excluded, or following something excluded, by 'mcp_excluded_classes' or 'mcp_excluded_attributes': apply it in the iTop console.* (a portal user: without the last clause). Said for every object, whatever the field holds | after the transition's own checks ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 2) | `ExclusionPolicy::RefusalToTransition` |
| W14 | *Stimulus cannot be empty. Please specify a valid stimulus code.* · *No fields provided for update.* · *Invalid ID. Please specify a valid object ID.* | arguments, the first check after `DryRun::Simulated` | `ObjectUpdate::execute`, `ObjectApplyStimulus::execute` |
| W15 | *This C counts as obsolete (\<condition>) and your account does not show obsolete objects, so it is absent from your own searches. Refused because acting on it is usually a stale id rather than a decision. Pass obsolete_ok=true to update it anyway …* The condition is plain OQL, and left out whole (with its brackets) when it reads an attribute the operator excluded or one that cannot be resolved; `core_set_obsolete_data` is named only where it is served. Update, delete and the state change refuse the call, after the portal's own refusals; a bulk call fails that row, in a shorter wording (`obsolete_ok` on all of them, 2.2.0) | obsolescence | `WritePlan::RefuseHiddenObsolete`, `WritePlan::HiddenObsoleteRefusal` |
| W27 | *'f' cannot be set through this channel, because the values it accepts follow something excluded by 'mcp_excluded_classes' or 'mcp_excluded_attributes': set it in the iTop console.* (a portal user: without the last clause) | before any value is looked at: a key whose allowed-values query reads an excluded class or attribute, or `:this->` one, is refused whatever the value ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md), Amendment 6) | `ExclusionPolicy::RefusalToSetKeys` (asked by `ObjectCreate`, `ObjectUpdate`, both bulk tools, `ObjectApplyStimulus`), `ExclusionSearches::FilterReadsExcluded` |
| W16 | *Failed to update due to fields : \<issue>, …* (`create`; `Failed to apply stimulus due to fields : {json}`; `… due to setting fields : …`). The issues are in the next table | each field | `WriteValues::Validated`, then `EditPolicy::RefusalsForExternalKeys` and `ObjectAccess::RefusalsForReach` (portal: `PortalAccess::RefusalsForReach`) |
| W17 | Stimulus: *Missing mandatory attribute(s) for applying stimulus 's': a, b.* or *Stimulus 's' cannot be applied: the transition requires mandatory attribute(s) this call cannot set: a (write access denied for this user), 1 attribute this account may not read … Retrying will not help …*. What is asked is the target state's mandatory flags and the ones the transition sets on itself, merged as the console's form reads them; in portal mode also the case log its transition form flags must-change (`public_log` on a stock reopen), asked for a new entry whatever the log holds | the transition's mandatory list (`MetaModel::GetTransitionAttributes()`), narrowed by the mode (`MandatoryForStimulus`, `MustChangeForStimulus`); an attribute the account may not read is counted, never named | `ObjectApplyStimulus::execute`, `whyItCannotBeSet`, `missingMandatoryMessage` |
| W18 | *C::id cannot be written as described: <iTop's issues>* (`A C cannot be written …` for a create), the issues without those about excluded attributes. For a row of a link set that is added or changed: *… In 'f', new row n (T): \<issue>* or *changed row \<id>* ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 5). Or *… iTop overwrites this attribute from other attributes, so the value was never stored - but it is not a legal value either …* | iTop's `CheckToWrite`, then the rows of the link sets, then the overwritten fields | `DryRun::Check` (`RowChecks::Issues`; `ExclusionPolicy::WithoutExcluded`; an issue about a document attribute ends at *Wrong format [the file's content is not repeated]*, because iTop quotes the file there); `WritePlan::CheckRequested` |
| W23 | Create: *This C cannot be created as described. Mandatory on a new one and holding no value: a, b. Send them in the fields; core_class_schema says what a create needs.* · *… This account may not write a, mandatory on a new one …* An attribute that is excluded, hidden or read-only in the portal's form, or unreadable is not named. A field allowing a single value is filled in instead | the mandatory fields of the form, after iTop computed its own | `ObjectAccess::MandatoryOn` (portal: `PortalAccess::MandatoryOn`), `EditPolicy::FillOnlyValues`, `EditPolicy::RefusalForMissingMandatory` |
| W24 | Update: *a is mandatory on this C in state 'st', so it cannot be emptied: send another value, or leave it out.* One already empty is not asked for | a mandatory field sent empty | `EditPolicy::MandatoryHeld`, `EditPolicy::RefusalForEmptied` |
| W21 | *Failed to update C::id. The cause is server-side … recorded in the iTop log, and on this call's own audit row, under reference \<ref>.* · *Failed to apply stimulus 's' on C::id.* · a create that was committed and then failed answers with the new id and a `warning` | the write | `ErrorReport::OpaqueFailure` in each `execute()`; `WriteOutcome::CommittedId` for a create |
| W22 | *This credential has reached its write cap of N objects per hour (mcp_max_writes_per_hour); this call would write M more. Room frees up in about K minutes. Dry runs are not affected.* · *This call would write N objects, more than the cap of C per hour on this credential (mcp_max_writes_per_hour). Write fewer, or ask your administrator.* · when the cap cannot be honoured every write is refused and no read is: *Writes are refused: 'mcp_max_writes_per_hour' is not a non-negative integer. …* · *… is set and this instance cannot count writes now. …* A portal user reads the same without the setting's name. Off by default (`0`). It counts objects, not calls: the object and every link row the write adds, changes or removes ([ADR 0019](adr/0019-an-operator-can-cap-committed-writes-per-credential.md)). The bulk tools ask the same cap once for the whole call; `core_object_bulk_update` asks for `ids × (1 + the link entries it sends) + the rows the link sets it names hold now`, so `contacts_list: []` on N tickets counts the rows it removes, as an upper bound whose refusal adds that splitting the call helps (`WriteCap::UPPER_BOUND_NOTE`), and a link set that cannot be counted refuses the call: *Writes are refused: the link rows this call could remove cannot be counted now. Reads are not affected. Ask your administrator.* | after the rehearsal branch, before the write | `WriteCap::RefusalFor` (`WriteCap::Decide`, `WriteCap::LinkRowsOf`; for a bulk update `WriteCap::LinkEntriesIn`, `WriteCap::LinkRowsHeldBy`), called in each `execute()` |

The field issues behind W16, in the order `WriteValues::Validated` asks them. The first that fires is
the one reported for that field:

| The issue reads | Meaning | Produced by |
|---|---|---|
| *Unknown attribute 'f' on class 'C'.* | not an attribute, or **excluded** | `ExclusionPolicy::ExcludesAttribute` |
| *Write access denied on attribute 'f'.* · *Attribute 'f' is not writable.* | `UserRights`, then the datamodel | `UserRights::IsActionAllowedOnAttribute` |
| *Attribute 'f' is the lifecycle state of C. …* (a new object starts in its initial state; an existing one changes through `core_object_apply_stimulus`) | ADR 0004 | `EditPolicy::RefusalFor` (`stateRefusal`) |
| *Attribute 'f' is not editable while this C is in state 'st'. …* · *… is not editable when a C is created (initial state 'st'). …* · *… is read-only on this C.* · *… is kept up to date by a synchronisation data source …* | the console form's flags for this state; a stimulus may set what its transition prompts for | `EditPolicy::RefusalFor` (`flagsRefusal`, `isPromptedBy`) |
| *Attribute 'f' is a stopwatch, an SLA timer …* · *Attribute 'f' is a case log: send the new entry as text, or as {"add_item": …}* | stopwatch, case log | `EditPolicy::RefusalFor` (`caseLogRefusal`) |
| *Give 'f' the id of a T, taken from a list the portal shows.* · *'f' links a T the portal does not show you.* · *In the items of 'f', 'k' takes the id of a T …* · *… is not a value 'f' accepts on this C.* (on the console followed by *The datamodel limits it to: …*, unless that query names something excluded) | external key: the target must be readable, and among the allowed values. An OQL string given as the key's value that joins or sub-queries a class the account may not read is refused as a direct `SELECT` of that class is ([ADR 0023](adr/0023-a-query-may-not-join-a-class-the-account-may-not-read.md)), a criteria object is held to what a search is, and a key in a row takes an id only (Amendment 2); a row object that names an excluded or unknown key reads *Unknown attribute 'k' on class 'C'.* | `ExternalKeyPolicy::RefusalFor`, `RefusalForExternalKeyQuery`, `refusalForCriteria`, `refusalInRows`, `RefusalForExcludedKeys`, `EditPolicy::RefusalsForExternalKeys` |
| a mention, a formula or a secret that may not be written: *The value for 'f' is a secret this instance keeps … unless mcp_allow_privilege_escalation is on* | | `MentionPolicy::RefusalFor`, `FormulaPolicy::RefusalFor`, `SecretPolicy::RefusalFor` |
| *Attribute 'f' is not edited from the C it belongs to. …* · *… attaches and detaches existing T objects and creates none …* · *… would remove a stored T and create another in its place …* · *… only accepts additions …* · *… row n sends 'c', which the stored T it stands for does not show …* · *… would delete a stored T and create another to the same object …* · *… this account may not \<verb> T objects.* | a link set follows the console's rules, and a 1-n one never replaces a child by a copy ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 4); a row neither tells nor empties what a read leaves out (Amendment 5); its values are checked later, in W18 | `EditPolicy::RefusalForLinkSet`, `ChildRows::RefusalToReplace`, `UnservedColumns::Keep`, `UnservedColumns::RefusalToRecreate`, `WriteValues::RefusalForDroppedSetValues` |
| *Invalid value for attribute 'f'* followed by a hint | the value does not convert | `ErrorReport::RejectedValue`, `AttributeDescription::ValueHint`, `ChildRows::HintForRefusedRows` |

**What a list's row is held to.** The rules of this table that concern a value (the state, a locked field,
a stopwatch, a case log, a mention, a formula, a secret) are asked of the values inside a list's rows too,
and the refusal starts with *In 'f' (T): …* (`RowValues::RefusalForSent` for what was sent,
`RowValues::RefusalForChanged` for what a row adds or changes). *Attribute 'f' names the object n more than
once …* refuses a repeated link. `RowValues::WithLinksTakenBack` takes back a stored link to an object the account
may not read, only where a row stands for it unchanged ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 7).

**What a link's row leaves alone.** In an n-n list that allows one link per object, a column the row
does not send keeps its stored value, in both modes (`UnservedColumns::Keep`,
[ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 6).

**What a portal write leaves alone.** In portal mode a write to a link set is completed with the rows the
portal hides from the user before it is compared, so it changes what the user can see and keeps the rest,
as the portal's own form does; the answer says so with `links_kept`, generically, never whether any such
row exists. `changes` and `applied` are filtered by what the portal shows
(`PortalAccess::KeepHiddenLinks`, `PortalAccess::Disclosed`, `WriteOutcome::LinksKept`).

**What `changes` leaves out, in both modes.** An excluded attribute, and a field the object's own form hides
([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 5). For a transition, hidden is asked of the state it
leads to, so the agent `ev_assign` sets is shown. A field the account may not read is still named, as `*****`: the write
touches it, and whoever approves the dry run should know (`WriteOutcome::Changes`, `FormHiding::HiddenAfter`).

**The choices at the end of a refusal.** A write refused over a key that is empty or holds a value it does not accept
ends with the first ten objects the key accepts. Nothing is added where `core_object_allowed_values` would
not answer for that field: [diagram 5](#5-core_object_allowed_values-why-is-there-no-list) (`AllowedValues::ChoicesFor`).

**Where the change is attributed.** `ChangeTracking::ForRequest` (called from `MCPService::run`,
before anything can write) and `ChangeTracking::Explain` (called by each tool just before it
writes) both end in `ChangeTracking::apply`, which sets the origin to `custom-extension` and the
track info to `null`. iTop then writes the user's plain name into `CMDBChange.userinfo`
([ADR 0009](adr/0009-the-change-line-is-the-users-plain-name.md)); the tool, the portal and the
caller's `comment` are on the audit row (`CallLog::LogIfConfigured`), never on the change.

**Attachments are not written by these tools.** `core_object_attach` adds one, in both modes, and
there is no tool that deletes one in portal mode, as `core_object_delete` is not served there
([ADR 0011](adr/0011-portal-mode-reads-and-adds-attachments.md)). It makes the same class gates
(`ObjectAttach::target`: `ExclusionPolicy::Serves`, `ChangeLogReservation::IsReserved`,
`AccessGrants::RefusalFor`, the read-only database, *Object X::id not found.*, the modify right and
`IsReadOnly`) and then, in portal mode, `PortalAccess::RefusalToAttach` → `attachRefusal`: *The
portal lets you read C id but not change it.* · *The portal does not take attachments on C.* ·
*The portal takes no attachments on C id in its current state.* · *The portal's edit form for C id
has nothing the user can change now, so it takes no attachment either.* In console mode
`ObjectAttach::asAttachment` asks the attachments module instead: *The attachments of C::id are
read-only in its current state, so no file can be added to it.* (a closed ticket,
[ADR 0026](adr/0026-whoever-may-edit-the-host-may-remove-its-attachment.md), Amendment 5). Reading them is in diagram
2 (`attachments` in the answer) and `core_object_get_document`.

### 4. `core_portal_list`: why is a row missing?

The one tool that exists in portal mode only
([ADR 0006](adr/0006-one-tool-surface-the-portal-is-a-policy.md)): it runs a list the portal shows
the user, as the portal runs it, limited by the scopes. The lists are those of the bricks the user
is granted, read as their stock type when a pack subclasses one
([ADR 0001](adr/0001-portal-mode-bricks-bound-discovery.md),
[ADR 0002](adr/0002-portal-mode-reads-brick-subclasses-as-their-parent.md)). The rows belong to the
user because the **portal's scope** says so, not because this module filters by contact: the module
adds no contact condition, and the scope comes from iTop's own `ScopeValidatorHelper`.

```mermaid
flowchart TD
  inv(["tools/call core_portal_list<br/>list, tab, parent_id, search, limit, offset"])
  av{"portal mode?<br/>AbstractPortalTool::isAvailable"}
  lim{"limit 1 to 100, offset 0 or more<br/>PortalList::execute"}
  pol["PortalPolicy::ForCurrentRequest<br/>the portal is loaded"]
  def{"PortalPolicy::ListDefinition<br/>a list of a granted brick?"}
  rs{"PortalPolicy::ReadSet<br/>class served and readable,<br/>a read scope that can hold a row?"}
  rsv{"AbstractPortalTool::refuseReserved<br/>the change log?"}
  tab{"PortalRows::TabQuery<br/>no tab given: any tab of the list"}
  par{"PortalRows::childrenOf<br/>parent_id in the parent list?"}
  bnd["PortalPolicy::Bounded<br/>the portal's read scope"]
  nar["ExclusionSearches::Narrowed<br/>rows of an excluded subclass dropped"]
  srch{"PortalList::addSearch<br/>every word in the columns shown,<br/>never in a field the row's form hides"}
  page{"ShownSet::Page, limit and offset<br/>a search on a class whose PHP hides fields:<br/>few enough objects to check one by one?"}
  rows["AbstractPortalTool::serialized<br/>ObjectSerializer::Serialize"]
  out(["200: list, total, objects, has_more,<br/>next_offset, tabs with counts"])
  empty(["200: total 0, objects empty,<br/>no error"])

  l0["L0: Tool not found"]:::stop
  l1["L1: no such list"]:::stop
  l2["L2: change log"]:::stop
  l3["L3: no such tab"]:::stop
  l4["L4: not a level with a parent"]:::stop
  l5["L5: search refused"]:::stop
  l6["L6: invalid limit or offset"]:::stop
  l7["L7: too many to check"]:::stop

  inv --> av
  av -- no --> l0
  av -- yes --> lim
  lim -- no --> l6
  lim -- yes --> pol
  pol --> def
  def -- no --> l1
  def -- yes --> rs
  rs -- no --> l1
  rs -- yes --> rsv
  rsv -- yes --> l2
  rsv -- no --> tab
  tab -- "tab unknown" --> l3
  tab -- ok --> par
  par -- "list has no parent" --> l4
  par -- "parent_id not a row of the parent list" --> empty
  par -- ok --> bnd
  bnd -- "no scope" --> empty
  bnd --> nar
  nar --> srch
  srch -- refused --> l5
  srch -- ok --> page
  page -- no --> l7
  page -- yes --> rows
  rows --> out

  classDef stop fill:#fde8e8,stroke:#b42318,color:#7a1a12
```

| # | The client sees | Step | Produced by |
|---|---|---|---|
| L0 | `-32602` *Tool not found: "core_portal_list".* A console connection never has this tool | `isAvailable` is false outside portal mode | `AbstractPortalTool::isAvailable`; see R15 |
| L1 | *The portal offers no such list. Call core_class_list for the lists it offers.* The same words for an **unknown id, a list of another portal, a list of a brick the user is not granted, a list whose class is excluded, or one the user has no read scope or right on** | list lookup | `PortalList::Resolve` → `PortalPolicy::ListDefinition`, `PortalPolicy::ReadSet` (`ExclusionPolicy::Serves`, `UserRights::IsActionAllowed`, `PortalReach::CanHoldAnyOf`); lists built by `PortalBricks::Granted`, `PortalBricks::levels` from `PortalLoader::Load` |
| L2 | *This list is the change log: core_object_history gives the history of one object the portal shows you.* | reserved class | `AbstractPortalTool::refuseReserved` → `ChangeLogReservation::IsReserved` |
| L3 | *This list has no such tab. Call core_class_list for its tabs.* A tab is an id of the brick's own groups, or a value of its `tabs_by` attribute | `tab` | `PortalRows::TabQuery` |
| L4 | *parent_id narrows a browse level below the first, and this list is not one.* | `parent_id` on a list with no parent | `PortalRows::childrenOf` |
| L5 | *This list shows no column a search can look in.* · *A search takes at most 10 words; narrow it, or quote a phrase to match it whole.* | `search` | `PortalList::addSearch` |
| L6 | `-32602` *Invalid parameters for tool 'core_portal_list': …* from the schema; for a direct call *Invalid limit. Please specify a limit between 1 and 100.* · *Invalid offset. Please specify a non-negative offset.* | arguments | the SDK (R15); `PortalList::execute` |
| L7 | *This search matches more than 5000 objects of 'C', whose fields are hidden object by object, and only that many can be checked in one call (mcp_max_objects_checked). Narrow it with a filter.* The number is the setting's | `search` on a class whose PHP decides what its form hides | `ShownSet::Page` → `FormHiding::TooMany` |
| – | The portal could not be read: *Could not read portal '\<id>'* … with a log reference (S6) | portal load | `PortalPolicy::ForCurrentRequest` via `AbstractPortalTool::policy` |
| – | Any other failure: *Failed to run the portal list. The cause is server-side …* with a reference | the query | `ErrorReport::OpaqueFailure` in `PortalList::execute`, `PortalList::Resolve` |

**A `parent_id` outside the parent list, and a list with no read scope, are not errors.** They answer
`total: 0` and an empty `objects`, which is the same answer as a list that is simply empty. That is
deliberate: the portal answers an object it will not show as absent.

#### A row you expected is not in the answer

Work down the table; the first line that fits is the step that dropped it. The tool never says why a
row is missing, because that would say the row exists.

| If… | The row is dropped because | Where to look | Produced by |
|---|---|---|---|
| the list is the wrong one | each list is one brick's query, `oql` in `PortalBricks::Granted`; a ticket the brick's OQL does not match is not in any of its tabs | the portal's brick in the iTop portal configuration; `core_class_list` names the lists | `PortalBricks::Granted`, `PortalRows::ListQuery` |
| no `tab` was passed and the list has tabs | the list is **the union of its tabs**: a row that matches no tab is in none | pass each `tab`, and compare `tabs[].count` with `total` | `PortalRows::ListQuery`, `PortalList::tabsOf` |
| `parent_id` was passed | the row is not a child of that parent, or the parent is not in its own list | list the parent level, then its child | `PortalRows::childrenOf` |
| the row is outside the user's **read scope** | the scope is what makes a list "the user's own" (their tickets, their organisation); the module adds nothing to it and removes nothing from it | the portal's `scopes` for the user's profiles, and the object's caller, organisation or team | `PortalPolicy::Bounded` → `PortalPolicy::ReadSet` (iTop's `ScopeValidatorHelper`) |
| the row's class is **excluded**, or only a **subclass** of the list's class is | an excluded class makes the whole list absent (L1); rows of an excluded subclass are filtered out with no trace | `mcp_excluded_classes` | `ExclusionPolicy::Serves`; `ExclusionSearches::Narrowed` ([ADR 0012](adr/0012-this-channel-can-exclude-classes-and-attributes.md)) |
| the user has no `UserRights` read on the class | the list is absent (L1) | the user's profiles | `PortalPolicy::ReadSet` |
| `search` was passed | every word must appear in a column the list shows (or the friendly name); a word in a column the list does not show matches nothing, nor does one in a field this row's own form hides ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 3) | drop `search`; the columns are the brick's fields, **without the excluded attributes**, and without a name an exclusion reaches (a friendly name made of an excluded part, a key typed on the parent of an excluded class): *This list shows no column a search can look in* can follow from that | `PortalList::addSearch` (`FormHiding::GuardAdded`, `ShownSet::ShowsWords`); `PortalBricks::withoutExcluded` |
| the row exists in the list but not on the page | `limit` defaults to 20 and the order is `id` descending (first column ascending for a browse level) | follow `next_offset` while `has_more` | `PortalList::order`, `PortalList::execute` |
| the row is listed, but `core_object_get` says *Object X::id not found.* | `core_object_get` also asks `UserRights` for this object, which a list does not | the user's rights on that object | `ObjectAccess::Readable` (called by `PortalAccess::Readable`) |

A column of a row is missing for the same kind of reason: the list shows the brick's columns, minus
the excluded attributes, minus those the account may not read or the row's own form hides, with a secret masked; a link-set
column shows only the rows the portal shows (`ObjectSerializer::Serialize` and `LinkedRows::Of`, as diagram 2).

### 5. `core_object_allowed_values`: why is there no list?

The objects one external key accepts for one object
([ADR 0027](adr/0027-the-objects-a-key-accepts-are-a-tool-and-a-refusal-says-them.md)), in both modes. The object is
built in memory and never saved.

```mermaid
flowchart TD
  inv(["tools/call core_object_allowed_values<br/>class, attribute, id, values, stimulus, contains"])
  arg{"arguments<br/>a stimulus needs an id"}
  ref{"AllowedValues::Refusal<br/>class, key and target class served and readable,<br/>nothing excluded in the key's filter?"}
  obj{"objectInMemory<br/>the object readable, or a new one prepared,<br/>the stimulus possible and allowed?"}
  form{"RefusalToApply, RefusalToSet<br/>portal mode only: a field its form<br/>lets the user set?"}
  vals{"values given<br/>could a write set them?"}
  hid{"AllowedValues::HiddenRefusal<br/>a stored object: does its form, or the stimulus's,<br/>show the key and each field the filter reads?"}
  rows["AllowedValues::Choices<br/>the datamodel's filter for this object;<br/>console: each row read again,<br/>portal: within the read scope"]
  out(["200: values, more, limit<br/>possibly empty"])

  a1["A1: arguments"]:::stop
  a2["A2: class or attribute"]:::stop
  a3["A3: object or stimulus"]:::stop
  a4["A4: portal form"]:::stop
  a5["A5: values refused"]:::stop
  a6["A6: hidden on this object"]:::stop
  a7["A7: cannot be listed"]:::stop

  inv --> arg
  arg -- refused --> a1
  arg --> ref
  ref -- no --> a2
  ref -- yes --> obj
  obj -- no --> a3
  obj -- yes --> form
  form -- no --> a4
  form -- yes --> vals
  vals -- no --> a5
  vals -- yes --> hid
  hid -- no --> a6
  hid -- yes --> rows
  rows -- "iTop cannot run the filter" --> a7
  rows --> out

  classDef stop fill:#fde8e8,stroke:#b42318,color:#7a1a12
```

| # | The client sees | Step | Produced by |
|---|---|---|---|
| A1 | *Missing class or attribute argument.* · *Invalid ID 'n'.* · *Invalid limit. …* · *A stimulus is applied to an existing object: pass its id.* · *action and from_id prepare a new object: leave them out when id names one.* (asked after A2) | arguments | `ObjectAllowedValues::execute` |
| A2 | The class sentence of S1, for the class or the one the key points at · S2 for the change log · *Unknown attribute 'f' on class 'C'.* for a code the class lacks, one excluded or unreadable, and a key whose target or filter names something excluded · *'f' is not an external key, so it has no objects to choose from. …* · *The objects of this key are not named here, so they cannot be searched by name.* (`contains`) | the key, before any object | `AllowedValues::Refusal` |
| A3 | *Object X::id not found.* (S4) · *Invalid stimulus 's' on C::id in state 'st'.* · *Access denied: cannot apply stimulus …* · *Class 'C' is abstract: name the class of the object to create.* · in portal mode the create action's refusals, W20 | the object | `ObjectAllowedValues::objectInMemory` |
| A4 | *'f' is not a field the portal's … form lets you set. Fields you may set: …* (W12) | portal form | `PortalAccess::RefusalToApply`, `RefusalToSet` |
| A5 | *The fields given cannot be set on this object, so the list cannot be asked for them: …*, with the issues of W16 | `values` | `WriteValues::Validated`, `EditPolicy::RefusalsForExternalKeys`, `ObjectAccess::RefusalsForReach` |
| A6 | *The objects 'f' accepts are not listed for this C as it stands: its form does not show the field, or one the list follows. Pass the stimulus whose form asks for it: …* A new request's agents are its team's members, so the list would tell the team its form hides; with `ev_assign` it is given. The same words whatever the object holds. A new object, and a field the caller gave in `values`, are not asked | after the object is built ([ADR 0004](adr/0004-writes-follow-the-console-form.md), Amendment 5) | `AllowedValues::HiddenRefusal` → `FormHiding::HiddenFromForm` |
| A7 | *The objects 'f' accepts cannot be listed for this object.* (from A2's step, *… cannot be listed here.*) | the datamodel's filter | `ObjectAllowedValues::execute`, `AllowedValues::Refusal` |

**An empty `values` is an answer, not a refusal:** no object this account may read matches the key's filter for this object,
often because a field the filter follows is empty.

## What it leaves out

- **Components** — the classes inside a folder. The code under `src/` is the reference; the
  folders above are as far down as this page goes.
- **Files outside `src/`** — `sdk-aliases.php`, at the module root and loaded by composer's `autoload.files`,
  gives a tool pack written for 2.0 the SDK exception names that `mcp/sdk` 0.10 moved, until 3.0
  ([ADR 0024](adr/0024-the-pack-contract-names-this-modules-exceptions.md)). It is a compatibility
  shim for packs, not a container; what else the install adds is in
  [README, What the install changes](../README.md#what-the-install-changes).
- **Deployment** — the web server, the `.htaccess` / `web.config` pair, the compiled
  `env-production/` copy: [README, Endpoint](../README.md#endpoint) and
  [SECURITY.md, Hardening the deployment](../SECURITY.md#hardening-the-deployment).
- **Repository tooling** — CI, the local runner, the proposed agent evaluation harness
  ([ADR 0008](adr/0008-agent-behaviour-is-tested-with-a-model.md)). None of it is part of an
  installed instance.

## Keeping it true

Change the diagrams in the same pull request as the change that alters them: a new folder or a
change to the layer order (which `LayerDependencyTest::LAYERS` holds), a new kind of client
credential, a new optional dependency, a new actor, a new check a call passes. **An arrow
from Altioo MCP that leaves the iTop boundary is the one change that would make the README's
privacy section false**, so a pull request adding one fixes both, and says so in its
description.

**The five flowcharts under "Troubleshooting: where a request stops" name classes, methods, settings
and the text a client reads.** Change them in the same pull request as a rename, a new or reordered
gate, a new refusal or a reworded message in any class they cite, a new check in `ObjectGet`, the write tools, `PortalList` or `ObjectAllowedValues`, and a new refusal text in `ClassRefusal`, `AccessGrantRefusals` or `EditPolicy`.
The names are not read by a test: `grep` each one against `src/` when you touch the section, and the
SDK's own texts (rows R15 to R17 and R19) against `vendor/mcp/sdk` after `composer update mcp/sdk`.
