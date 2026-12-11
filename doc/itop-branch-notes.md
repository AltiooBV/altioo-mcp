# iTop branch notes — perishable facts

Companion to [`itop-extension-guide.md`](itop-extension-guide.md). **Everything here expires.** `itop-extension-guide.md` holds rules that
do not depend on a version; this file holds the values those rules need, each pinned to a branch and
a verification date.

```
VERIFIED    iTop 3.2.2 source, paths cited inline
AS OF       August 2026
RE-VERIFIED 2026-12-11, for 2.2.0, against Combodo/iTop's tag list and the raw source of tags
            3.2.3-3 and 3.3.0-1: no newer tag exists on any branch (3.3.0-1 is still the newest 3.3,
            3.2.3-3 the newest 3.2, 3.1.3, 3.0.4 and 2.7.13 the last of their lines, nothing above
            3.3), so branch status (§1) holds as written; `PHP_MIN_VERSION` (8.1.0 on 3.2.3-3,
            8.2.0 on 3.3.0-1) and `PHP_NOT_VALIDATED_VERSION` (8.5.0 on both) (§2) read again and
            unchanged. The paths cited elsewhere are not re-read.
            2026-12-02, for 2.2.0, §13 only: the `itop-attachments` internals the attachment tools
            replay, read in the source of 3.2.2-1 and in the installed 3.2.3-3 (module 3.2.3) and
            3.3.0-1 (module 3.3.0). Nothing else in this file was read again on that date.
            2026-11-20, for 2.1.0, against Combodo/iTop's tag list and the raw source of tags
            3.2.3-3 and 3.3.0-1: no newer tag exists on any branch (3.3.0-1 is still the
            newest 3.3, 3.2.3-3 the newest 3.2, 3.1.3, 3.0.4 and 2.7.13 the last of their
            lines, nothing above 3.3), so branch status (§1) holds as written; `PHP_MIN_VERSION`
            and `PHP_NOT_VALIDATED_VERSION` (§2) read again on both tags and unchanged. The paths
            cited elsewhere are not re-read: they were checked on 2026-11-11 against these same
            two tags, which have not moved on.
            2026-11-11, against the source tags 3.2.3-3 and 3.3.0-1: branch status (§1),
            PHP constants (§2), the extension.xml elements read (§5), the harness pin (§8),
            and every path cited here. 3.3.0-1 changes seven files from 3.3.0, all in setup
            (the extension map, the wizard's audit step) and their tests: none cited here.
            2026-11-04, against the packaged 3.2.3-3 and 3.3.0: branch status (§1),
            PHP constants (§2), the two interfaces removed at 3.3.0 (§6), harness pins (§8),
            the portal constructors of §12 that changed once, and every path cited here.
            2026-10-05, against the packaged 3.2.3-2 and 3.3.0: branch status (§1),
            PHP constants (§2), extension.xml elements (§5), extension-point
            deprecations (§6, §7), harness pins (§8), and every path cited here.
            Not re-checked: the wiki statements (§1) and database engines (§3).
REFRESH     at the start of every project, against the branch actually targeted
```

**How to use this file.** Never quote a value from here without confirming it on your target branch.
When a value here and the branch disagree, the branch wins — fix this file in the same commit
(`itop-extension-guide.md` §12.5). If a rule you want to write has no version in it, it belongs in `itop-extension-guide.md`,
not here.

**What this file is not.** It records **upstream facts about iTop**. It does **not** record what
this extension supports — that is [`.github/itop-support.json`](../.github/itop-support.json), which
declares itself the single source of truth and is what CI actually computes from. Nor does it
re-document this repository's own CI, which is [`doc/ci-itop-matrix.md`](ci-itop-matrix.md). When
either of those and this file disagree, **they win** (`itop-extension-guide.md` §0, rank 2 over rank 3). NEVER
copy a branch or PHP value from here into a claim about this extension.

---

## 1. Release policy and branch status — `itop-extension-guide.md` §1.1

| Track | Cadence | Support window |
|---|---|---|
| LTS | ~2 years | 3–4 years maintenance, then +1 year security-only |
| STS | months | until next release + 6 months security |

