# Release checklist

What has to be true before an archive is published, and what the release run has to prove.
The unchecked items below are the ones that cannot be closed inside the repository.

## Before the first publication — all closed 2026-09-20

Kept rather than deleted: each line records what was actually done and why it had to be, which
is the only part of a checklist worth reading after it is finished. A second release does not
repeat these — *Every release* below is the recurring list.

- [x] **Make the repository public** — done 2026-09-20. `https://github.com/AltiooBV/altioo-mcp`
      resolves anonymously, which is what closes it: the URL is the value of `more_info_url` in
      `extension.xml`, of `homepage` and `support.*` in `composer.json`, of
      `doc.manual_setup` / `doc.more_information` in the module declaration, of the link line at
      the top of the README, and of `MCPModule::SOURCE_URL`, which is the AGPL 13 source offer
      served to callers. `ModuleMetadataTest` asserts those six agree; being public is what makes
      them resolve.
- [x] **Enable private vulnerability reporting** — done 2026-09-20, in the same sitting as
      making the repository public, which is the earliest it could be: the feature is
      public-repository-only. `/security/advisories/new` now answers, so the channel
      [SECURITY.md](../SECURITY.md) names *first* is the one that works, and the 5-working-day
      acknowledgement and 90-day fix commitments it makes have a route to arrive on.
- [x] **Create `security@altioo.com`** — done. It is published in
      SECURITY.md and in the README support table as the alternative to GitHub.
- [x] **Stop Actions from running while the repository is private** — done, disabled in the
      repository settings on 2026-09-20. Re-enable them the moment it goes public, when they
      become free and are the point. Minutes are metered on
      a private repository and free on a public one, so every run before it goes public is paid
      for and every run after is not. This is not only about pushing: three workflows carry a
      `schedule`, scheduled workflows run from the **default branch**, and `itop-matrix.yml`
      downloads and installs a full iTop per PHP version. Land the tree on `main` while private
      and those start firing weekly on their own, with nobody pushing anything. Either disable
      Actions for now (Settings → Actions → General), or keep the tree off the default branch
      until the repository is public — a push to any other branch, with no pull request open,
      triggers none of the four.

      The first real run then costs nothing, and it happens on the first push to `main` after
      going public. Follow it with [release.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/release.yml) by
      `workflow_dispatch`, which builds and checksums the archive **without publishing
      anything** — the one rehearsal of a path that otherwise runs for the first time on the
      tag itself.

      Until then the coverage is local, and it is most of it: `tools/ci/local/run.sh unit`
      is `ci.yml`'s lint and unit jobs across 8.2, 8.3 and 8.4, `run.sh matrix` is the 3.2
      install, and the remaining gates (`pinned-actions`, `audit`, `example-pack`, the archive
      shape and the SBOM) are shell and Composer commands runnable by hand from the job
      definitions. What has never been exercised is GitHub's runners, not the steps.
- [x] **Remove the unproven notice** — done 2026-09-20. All four workflows have now run:
      `ci.yml` and `itop-matrix.yml` green on a pull request, `upgrade.yml` on each merge to
      `main` (skipping cleanly, since no `v*` tag exists to upgrade from), and `release.yml` by
      `workflow_dispatch`, which produced `altioo-mcp-1.0.0.zip` without publishing anything.
      The `ci-unproven` block and its four pointers are gone.
