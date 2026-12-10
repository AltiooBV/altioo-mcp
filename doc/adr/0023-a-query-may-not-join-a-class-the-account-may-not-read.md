# 0023 — An OQL query may not join or sub-query a class the account may not read

- Date: 2026-11-20
- Decided by: Guy Couronne, 2026-11-20, on the persona review's RT-6
- Status: accepted

**Context.** Rights were asked of the class an OQL query selects and of no other. A join or a sub-query reached classes the
account may not select: with the stock `Support Agent` profile, `SELECT Person AS P JOIN UserLocal AS U ON U.contactid = P.id
WHERE U.login LIKE "p%"` answered whether a login beginning so exists, and the same shape over `URP_UserProfile` and
`PersonalToken` (`scope LIKE "%MCP-delete%"`) answered which accounts hold a profile or a scope. Each answer is one bit at a
time, within the account's silo. iTop's own console search answers the same queries for the same account, and `SECURITY.md`
said that reading those classes is not refused, so this was iTop's semantic and not a barrier failing (review 2026-11-18, RT-6).
Meanwhile a direct `SELECT UserLocal` is refused here with "Unknown class ... this account may not read it", which tells the
caller those classes are out of reach: the refusal overclaimed.

**The decision.** Every class the parsed query names is held to the read check of the class it selects: the class it returns,
every joined class, the class of every sub-query at any depth and every branch of a union. A class the account may not read
(`UR_ACTION_READ` or `UR_ACTION_BULK_READ` refused, or the change log's reservation) refuses the whole query, in the words
a direct `SELECT` of that class gets (`ClassRefusal::Unreadable`). It applies on every route that takes OQL from the caller:
`core_object_search_by_oql`, `core_object_count` with `oql`, and an OQL string given as an external key's value in a write
(`ExternalKeyPolicy`). Each tool asks `UserRights` in its own source (ADR 0014); the walk of the parsed tree is the one the
exclusions already stand on (`ExclusionSearches::ClassesNamed()`, ADR 0012).

Rejected: parity with the console. iTop's search answers these joins, but the console is the account's own screen and the
person reading it chose the query; here a steered agent chooses it, and a join is a yes/no oracle over `UserLocal`,
`URP_UserProfile` and `PersonalToken` for whoever steers it. The channel is narrower than the console on purpose, as the
exclusions are (ADR 0012).
Rejected: refusing only the credential classes. A list of names goes stale with the next iTop version, and the rule "a class
is readable or it is not in the query" needs no list.

**Operator-visible.** A query that joined or sub-queried a class its account may not read, which was served, is now refused
and says so as a direct read does. An account's own joins over classes it reads are unchanged.

Enforced by: `OqlJoinReadTest` (integration, with a `Support Agent` account: the refused joins and sub-queries on each of the
three routes, in the words of the direct read; a join over readable classes still answered).

## Amendment 1 — a filter an administrator defined is computed as iTop computes it (2026-12-04)

- Decided by: Guy Couronne, 2026-12-04 ("go for it then"), after the comparison of a caller-written query with a filter an administrator
  defines, for `core_object_allowed_values` ([0027](0027-the-objects-a-key-accepts-are-a-tool-and-a-refusal-says-them.md)).

This record is unchanged for every route that takes OQL **from the caller**. The value-set filter of an external key (`agent_id`: members of the
ticket's team; `service_id`: the services of the organisation's contracts) is not the caller's: it is computed the way iTop computes it, intersected
in portal mode with the portal's scope, with silos ignored where that scope says so, and **a class it only joins that the account may not read does
not refuse it**. The class the key points at is still read-checked as a search reads it, and what the operator excluded among everything the filter
names is still absent (ADR 0012).

- **The oracle this record closed needs a caller-chosen condition.** Here the caller controls the object's own values, which are checked as a write
  checks them before they bind `:this` (writable, allowed, readable, in the portal's form and scope), and `contains` on the target class's name.
- **The result is the list the portal's form or the console's autocomplete already shows that user.**
- **The residual:** membership in the administrator's set (whether an object is in it, which the filter's join decides), and `ignore_silos` as the
  portal does it.

Enforced by: `ObjectAllowedValuesTest` (a foreign `org_id` refused before it binds; a filter over an excluded class gives no list; a filter that joins
a class the account may not read is still computed).

## Amendment 2 — a key inside a list's row is an id, and a criteria object is a search (2026-12-10)

- Decided by: Guy Couronne, 2026-12-10 ("fix all"), on the independent review of that day (R35-11, R35-4) and the live check that found the same (R36-1).

This record covered an OQL string given as an external key's value, and only where the key is an attribute of the object written. The same string in a
key of a list's row (`contacts_list: [{"contact_id": "SELECT Person … JOIN UserLocal …"}]`) went to iTop unchecked in console mode, and so did a
criteria object, at any depth. A dry run was accepted when it matched one object and refused otherwise.

- **A key in a row takes an id**, in console mode as portal mode already did. A caller finds the object first.
- **A key of the object itself still takes a query or a criteria object.** The criteria are held to what `core_object_search_by_class` holds its filters
  to: the class readable, no attribute that is excluded or that may not be searched. A key among them is held to this same rule.
- **iTop does not run the search again.** Its own lookup has none of these rules, so the write is given the id that was found.

Rejected: checking a query in a row as one on the object is checked. It keeps a form nobody documented, for a set whose rows read as ids.

Enforced by: `ConditionRoutesContractTest` (unit suite) and `LinkRowGuardTest` (integration suite, on the list of tests that may not skip).