| Branch | Track | Upstream status |
|---|---|---|
| **3.2.x** | **LTS** | current LTS, latest 3.2.3-3 (Oct 2026) |
| 3.3.x | STS | released, latest 3.3.0-1 (tag `3.3.0-1`, Oct 2026); 3.3.0 was archive `iTop-3.3.0-21411.zip` |
| 3.1.x | — | unmaintained (last 3.1.3, Apr 2025) |
| 3.0.x | — | unmaintained (last 3.0.4, Jan 2024) |
| 2.7.x | — | unmaintained (last 2.7.13, Sep 2025) |

**Which of these this extension claims** is not decided here — read
[`.github/itop-support.json`](../.github/itop-support.json). That file names branches, never
patches, and CI resolves each to its newest patch at run time.

**Worked failures — `latest:` wiki vs. the LTS.** Both found by grepping 3.2.2 after the wiki
claimed otherwise:

- `latest:` recommends a `delegated_authentication_endpoints` parameter in `module.<name>.php`. That
  parameter does not exist anywhere in 3.2.2.
- `latest:` refers to an `exec.php` at the web root. There is none in 3.2.2.

As of September 2026 `latest:` resolves to **3.3**, so it is no longer the LTS's page at all:
anything read there about 3.2 is now a statement about a branch you are not running. Use the
version-pinned namespace rather than `latest:` wherever the answer is load-bearing. The
namespace is the branch with underscores and a trailing zero, not the branch as written anywhere
else: `3_2_0:install:security` and `3_3_0:install:security` both resolve; `3.2:install:security`
is a 404. Verified August 2026.

---

## 2. PHP ranges — `itop-extension-guide.md` §1.2

**What iTop supports**, per **patch** rather than per branch:

| iTop | PHP |
|---|---|
| 3.2.0–3.2.2 | 8.1 → 8.3 (8.4 known issues) |
| 3.2.3-1, 3.2.3-2, 3.2.3-3 | 8.1 → 8.4 |
| 3.3.x | 8.2 → 8.4 |

**What this extension tests on** is a different statement, and lives in
[`.github/itop-support.json`](../.github/itop-support.json) (floor and ceiling per branch), bounded
by `composer.json` `"php"`. This table says what upstream permits; that file says what we claim.
Keep them consistent, but do not merge them — a widened upstream ceiling is news, not a policy
change.

The machine-readable floor and ceiling on any branch:

| Value | Where |
|---|---|
| iTop's floor | `PHP_MIN_VERSION`, `setup/setuputils.class.inc.php` |
| iTop's ceiling | `PHP_NOT_VALIDATED_VERSION`, same file — setup *warns* at or above it (`CheckResult::WARNING`) and installs anyway; only the floor raises `CheckResult::ERROR` |

Read off tag `3.3.0` on 2026-09-21, and agreeing with both the `latest:` and the `3_3_0:` wiki
requirements pages: `PHP_MIN_VERSION = '8.2.0'`, `PHP_NOT_VALIDATED_VERSION = '8.5.0'`,
`MYSQL_MIN_VERSION = '5.7.0'`, `MYSQL_NOT_VALIDATED_VERSION = ''` (no ceiling warning at all).

One consequence worth keeping in view: an extension's declared range (`composer.json`,
`.github/itop-support.json`) can be narrower than iTop's validated range on one branch and equal
to it on another — on 3.3 iTop refuses below 8.2.0 and warns from 8.5.0, while 3.2's floor is
8.1. When the extension's floor is above iTop's, the reason is usually a locked dependency;
say which one where the range is declared, not here.

---

## 3. Database engines — `itop-extension-guide.md` §1.3

- MariaDB preferred. MySQL 5.7+ supported but being phased out.
- MySQL 8 removed the query cache — a measurable performance change on large instances.
- Galera unsupported on every branch to date (`GET_LOCK()` semantics).

---

## 4. Module dependency resolution — `itop-extension-guide.md` §2.2

Source: `setup/modulediscovery.class.inc.php`, `DependencyIsResolved()`, confirmed at 3.2.2.

Each entry of the `dependencies` array is a **string expression**, not a single module id. The
resolver splits it on `( ) & |` and whitespace, replaces every `<module>/<version>` term with
`(true)` or `(false)`, and `eval`s the result. So `&`, `|`, `&&`, `||` and parentheses all work.