- [x] **Capture the listing images** — done. `assets/img/altioo-mcp.svg` is the icon, and
      `assets/img/screenshots/` holds the four the Hub needs, taken from the sandbox and
      stripped of metadata (no EXIF, no XMP, no ICC, no Apple `iDOT`; the display profile was
      converted to sRGB rather than dropped). What each one has to show, and what makes one
      wrong, is in [hub-listing.md](hub-listing.md#screenshots-to-attach). They are excluded
      from the release archive by `exclude.txt`: listing material, not instance documentation.
- [x] **Name the publishers** — done. [security-summary.md](security-summary.md) §2 answers
      "who can publish a release" by mechanism — a `v*` tag push, nothing by hand — and now
      also by name: **Guy Couronne (Altioo)**, GitHub `gurneyhallack`, sole holder of
      tag-push rights at 1.0.0. An
      approver asking the question is asking about people, not about a workflow file. Revisit
      the row whenever that stops being true, rather than at the next release.
- [x] **Tag `v1.0.0`** — done 2026-09-20, from `5e65c85`. The tag and the commit both verify,
      and [release.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/release.yml) attached
      `altioo-mcp-1.0.0.zip`, its SHA-256, `sbom.cyclonedx.json`, `licenses.json` and a build
      provenance attestation. Nothing was uploaded by hand. Verify the archive with
      `gh attestation verify altioo-mcp-1.0.0.zip --repo AltiooBV/altioo-mcp`.

`upgrade.yml` becomes meaningful from here: it had no baseline to upgrade *from* while no `v*`
tag existed, so it skipped. With one tag its oldest and newest baselines are the same release,
and it will exercise the v1.0.0-to-`main` path on the next push to `main`. That is the first
time this repository tests what happens to an instance a client already has.

## Every release

**Version.** The same `x.y.z` in `MCPModule::VERSION`, `extension.xml` and
`module.altioo-mcp.php` — `ModuleMetadataTest` fails if they drift — with a
[CHANGELOG.md](../CHANGELOG.md) entry under a dated heading, not under `[Unreleased]`.

The number moves with the first change that needs it, not on the day of the tag: the change
that makes a release minor or major sets the three files, and its entries go under
`## [x.y.z] - Unreleased` instead of `[Unreleased]`, so a build deployed for testing already
says which version it is on its way to. `ModuleMetadataTest` requires that heading to exist;
the date stays out of it until the tag, below.

**Dates, on the day of the tag and not before.** Two files carry one, and both were once
written ahead of a release that had not happened:

1. **[CHANGELOG.md](../CHANGELOG.md)** — fold everything under `[Unreleased]` into the version
   heading, and replace its `Unreleased` with the date: `## [x.y.z] - YYYY-MM-DD`. Anything left under `[Unreleased]` ships in
   the tag without appearing in its notes, which is how a reader ends up unable to tell what a
   version contains. [release.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/release.yml) refuses the tag on either
   count, so this is checked rather than remembered.
2. **[SECURITY.md](../SECURITY.md)** — set the release date and the five-year end date in
   *Support period*, and the row in *Supported versions*. This is the one date with an outside
   commitment attached: dated early it promises less than five years, and five years is the
   Cyber Resilience Act's floor rather than a target.

Write both from the tag's own date. A date guessed in advance is wrong by however long the
release then slips, and nothing downstream will notice.

**`@since` tags.** [`tools/reconcile-since.py`](https://github.com/AltiooBV/altioo-mcp/blob/main/tools/reconcile-since.py) rewrites every
`@since` in `src/` to the version the symbol actually first appeared in, deriving the answer
from git rather than from the previous run, so it converges however the tags have been edited
in between. Nothing calls it — it rewrites source, so a person runs it and reads the diff:

For 1.0.0 there is no baseline revision to compare against — `v1.0.0` is what this release
creates — and the answer is known anyway: every symbol first appeared in it. Pass the commit
being tagged as the baseline, so everything present is written `1.0.0` and nothing is newer:

```bash
tools/reconcile-since.py . HEAD 1.0.0 1.1.0
```

From 1.1.0 on, the baseline is the tag being replaced:

```bash
tools/reconcile-since.py . v1.0.0 1.0.0 1.1.0
```

**Branch notes.** Re-verify [itop-branch-notes.md](https://github.com/AltiooBV/altioo-mcp/blob/main/doc/itop-branch-notes.md) against the branches
this release actually claims, and update the date at its head. It is the one document that
holds facts with a shelf life — branch status, PHP ranges, the newest patch of each branch —
and `itop-extension-guide.md` §12.5 makes this a release gate. Stale notes here become the supported-versions
claim in the README and on the Hub listing.

**Green CI.** The linter (`composer lint`, Combodo's standard); the unit suite on PHP 8.2, 8.3
and 8.4; `composer validate --strict`; `composer check-platform-reqs`; `composer audit
--locked` — which [release.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/release.yml) also runs on the tag build,
since a tag ref matches neither of ci.yml's triggers.

**Green iTop matrix.** [itop-matrix.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/itop-matrix.yml) installs the
module with iTop's unattended setup on the newest patch of every branch in
[.github/itop-support.json](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/itop-support.json), runs the integration suite there and
calls the endpoint over HTTP. Check the run resolved the versions you mean to claim — it prints
them in the job summary — and that its `installable` and `install` jobs are green for every
branch you mean to claim.

Read the prerelease jobs individually rather than trusting the overall colour: `allow_prerelease`
entries run `continue-on-error`, so a branch resolving to a beta or rc reports green whether it
passed or not. [ci-itop-matrix.md](ci-itop-matrix.md) explains what each check is for.

**The archive is built by CI, not by hand.** Pushing a `v*` tag runs
[release.yml](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/release.yml), in three jobs that never share a machine:

1. **`tests`** runs the unit suite with the development dependencies, which means running
   their code. It can read the repository and nothing else.
2. **`build`** refuses a tag that disagrees with `extension.xml` or the changelog, audits the
   lock, builds the production vendor tree on PHP 8.2, assembles the zip from `exclude.txt`
   and checks what it must and must not carry, with its `.sha256`, a CycloneDX
   `sbom.cyclonedx.json` and `licenses.json`. Also read-only.
3. **`publish`**, on a tag only, is the one job that can sign and write. It runs none of this
   repository's code and none of its dependencies: it downloads what `build` produced,
   checks the zip against the digest `build` reported as a job output (not against the
   `.sha256` travelling beside it, which anything able to replace the zip could replace too) and the SBOM and licence
   inventory against their copies inside it, adds the build-provenance and SBOM attestations, and
   attaches the four files to the release.

The split is the point: a compromised development dependency runs in `tests`, which holds
nothing worth taking, and cannot reach the archive the attestation vouches for. The SBOM and
licence inventory also go *inside* the archive, so an instance found in a year's time can
answer what it is running without reaching the internet. `workflow_dispatch` runs `tests` and
`build` without publishing, which is how to exercise it before the tag exists.

Publish the SHA-256 wherever the download is announced. `vendor/` ships, so "the file I
downloaded is the file CI built" has to be a question with an answer.

**A real install.** CI installs on every supported branch and proves the endpoint answers;
what it cannot do is use the thing. This is the part that needs hands — start from the
published archive, not from a build tree:

1. Download the archive the release workflow built and check it against the published SHA-256.
   (Building it locally — `composer install --no-dev --optimize-autoloader`, then zip minus
   `exclude.txt` — is for debugging the packaging, not for publishing.)
2. Unzip it into a clean iTop 3.2 at `<itop>/extensions/altioo-mcp/`.
3. Run the setup, tick the extension, complete it.
4. Create a personal token with an `MCP` scope; connect a real MCP client (see
   [clients.md](clients.md)); list tools; read one object; run one write with `simulate` left
   at its default and confirm nothing was written.
5. Check that an `AltiooEventMCPService` row was recorded for those calls.
6. Confirm `<itop>/env-production/altioo-mcp/src/` and `/vendor/` are **not** reachable over
   HTTP while `index.php` is. Check the compiled tree first: the environment root grants PHP for
   its whole subtree, so that is where this fails. Then repeat it under
   `<itop>/extensions/altioo-mcp/`, which holds the same files.
7. Record which iTop patch and which PHP this ran on, in the **Tested on** line of the
   changelog entry for this version. That line is the single home for the answer: the README
   points at it and the Hub listing is copied from it.

**Upgrade path.** Automated: the [Upgrade workflow](https://github.com/AltiooBV/altioo-mcp/blob/main/.github/workflows/upgrade.yml) installs the
previous release, seeds data, upgrades to the working copy and checks nothing was lost — see
[ci-upgrade.md](ci-upgrade.md). Before a release, run it once from the tag being replaced
(`workflow_dispatch`, `baseline_ref`) and read its summary. There is no tag to replace before
the first release: until `v1.0.0` exists the scheduled and push runs skip for want of a
baseline, so drive it by hand from an earlier commit and record which one you used. What stays manual is the part that
needs a browser: log into the upgraded instance and confirm the console still shows the module's
three surfaces — the **Altioo MCP Services User** profile under *Administration → User Management →
Profiles*, the module's parameters in the configuration editor, and the **MCP Service Call**
audit rows. Two entries sit under *Administration*: **Altioo MCP activity** (the dashboard, with rows to
show) and **Altioo MCP service calls** (the list); neither may appear for a user who is not an
administrator.

**Archive contents.** `vendor/` present and built with `--no-dev`; `README.md`, `SECURITY.md`,
`CHANGELOG.md`, `LICENSE` and `doc/` present; `tests/` present (iTop's own Extensions testsuite
scans `env-production/`); `sbom.cyclonedx.json` and `licenses.json` present; no `.git`, no
`.DS_Store`, no `.idea`, no `tools/`. The `package` job in CI checks the parts of this that can
be checked without a zip, and the release workflow checks the zip itself.

**Hub listing.** Update the text from [hub-listing.md](hub-listing.md) — in particular the
supported-versions line and the "tested on" line, which change per release.

**Audit summary.** Re-read [security-summary.md](security-summary.md) against what the release
actually changed. It is the page an approver reads instead of the README, and the rows most
likely to have gone stale are the dependency licences, the footprint, and anything the release
added to the HTTP surface. It links rather than restates, so in a quiet release there is
usually nothing to do — confirm that rather than assume it.

## The day 2.0.0 is tagged

Everything in *Every release* applies. This adds the step that exists only once, and cannot be done
earlier because the branches have nothing to carry before 2.0.0 exists
([ADR 0018](adr/0018-a-fix-for-a-1-x-minor-is-made-on-its-own-release-branch.md)).

- [ ] **Create every `release/1.N` branch and push them** — the maintainer pushes. One per supported
      minor, each from the latest tag of that minor, not from `main`:
      `git branch release/1.0 v1.0.2`, `release/1.1 v1.1.2`, `release/1.2 v1.2.0`,
      `release/1.3 v1.3.0`, then `git push origin release/1.0 release/1.1 release/1.2 release/1.3`.
      Check `git tag -l 'v1.*'` first: if a later patch of a minor exists by then, use it. Confirm each
      `git rev-parse release/1.N` equals `git rev-parse '<tag>^{commit}'`, so the branch's `.github/` is
      the one that minor shipped. Protect them as `main` is: no direct pushes, signed commits.
- [ ] **State where 1.x fixes are made** in [SECURITY.md](../SECURITY.md): one sentence under
      *Supported versions*. Check it names `release/1.N`, beside the new 2.0.x row (D-8).

## Releasing a 1.x patch

A patch of a pre-2.0 minor, from that minor's `release/1.N` branch, not from `main`. One fix is one
patch **per minor it applies to**, each released on its own with the checks above and these differences:

1. **Version and changelog** are `1.N.x` in the three files and that branch's `CHANGELOG.md`;
   `ModuleMetadataTest` and `release.yml` check them as they did at the minor's release. Dates are the
   day of the tag. SECURITY.md's windows do not move: a patch does not restart a support period.
2. **CI is that branch's own.** Run `tools/ci/local/run.sh unit` from that tree, read the iTop matrix
   summary for the branches *its* `itop-support.json` names, and record them in the **Tested on** line
   of the new entry. Do not borrow another branch's result, or 2.0's.
3. **Tag `v1.N.x` on the `release/1.N` commit.** `release.yml` builds from the tag's own tree, so the
   archive carries that tree's workflow, `exclude.txt` and `vendor/`.
4. **Upgrade path.** Run the upgrade workflow from the previous tag of that minor, as for any patch.
5. **Did `main` get the fix?** The last patch is not done until the fix is on `main`, or a test shows
   it was never there, so 2.x does not ship the defect.
6. **When a minor's window ends** (the date in SECURITY.md), archive its branch: no more tags, and
   say so in that row.
