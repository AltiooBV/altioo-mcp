# 0031 — A tool description is the same text on every instance, with one exception

- Date: 2026-12-09
- Decided by: Guy Couronne, 2026-12-09 ("Static, one exception", on R28-2 of the live review of 2026-12-08)
- Status: accepted

**Context.** `tools-manifest.json` is what a client or gateway pins tool definitions against (OWASP MCP03), and its header says to
compare a tool's hash with what a connection returns. On a stock console connection eight tools never matched: their descriptions
added text that differed from what the manifest was built from: the date examples (`FilterDate::InstanceHint()`, which read nothing where no iTop is loaded), the @mention sentence of the two
update tools, and the transition labels of `core_object_apply_stimulus` (ADR 0028, Amendment 1). A client that pins reports a rug pull on
every install, or learns to ignore mismatches.

**The decision.** A core tool's description is **the same text on every instance and in every language**, except
`core_object_apply_stimulus`, whose list of the transitions the account may apply is the one description derived from the instance.
That exception is named in `SECURITY.md` and in the manifest's header.

- The descriptions say that dates use iTop's format, not RFC 3339, with the examples of iTop's internal storage format (`FilterDate::InstanceHint()`:
  `AttributeDateTime::GetInternalFormat()` and `AttributeDate::GetInternalFormat()` return the constants `Y-m-d H:i:s` and `Y-m-d` on every instance,
  and the example instant is fixed, so the text is the same everywhere; where those classes are not loaded, as when the manifest is built, the same
  constants are used), and how to @mention, with a person as the example (`MentionPolicy::Hint()`: iTop's pattern wants the class before the key,
  and nothing else says so).
- What the instance adds is not in a description: the classes a mention may name and the limit are in the refusal a write gets
  (`MentionPolicy::Evaluate()`), which already named them. The server instructions are not
  the place: they are cut to 2,000 characters for a client that truncates them, and a test holds that they say nothing about mentioning
  (PF-8).
- Portal mode's descriptions differ from the console's as documented before, and carry no instance text either.

**Consequence.** A new instance-derived description needs a new record superseding this one.

Enforced by: `ToolDescriptionsStaticTest` (integration: every description but one equals the manifest's with a datamodel loaded),
`ToolsManifestTest`, `ContextBudgetTest`, `MentionPolicyTest` (unit).