| Part | At 3.2.2 |
|---|---|
| Version operators | `<` `<=` `=` `>` `>=`, written before the version; `>=` when none is given |
| Comparison | `version_compare()` against the version in the depended-on module's own id |
| Missing module | the term is `(false)`; an expression that comes out false leaves the module unselectable |
| Real precedent | `itop-service-mgmt/2.7.1 || itop-service-mgmt-provider/2.7.1` in Combodo's own modules, for a class either module can supply |

**Quirk worth knowing.** A module named anywhere in the expression that is itself *selected* for
installation is treated as a prerequisite for ordering, whatever the boolean result — so naming a
module in an `||` branch still constrains load order when that module is being installed. See
`$bMissingPrerequisite` in the same method.

There is **no optional dependency** on any branch to date: the list decides selectability, and
adapting to what an instance has installed is a runtime question (`MetaModel::IsValidClass()`),
not something the declaration can express.

---

## 5. `extension.xml` — elements the parser reads — `itop-extension-guide.md` §2.3

Source: `setup/extensionsmap.class.inc.php`, `iTopExtensionsMap::ReadDir()`. Six elements in 3.2.2;
everything else is silently ignored.

| Element | Maps to | Note |
|---|---|---|
| `extension_code` | `sCode` | + `version` forms the extension id |
| `label` | `sLabel` | setup UI |
| `description` | `sDescription` | setup UI |
| `version` | `sVersion` | |
| `mandatory` | `bMandatory` | compared to literal string `'true'` |
| `more_info_url` | `sMoreInfoUrl` | Hub "more information" link; MUST NOT be empty |

Confirmed absent in 3.2.2, 3.2.3-2 and 3.3.0: `itop_version_min`, `php_min_version`, `license`.

---

## 6. Extension point deprecation status — `itop-extension-guide.md` §3.2

Status as of 3.2, and what 3.3.0 removed. Re-grep `@deprecated` on your branch: in
`application/applicationextension.inc.php` up to 3.2, and under `application/applicationextension/`
from 3.3, where the interfaces were split into one file each.

| Interface | Status (3.2) |
|---|---|
| `iEventServiceSetup` | **preferred**, available 3.1+ |
| `iApplicationObjectExtension` | **deprecated 3.1.0** → events; **removed 3.3.0** |
| `iPageUIExtension` | **deprecated 3.0.0** → `iPageUIBlockExtension`; **removed 3.3.0** |
| all others in the §3.2 catalogue | supported at 3.2 |

Deprecated APIs keep working until the release that removes them, and for these two that release
was 3.3.0: neither interface is declared anywhere in it, and `cmdbabstract.class.inc.php` records
the first as `@since 3.3.0 N°8210 - Remove iApplicationObjectExtension`. Both are still present
in 3.2.3-2. A module implementing either fails on 3.3 rather than degrading.

---

## 7. Lifecycle events — `itop-extension-guide.md` §3.3

`iApplicationObjectExtension::OnDBInsert/OnDBUpdate/OnDBDelete/OnCheckToWrite…` are all
`@deprecated 3.1.0 N°4756`, and gone with their interface at 3.3.0 (§6).

Core events, declared in `application/datamodel.application.xml` `<events>`; each names the method it
`<replaces>`:

| Event | Replaces |
|---|---|
| `EVENT_DB_BEFORE_WRITE` | `DBObject::OnInsert` |
| `EVENT_DB_CHECK_TO_WRITE` | `cmdbAbstractObject::DoCheckToWrite` |
| `EVENT_DB_AFTER_WRITE` | `DBObject::AfterInsert` |
| `EVENT_DB_CHECK_TO_DELETE` / `EVENT_DB_AFTER_DELETE` / `EVENT_DB_LINKS_CHANGED` / … | matching `DBObject` hooks |

---

## 8. Test harness pins — `itop-extension-guide.md` §8.3

Read `tests/php-unit-tests/composer.json` on the target branch; values below are 3.2.2, and
unchanged at 3.2.3-2 and 3.3.0 (both lock `phpunit/phpunit` 9.6.34).

