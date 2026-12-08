# Contributing

Issues and pull requests are welcome on
[AltiooBV/altioo-mcp](https://github.com/AltiooBV/altioo-mcp).

**Do not open a public issue for a suspected vulnerability.** [SECURITY.md](SECURITY.md) has
the private channels and what we commit to.

**This project runs on the [Contributor Covenant](https://github.com/AltiooBV/altioo-mcp/blob/main/CODE_OF_CONDUCT.md),
version 2.1**, across the issues, the pull requests and the review comments. It is the standard
text rather than a house rewrite, so that nobody has to read a page to find out whether the
usual terms apply: they do. Conduct reports go to <conduct@altioo.com>, which is a different
mailbox from the security one and carries none of that file's timetable.

## The rules every change is written to

[**doc/itop-extension-guide.md**](https://github.com/AltiooBV/altioo-mcp/blob/main/doc/itop-extension-guide.md)
is the development guide this repository follows, and it is worth reading before the first
change rather than after the first review comment. It covers what an iTop extension may and
may not do — never modifying core, the supported extension points,
`UserRights` on every read and write, dictionaries in XML, the coding standard, packaging and
the release gate. Most review comments here are a pointer into one of its sections.

**It governs documentation as much as code**, which is the half that gets missed: its §0 makes
listing `doc/` and `.github/` a precondition for adding *any* document to this repository, so
that a new one does not duplicate a document already there. A change that touches no PHP at all
is still a change this guide is about.

Two things about it are worth knowing up front:

- **It has no shelf life on purpose.** No branch number, no version, no date in the guidance
  itself — only the copyright notice at the foot carries a year. Everything
  perishable — which PHP goes with which iTop patch, which extension points are deprecated on
  which branch, where a constant lives in the core source — is in
  [doc/itop-branch-notes.md](https://github.com/AltiooBV/altioo-mcp/blob/main/doc/itop-branch-notes.md),
  which carries its own verification date. If you need to state a version to make a rule clear,
  the rule goes in the guide and the version goes in the branch notes.
- **When it is wrong, fix it in the same pull request as the work that revealed it.** That is
  the intended way to change it, and corrections are as welcome as code. A quietly wrong guide
  costs more than no guide.

Both are linked to the repository rather than by relative path on purpose, and so is the code
of conduct above: `exclude.txt` keeps all three out of the release archive, being Creative
Commons — CC BY-SA 4.0 for the two guides, CC BY 4.0 for the Covenant — in an
AGPL-3.0-or-later package. A copy of this file unpacked on an instance therefore has none of
them beside it, and a relative link would point at nothing.

It is a guide, not a permission slip: it describes how this project works, and it never
overrides what the iTop source actually does. Where a repository file and the guide disagree,
the file wins — `composer.json`, `phpcs.xml.dist` and `.github/itop-support.json` are the
project's real answers on dependencies, formatting and supported versions.

**If you work here with an AI assistant**, a hook in `.claude/settings.json` refuses its first
edit until it has read that guide — worth knowing before it happens to you rather than after.
[AGENTS.md](https://github.com/AltiooBV/altioo-mcp/blob/main/AGENTS.md) §1 says what it is. It
gates only the assistant's own tools, never your editing.

## Getting a change in

1. **Open an issue first for anything non-obvious** — a new tool, a new module parameter, a
   change to an identifier a client may have allow-listed. It is cheaper to find out there
   that a change belongs in a tool pack rather than in the base extension.
2. **Branch from `main`**, named for what it does: `fix/…`, `feat/…`, `docs/…`, `test/…`.
   Nobody pushes to `main` directly.
3. **Commit as you go**, in the shape described under [Commits](#commits) below.
4. **Open the pull request against `main`.** Describe what changed and why; if it changes
   anything an operator or a tool pack can see, say so in the description and add the
   [CHANGELOG.md](CHANGELOG.md) entry in the same pull request — the changelog is what an
   administrator reads before scheduling a maintenance window, and an entry written later is
   an entry written from a diff.
5. **CI has to be green.** It runs the lint, the unit suite across the PHP range, and installs
   the module into every supported iTop branch — [doc/ci-itop-matrix.md](doc/ci-itop-matrix.md)
   explains what each stage is actually asking. Run `tools/ci/local/run.sh unit` before opening
   a pull request and you will not learn it from CI.
6. **Review is by a maintainer**, and the merge is a maintainer's. History is not rewritten
   after review — see [How this extension is built](#how-this-extension-is-built) for why that
   matters here.

Changes to the public surface — the tool, resource and prompt identifiers, and the classes a
tool pack extends — carry versioning consequences. [CHANGELOG.md](CHANGELOG.md) states what
this project treats as breaking, and [doc/extending.md](doc/extending.md) is the contract from
the other side.

## Fixing a pre-2.0 line

[SECURITY.md](SECURITY.md) promises a patch of every minor from 1.0 to 1.3 for five years, and 2.0
moved every class under `src/`, so a patch for `main` does not apply to those lines as written. The
decision is [ADR 0018](doc/adr/0018-a-fix-for-a-1-x-minor-is-made-on-its-own-release-branch.md).

- **Which branch.** Each supported minor has its own maintenance branch, `release/1.0` to
  `release/1.3`, cut at the 2.0.0 tag from the latest tag of that minor. Branch your fix (`fix/…`)
  from the branch it is for and open the pull request against that branch, not against `main`.
- **Which first.** A defect in code that 2.0 shares is fixed on `main` first and carried back. One that
  exists only in the 1.x code is fixed on the oldest minor it affects and carried up each `release/1.N`,
  ending on `main` with the test that proves it is absent there.
- **Carrying between 1.x minors is a cherry-pick.** They share the 1.x layout. Only the step to or
  from `main` crosses the break: rename every class and member through the 1.3 → 2.0 tables under
  **Classes** in the [CHANGELOG.md](CHANGELOG.md) 2.0.0 entry and re-read the result, since a moved class
  may now call something in another layer and a security check that lived in a helper may now live in
  the tool's own source ([ADR 0014](doc/adr/0014-a-tool-keeps-its-security-checks-in-its-own-source.md)).
  `git cherry-pick` conflicts on every moved file across that break; resolve by hand against the table.
  The pull request names the commit it was carried from.
- **Test each branch against its own matrix.** The tree you branched is what CI runs, so its
  `.github/itop-support.json` and workflows are the claim: at 1.3.0 that is iTop 3.2 and 3.3 each on
  PHP 8.2 and 8.4; 1.0 claimed iTop 3.2 only. Read the tag you branched from rather than this
  sentence. Do not run 2.0's workflows or `vendor/` against a 1.x tree; `composer install` from its own lock
  first. The fix comes with its test, written for that branch's names.
- **One entry per patch.** Each branch's patch has its own [CHANGELOG.md](CHANGELOG.md) entry on that
  branch, its own version in the three files, and its own tag.
- **Signing and trailers as usual.** Signed commits, the trailer from
  [AI-assisted contributions](#ai-assisted-contributions), explicit pathspecs.

## Before a pull request

```bash
composer install
composer test:unit
```

The unit suite needs neither iTop nor a database, so there is no excuse for a red one. The
integration suite needs a live iTop with the module installed *and* iTop's own
`ItopDataTestCase`, which is in the source tree at `tests/php-unit-tests/` and not in the
packaged releases; without it every test that needs it skips, which reads as green. Run it if
your change touches `MetaModel`, `UserRights` or the request pipeline:

```bash
ITOP_ROOT=/path/to/itop/web composer test:integration
```

If you would rather not keep an iTop of your own, `tools/ci/install-itop.sh` downloads a
packaged release, adds the harness from the matching tag, and installs this module into it with
iTop's unattended setup — the same script CI uses. [doc/ci-itop-matrix.md](doc/ci-itop-matrix.md) has the commands.

New behaviour comes with a test. A fix comes with the test that would have caught it. A security regression test
that must never skip in CI goes on the list in [`tools/ci/never-skip.txt`](https://github.com/AltiooBV/altioo-mcp/blob/main/tools/ci/never-skip.txt), whose header gives the format.

**If you reword a tool description or change a schema, an annotation or the server
instructions, the integration suite fails on purpose.** `ToolSurfaceSnapshotTest` compares what
a client is served with the copies under `tests/php-unit-tests/Integration/Snapshots/`, and
prints one line per changed path. Read it, and if the change is meant, regenerate the copies and
commit them with the change:

```bash
MCP_UPDATE_SNAPSHOTS=1 tools/ci/local/run.sh integration   # or MCP_UPDATE_SNAPSHOTS=1 with composer test:integration
```

An `mcp/sdk` bump that shows up there is a change an agent can see, whatever this repository's
text says. What an agent then does with the new surface is the maintainer's to check, by hand,
with `tools/evals/run.php` and his own `ANTHROPIC_API_KEY` against a disposable instance; without
a key it skips, and `--dry-run` only checks the scenario files. The usage is in its header and the
decision in [ADR 0008](doc/adr/0008-agent-behaviour-is-tested-with-a-model.md).

Run the linter too. It is Combodo's coding standard, and the configuration is in the
repository, so there is nothing to decide:

```bash
composer lint
```

`composer lint:fix` applies the half of it that is mechanical. Keep that pass in a commit of
its own — a reformat mixed into a logic change hides the logic change.

## Commits

Small, and made as the work is done rather than swept up at the end. Each of these is one
commit:

| Unit | Commit |
|---|---|
| A class or attribute added to the datamodel | with the dictionary entries that label it, in both languages |
| One PHP class, listener or tool | alone |
| A module parameter | with the code that reads it and the README row that documents it |
| A test file | alone |
| A lint or reformat pass | **alone — never with a logic change** |
| A version bump | with its changelog entry |

**Stage explicit paths.** `git commit -- path/a path/b`. Not `git add -A`, not `git add .`,
not `git commit -a`: those sweep whatever else is in the tree into your commit under a message
that describes only your change, and a commit message that lies about its contents makes the
history untrustworthy for whoever bisects it later. Read `git diff --cached --stat` before
committing. If a file you need also carries changes you did not make, commit without it.

Never commit `env-production/`, `conf/`, or anything else the iTop setup generates.

Messages in English, saying what changed and — when it is not obvious — why. The subject line
of the commits here names the problem rather than the patch, because six months later the
question being asked of the history is always "what was wrong", never "what did you type".

Every commit carries the trailer described in the next section — every commit a person or a
model wrote. Dependabot's do not, and should not: nothing authored them, and a trailer
claiming otherwise would be the first inaccurate one in the history.

**Before you call it done, run `git status`.** Either nothing of yours is outstanding, or say
plainly in the pull request what you left out and why.

## AI-assisted contributions

**They are welcome, and they must be disclosed.** Say so in the pull request — a line is
enough, naming the tool and what it wrote. This project is not in a position to ask otherwise:
see [How this extension is built](#how-this-extension-is-built) below.

Disclosure is not a formality, and it is not a disclaimer. Three things come with it:

- **You take responsibility for the code as if you had typed it.** "The model wrote it" is not
  an answer to a review comment, a bug report or a licence question.
- **You have read it, and you can explain it.** A pull request whose author cannot say why a
  branch is there does not get merged, regardless of who or what produced it.
- **You have the right to submit it.** Generated code can reproduce fragments of its training
  data. If you recognise a block as coming from somewhere else, say where.

The bar for the code itself is the same either way. It is the provenance record that differs,
and the record is the point: it is what lets a licence question asked in three years be
answered with something better than a guess.

## How this extension is built

The architecture, the security model, the review of every change and the decision to merge it
are human; the code that implements them was written by a model under that direction, and the
`Co-Authored-By: Claude` trailer on the commits records it.

**The whole history is published, including the part that predates the first release.** The
extension was built before anyone could install it, and those commits are here rather than
squashed away: they are the record of which decisions were made, when, and why, and that record
is worth more to a reader deciding whether to trust this with their CMDB than any summary of it
could be. Read `git log` before you read this file.

**The history is not uniformly stamped, and this says so rather than rounding up.** The initial
commit predates the convention, and a few commits made during the build-out carry their message
but not the trailer. The list is not reproduced here — a count in prose goes stale the moment
the next commit lands, and a claim nobody can check is the thing this section is trying not to
make. Ask the repository instead:

```bash
git log --oneline --invert-grep --grep='Co-Authored-By:'
```

Those commits are not being rebased. Rewriting reviewed history so that an attribution sentence
comes out true is the same tidying this section exists to refuse, and it would cost the more
valuable half of the record to protect the cheaper half: what those commits do carry is a
message saying what changed and why, which is where the human decision actually shows. A gap
that is visible and explained beats a clean history that was edited to look that way.

**Nothing before publication is signed, and nothing before publication will be.** The signing
key was created on the day the repository was published; every commit older than that has no
signature because it had none at the time. Signing them now would mean rewriting every commit
to attach an attestation dated to a key that did not yet exist — a backdated claim, and the
same tidying as above wearing a better suit. Commits from publication onward are signed, and so
is the `v1.0.0` tag, which is the signature that carries weight: it is what triggers the release
workflow, and what a published archive's provenance chains back to.

It is stated here for two reasons.

**Honesty**, because a project that asks contributors to disclose AI assistance and quietly
omits its own is asking for something it will not give.

**Provenance**, because it is load-bearing. EU copyright protects a work that is its author's
own intellectual creation, and a February 2026 Munich decision declined protection for
AI-generated output where the human contribution did not shape the result. The AGPL is only
enforceable by someone who holds copyright in what they are enforcing. So the record of which
human decisions shaped this code — commit messages, review history, the trailers — is not
bookkeeping. Keep it accurate.

That is also the honest cost of the squash, stated once: the record for everything before the
initial commit is this file rather than a history, and the private tree it was squashed from
is where the per-commit detail exists if it is ever needed. Every commit after it keeps the
finer record, which is the reason the no-rewrite rule above is not negotiable.

There are no `// generated by AI` markers in the source, deliberately. The EU AI Act's
Article 50 marking obligation explicitly excludes source code, the obligation falls on model
providers rather than on developers using them, and a blanket file-level banner would misstate
the position on files a human wrote or substantially reworked. Git metadata is the finer
instrument and it is where the record lives.

## Licence

Contributions are accepted under [AGPL-3.0-or-later](LICENSE), matching the extension and iTop
itself. Every source file carries the header; a new file needs one too. By opening a pull
request you confirm you may license your contribution on those terms.