| Pin | Value at 3.2.2 |
|---|---|
| `phpunit/phpunit` | `^9` |
| config schema | `schema.phpunit.de/8.5` (9-era: `printerClass`, `convertErrorsToExceptions`) |

Consequence while the pin is `^9`: `@dataProvider` doc-comments only — `#[DataProvider]` attributes
are PHPUnit 10+ and the suite will not run them. Doc-comments are deprecated in 11 and removed in
12, so this needs revisiting when iTop's pin moves.

---

## 9. CI / unattended setup — `itop-extension-guide.md` §12.3

This repository's own install-verification chain is documented in
[`doc/ci-itop-matrix.md`](ci-itop-matrix.md) — **read that, not this**. Only the upstream facts it
depends on are recorded here:

- `--install=0` performs no database connection in 3.2.2. The script's options have changed between
  branches — confirm the flag set before relying on it.
- **Modules absent from source tags**: at 3.2 and 3.3, `authent-token` ships in the packaged release
  but is in no source tag. A dependency on it is unsatisfiable when iTop is installed from a git
  tag, and the extension is dropped without a failure. Install from the packaged release.
- The class writing `priv_module_install` / `priv_extension_install` moved from
  `setup/moduleinstallation.class.inc.php` to `setup/moduleinstallation/` between 3.2 and 3.3. The
  **tables** did not move — which is why the verdict is taken from them, not from the setup log.
- **The computed module list changed shape between 3.2 and 3.3.** 3.2 prints
  `Computed modules to install:` as one comma-separated line; 3.3 prints one module per line. A
  check reading the single line after the heading reports a module unselectable on 3.3 that the
  setup had in fact selected. `install-itop.sh` reads the block to the next blank line and splits
  on both.
- **`module_integration.xml.dist` names a test that ships nowhere, at 3.3 and on `develop`:**
  `integration-tests/iTopModulesDependencyValidationServiceTest.php`. Not in the 3.3.0 archive, not
  in the 3.3.0 source tag, not on `develop` — the string does not occur anywhere in the tag. PHPUnit
  fails at config-load time, so the two dictionary tests that *do* exist never run. 3.2's copy of
  that config does not list it. Handled by `tools/ci/module-validation.sh`; verified 2026-09-21.
- Response file models: `setup/unattended-install/xml_setup/`. `--installation_xml` path is
  `datamodels/2.x/installation.xml` on 3.x branches.

---

## 10. Security config parameter names — `itop-extension-guide.md` §6.9

Verified in `core/config.class.inc.php` at 3.2.2. These have been renamed between branches — grep
before use.

| Header / behaviour | Parameter |
|---|---|
| `X-Frame-Options` (default `SAMEORIGIN`) | `security_header_xframe` |
| `X-Content-Type-Options: nosniff` | `security.enable_header_xcontent_type_options` |
| Config editor lockout | `'itop-config' => ['config_editor' => 'disabled']` |

---

## 11. Source file map — `itop-extension-guide.md` §14

Paths confirmed at 3.2.2. Stable across several majors, but confirm on your branch.

| Subsystem | File |
|---|---|
| Extension interfaces | `application/applicationextension.inc.php` |
| Event service | `sources/Service/Events/` |
| Core event declarations | `application/datamodel.application.xml` `<events>` |
| Event context tags | `core/contexttag.class.inc.php` |
| Install/upgrade hooks | `setup/moduleinstaller.class.inc.php`; invoked in `setup/runtimeenv.class.inc.php` |
| `extension.xml` parser | `setup/extensionsmap.class.inc.php` |
| Input, escaping, transactions | `application/utils.inc.php` |
| HTML sanitizer | `core/htmlsanitizer.class.inc.php` |
| Attribute types | `core/attributedef.class.inc.php` |
| Change attribution | `core/cmdbobject.class.inc.php` |
| Background jobs | `core/backgroundprocess.inc.php` |
| Module settings | `core/metamodel.class.php` |
| PHP floor/ceiling | `setup/setuputils.class.inc.php` |
| Security config params | `core/config.class.inc.php` |

---

## 12. Portal internals reused outside the portal's kernel — `itop-extension-guide.md` §3.1

Verified 2026-10-28 by running them on an installed 3.2.3-3, and by reading the 3.2.0, 3.2.1,
3.2.2 and 3.3.0 sources. Paths relative to `datamodels/2.x/itop-portal-base/portal/src/`. None of
this is a declared extension point: it is the portal's own code called from somewhere else, so
re-check every row on each branch targeted.

| What | Status |
|---|---|
| `Brick\BrickCollection` constructor | `(ModuleDesign)` on 3.2.0; `(ModuleDesign, TemplatesProviderService)` from 3.2.1 (still on 3.3.0). Keeps only the bricks that are active and whose `<security>` passes for `UserRights::ListProfiles()` |
| `Service\TemplatesProvider\TemplatesProviderService` | `@since 3.2.1`. Its constructor needs the portal configuration and a Symfony cache pool, and sets the static `AbstractBrick::SetTemplatesProviderService()` that every brick's `LoadFromXml()` uses as soon as its XML overrides a template |
| `TemplatesRegister::GetProviderTemplatesIds()` | For a provider never registered, its fallback is `['tile', 'page']` — strings — on which it then calls `GetId()`: a fatal for any `ManageBrick` overriding a template if the register is empty. Register each brick class's `RegisterTemplates()` first (3.2.3, 3.3.0) |
| `Helper\ScopeValidatorHelper`, `Helper\LifecycleValidatorHelper` | Constructor `(ModuleDesign, $sPortalId, $sCachePath = null)` on 3.2.0 to 3.3.0. Compile to fixed global classes `PortalScopesValues` and `PortalLifecycleValues`: one portal per PHP process. A class without a scope makes `GetScopeFilterForProfiles()` return null and `AddScopeToQuery()` leave the query unfiltered |
| `PortalXmlConfiguration\Forms`, `\Lists` `Process()` | Take a `Symfony\Component\DependencyInjection\Container` and only write the `combodo.portal.instance.conf` parameter: a bare container works (3.2.0 to 3.3.0) |
| `<fields><field><read_only>` | Stored as `readonly` (`Forms.php`), read as `read_only` (`ObjectFormManager.php`): ignored by the portal, field shown writable (3.2.3, 3.3.0) |
| `Form\ObjectFormManager::PrepareFields()` | Public from **3.2.2**; absent on 3.2.0 and 3.2.1, where the merge is inlined in `Build()`. Its result is the private `$aFieldsAtts`, with no accessor (3.2.2 to 3.3.0) |
| A `<twig>` form layout | Rendered before its fields are parsed, by `ObjectFormHandlerHelper::RenderFormFromTwig()`: an `ArrayLoader` environment with `Combodo\iTop\Application\TwigBase\Twig\Extension::GetFilters()` / `GetFunctions()`. The stock ticket form is one (it uses `dict_s`) |
| Scope and lifecycle cache | The portal kernel compiles under `utils::GetCachePath().'/portals/<id>-<env>/'`; setup clears `data/cache-<env>` with it |
| `Helper\ContextManipulatorHelper` | Constructor `(ModuleDesign, RouterInterface, BrickCollection, ScopeValidatorHelper)`; the router serves only the deprecated callback URLs. `PrepareObject(['rules' => …, 'sources' => [class => id]], $oObject)` needs only the public `Init(GetNodes('/module_design/action_rules/action_rule'))` and the private `$oScopeValidator`, so an instance can be made with `newInstanceWithoutConstructor()` and those two set. A rule's source must be in `sources` under its exact class, else it has no condition and is refused (N°2555). Retrofits change the source in memory only and are never written (verified 2026-10-30 on 3.2.3-3, read in 3.2.2) |
| `create_from_this` with a factory method | `ObjectController::CreateFromFactoryAction()` calls the method with the origin object and keeps only `get_class()` of what it returns; the stock one is `\Ticket::CreateFromServiceSubcategory` (itop-full-itil). The portal takes the method name from its URL and checks only `is_callable()`, so code reusing this action should take the name from configuration, never from a request (read in 3.2.2) |
| Attachments in a portal form | Added to every form but a transition's when `AttachmentPlugIn::IsAttachmentAllowedForObject()` answers true, whether or not the layout names them (`ObjectFormManager::Build()` fallback); listed with `AllowAllData()` by host object (`BsFileUploadFieldRenderer`) (read in 3.2.2) |
| Picking an external key or a link's remote object | `ObjectController::SearchFromAttributeAction()` searches the target class through its read scope and answers "does not exist" when the class has none: the stock portal declares no scope on `Contact`, so a portal user cannot add one to `contacts_list` there (read in 3.2.2) |

---

## 13. `itop-attachments` internals the attachment tools replay — `itop-extension-guide.md` §3.2

Verified 2026-12-02 in the source of 3.2.2-1 and in the installed 3.2.3-3 (module `itop-attachments` 3.2.3) and 3.3.0-1
(module 3.3.0), paths relative to `datamodels/2.x/itop-attachments/`. None of this is in §6's catalogue of extension
points: it is the module's own public static helper, event and change-op class, called from somewhere else, so re-check
every row on each branch targeted. The module is optional, and each use below is guarded by what the row says; the first is the one whose absence is refused rather than let through.

| What | Status |
|---|---|
| `AttachmentPlugIn::IsReadonlyState($oObject, $sState, $sGUI = ENUM_GUI_ALL)` (`main.itop-attachments.php`) | `public static`, same signature on 3.2.2, 3.2.3 and 3.3.0. Answers from the module setting `readonly_states` (default `Ticket => closed`). Asked with `AttachmentPlugIn::ENUM_GUI_BACKOFFICE` (`'backoffice'`, a public constant on all three) by `ObjectDelete` and `ObjectBulkDelete`, to refuse removing a file from a host the console freezes, and by `ObjectAttach` in console mode, to refuse adding one (ADR 0026, Amendment 5), with the same guard. Guarded by `class_exists()` and `method_exists()`, and **refused when it is gone**: with the module present and the method absent, `ObjectDelete` and `ObjectBulkDelete` refuse the removal of an attachment (per row in the bulk tool) instead of skipping the freeze, which would have made every closed ticket's files removable (decided by Guy Couronne, 2026-12-03, "Yes, both"; ADR 0026, Amendment 2). A removed constant fails loudly, as an `Error` |
| `AttachmentPlugIn::IsAttachmentAllowedForObject(cmdbAbstractObject $oObject): bool` | `public static`, on 3.2.2, 3.2.3 and 3.3.0. The extension's code says it is absent before 3.2.1 (not re-read on 3.2.0 and 3.2.1). `ObjectAttach` guards it with `class_exists()` and `method_exists()` and skips the question where it is absent, so a release that removes it makes `core_object_attach` accept a file on any class, filed where no console user would see it (a hygiene check, not a right). `PortalForms::ShowsAttachments()` guards the class only, and would fail with an undefined method instead |
| `EVENT_REMOVE_ATTACHMENT_FROM_OBJECT` | Not a PHP constant of the module's source: declared as `<event id="EVENT_REMOVE_ATTACHMENT_FROM_OBJECT" _delta="define">` in `datamodel.itop-attachments.xml` (line 290 on all three) and compiled into `const EVENT_REMOVE_ATTACHMENT_FROM_OBJECT` in `env-production/itop-attachments/model.itop-attachments.php`. Fired by the module's edit form on the host (`$oObject->FireEvent(…, ['attachment' => $oAttachment])`, before `DBDelete()`), by the portal's form, and by `DeletionCascade::AttachmentRemoving()`. 3.3.0 also registers a listener of its own (`src/Hook/EventListener.php`). A listener that throws stops the removal. Used unguarded: a release that drops the event makes every removal here fail with an undefined constant, not skip it |
| `CMDBChangeOpAttachmentRemoved` (`main.itop-attachments.php`) | Class extending `CMDBChangeOp`, on all three; `filename`, `objclass` and `objkey` are what `DeletionCascade::AttachmentRemoved()` sets to leave the console's "attachment removed" line in the host's history. Guarded by `class_exists()`: where it is absent, the removal happens and leaves no such history line (the module's own audit row is written either way) |

---

## Licence

Copyright © 2026 Altioo. Licensed under
[CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/), as a companion to
[`itop-extension-guide.md`](itop-extension-guide.md).

Every value in this file was verified against the iTop source on the date in the header and will go
out of date. If you are reading a copy, check its date before trusting it, and re-verify against the
branch you target.
