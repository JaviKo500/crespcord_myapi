# Tests

Three behaviour layers, a contract layer and a static one. The three behaviour
ones were all built covering the 5 JSON endpoints of `/api/v1/auth` documented in
[`docs/auth.md`](../docs/auth.md); the contract layer (SPEC 123, extended by
SPEC 124) is about the module's own structure and belongs to no endpoint, and
the static one (SPEC 124) runs no code at all. The HTML page
`GET/POST password/reset` was out of scope in `specs/auth/21-auth-testing.md`;
since SPEC 73 it is unit-tested in full — its four renderers and its three
request handlers, up to the first `db_select()`.

| Layer | Location | Framework | Runs against |
|---|---|---|---|
| Unit | `tests/unit/` | PHPUnit (standalone) | Nothing — pure functions only |
| Contract | `tests/unit/ModuleContractTest.php`, `tests/unit/EndpointContractTest.php` | PHPUnit (standalone) | The module's own source, `myapi.info`, and its routing table |
| Static | `phpstan.neon` | PHPStan (level 1) | The sources, without running them |
| Integration | `tests/integration/` | SimpleTest (`DrupalWebTestCase`) | SimpleTest's own sandbox install |
| E2E | `tests/e2e/` | Postman/Newman + Node | Production (`https://crespcord.lamotora.com`) |

Since SPEC 123 the unit and contract layers run on **every push and pull
request**, under PHP 8.3; SPEC 124 added coverage measurement and the static
layer to the same trigger — see "Continuous integration" below.

---

## Continuous integration

`.github/workflows/tests.yml` runs on every push to any branch and on every pull
request, on **PHP 8.3** — the version production runs, and the reason the job
exists at all: `php -l` on a developer machine running a newer PHP proves
nothing about the target, because newer syntax parses fine there. Two jobs, kept apart
because they fail for unrelated reasons and which one went red should be
readable without opening the log.

**`unit`** — lint, suite, coverage:

1. `composer install` (Composer packages cached on `composer.lock`).
2. `php -l` over every `.php`, `.inc`, `.module`, `.install` and `.test` in the
   repository — 181 files.
3. `vendor/bin/phpunit --coverage-clover coverage.xml`, the whole unit suite,
   with `pcov` as the driver.
4. `php scripts/coverage-gate.php`, which decides whether the numbers are still
   acceptable — see "Coverage gate" below.

**`static`** — `vendor/bin/phpstan analyse` at level 1; see "Static analysis"
below. Locally, `scripts/run-static-analysis.sh` (or `.ps1`) is the same thing
with the `composer install` in front.

The integration and e2e layers stay out: they need a live Drupal site, real
credentials and an IMAP mailbox, and they keep their `scripts/run-*.sh` runners.

**Locally**, `scripts/install-git-hooks.sh` (or `.ps1`) points `core.hooksPath`
at the versioned `scripts/hooks/`, which adds a pre-commit hook: it lints the
**staged** content of every PHP file being committed — not the working tree, so
a fix that is written but not added cannot make a broken commit look clean — and
then runs the unit suite. About two seconds. `git commit --no-verify` skips it;
CI does not.

---

## Contract tests

`ModuleContractTest` (SPEC 123) asserts what the module IS, not what a function
does: that the routing table points at functions that exist **in the files it
says they are in**, that every `.inc` is declared in `myapi.info` and every
`files[]` entry exists, that every endpoint lives under `api/v1/` and has a
section in `docs/`, that no dispatcher is left unrouted, and that the two
prohibitions a grep can see — raw JSON output and PHP 8 code — still hold.

The reason it is its own class is that none of those failures is visible from a
unit test of a resource. A route whose `'file'` names one `.inc` while the
callback lives in another is a green suite and a 404: every test calls its
dispatcher by name, and the dispatcher is fine. Same for an `.inc` missing from
`files[]` — it works on the machine where another route already pulled it in.

It reads the routing table by requiring `myapi.module` and calling
`myapi_menu()`, which is what the constants block at the end of
`bootstrap.php` is for. `I18nTest` carries the same idea for the message
catalogue: every key the module passes to a response helper must exist in it,
and every key in it must be reachable from the module.

`EndpointContractTest` (SPEC 124) is the dynamic half of the same idea: it takes
that routing table and **calls** every callback in it, once per HTTP method, to
assert the two things that are true of all of them at once.

**Authentication.** Every route declares `'access callback' => TRUE`, because
Drupal's permission system knows nothing about bearer tokens: the whole security
boundary is that each callback calls `myapi_auth_require_access_token()` before
it does anything, which is 58 hand-written calls across 20 files. An endpoint
that forgets the line fails no test — every test seeds a token row, so the guard
is never the thing under test — and it does not 500 in production either. It
answers, to anyone. The class asserts that all 53 routed path+method pairs answer
`401 missing_authorization` with no header and `401 invalid_token` with an
unknown one, against a five-entry allowlist (`ping`, login, refresh, and the two
password endpoints) that is itself checked for stale entries. Two further cases
assert that the guard runs *first*: with no header, no table is queried at all;
with a rejected token, the only table queried is `my_api_tokens`. A resource that
loads its rows and *then* authenticates answers the same 401 and fails those two.

**The method matrix.** The dispatcher pattern is copied by hand into every
resource, and the branch that gets lost in the copy is the `else`: a dispatcher
that forgets it serves its GET handler to a DELETE. 36 test files already assert
405 for their own resource, which is 36 chances to forget the 37th. The class
asserts, for every route, that each of the seven HTTP methods it does not
implement answers `405 method_not_allowed` in the envelope, and that each one it
does implement is really wired.

Why dynamic when the rest of the contract layer is static: a static walk can
prove the guard's name appears somewhere under a dispatcher, and that is not the
question — the question is whether it is on the path the request takes, and a
dispatcher whose GET branch authenticates and whose POST branch does not passes
any reasonable grep. What makes calling it possible with no fixtures is that the
guard bails before it queries anything, which the class asserts rather than
assumes.

What it cannot say: nothing there proves an *authenticated* request is
*authorised*. That a token from condominium A cannot read condominium B's rows
needs real fixtures per resource, and stays with each resource's own test — and,
for the SQL half, with `tests/integration`.

---

## Static analysis

`vendor/bin/phpstan analyse` (SPEC 124), configured in `phpstan.neon`, at
**level 1**, over `includes/`, `resources/`, `myapi.module` and `myapi.install`.

It closes a gap that is wider on Drupal 7 than on most stacks. `php -l` proves a
file parses and the suite proves the lines it reaches behave — and in between
there is no autoloader and no imports: every call in this module is a bare global
function name resolved at runtime, across 757 of our own functions in 60 files.
A renamed helper whose old name survives in one caller, a typo in a function
name, a variable spelled two ways in the same function: all of them parse, none
is caught by a test that does not happen to walk that line, and each is a white
screen on the request that reaches it. Level 1 also checks argument counts
against our own signatures.

It reports **zero** today, which is what makes it a gate rather than a report:
the next error it prints is new.

`tests/stubs/drupal7.stub.php` is what makes it possible. Drupal core is not in
this repository and never will be — the module is deployed into a site that
already has it — so without help PHPStan reports all 1,453 core calls as unknown
and the signal is gone. The stub declares the 114 core functions, 5 classes and
17 constants this module names, and **nothing else about them**: every parameter
is variadic, every return is `mixed`. It is not a model of Drupal and must not
become one; a transcribed signature that is wrong is a CI failure on correct
code. Nothing loads the file — it is named under `scanFiles`, which PHPStan reads
and never includes.

Adding a Drupal core call therefore means adding a line to that stub, on purpose:
Drupal 7 has been end-of-life since January 2025, and a deliberate stop to
confirm a function exists in 7.x — rather than being remembered from a later
version — is worth the one line.

Level 2 currently reports 260, of which 199 are `SelectQuery` and
`SelectQueryInterface` — clearing them means modelling core's database layer in
the stub, against that file's own rule — and the other 61 are one false positive:
PHPStan does not know `myapi_error()` ends the request, so it reads
`if (!$row) { myapi_error(...); }` as falling through and reports every
dereference after it. Raising the level is real work with a real payoff, not a
knob to turn on a whim.

---

## Coverage gate

`scripts/coverage-gate.php` (SPEC 124) reads the Clover report the suite writes
and fails the build on two rules. The measured scope is `includes/` and
`resources/`, declared in `phpunit.xml`: the code the unit suite actually runs.
`myapi.install` and `myapi.module` are out — update hooks and Drupal hooks need
a live site to execute, and counting them would move the number without
measuring a test.

**Rule 1, the sharp one: a file that no test executes at all fails the build, by
name.** That is the failure a green suite of 3,600 cases is structurally blind
to — a resource that arrives with no test breaks nothing that exists, and the
percentage does not catch it either, because one new file among sixty moves the
total by less than the noise between two commits. The check fires the day the
file is added, when writing the test is still cheap. `UNCOVERABLE` in the script
is its allowlist and holds one entry, `includes/myapi.mailsystem.inc`, which
extends a Drupal core class at file scope and cannot be loaded outside a site at
all; like the suite's other allowlists it is checked for stale entries in both
directions.

**Rule 2, the blunt one:** the total may not fall below `COVERAGE_FLOOR`. It is a
**ratchet**, not a target — deliberately set below where the suite stands so that
introducing it did not turn CI red, to be raised to whatever CI prints, less a
point or two of slack. The gate prints the total and the twelve weakest files on
every run, passing or failing, which is what makes raising it a one-line diff a
reviewer can argue with.

What neither rule can say: a covered line is a line that **ran**, not a line
whose behaviour was asserted. 100% here would still be compatible with a suite
that calls everything and checks nothing. It is a floor under the tests, not a
measure of them.

---

## Unit tests

**Since SPEC 121 this layer covers every resource of the module**; the paragraphs
below are the historical record of how it got there, spec by spec, and the
"Scope note" at the end of this file states where it stands today.

Originally it covered only the functions that don't touch the database or
Drupal APIs:
token generation/hashing (`includes/myapi.token.inc`), bearer header parsing
(`includes/myapi.auth.inc`), the length-validation early-returns of
`myapi_auth_password_reset_execute()` (`resources/auth.resource.inc`), the
reservation grid/availability arithmetic (`includes/myapi.reservation_*.inc`),
since SPEC 50 the cancellation-reason validation plus the notification and
email texts that carry the reason, and since SPEC 59 the two pure functions
behind editing a claim transaction
(`includes/myapi.claim_transaction_admin.inc`):
`myapi_claim_transaction_transaction_form_alter()`, the FAPI walk that
disables `field_claim` and appends the redirect handler, and
`myapi_claim_transaction_edit_form_submit_redirect()`, which reads that field
off the saved node. Its sibling `myapi_claim_transaction_edit_link()` is
`node_load()` + `node_access()` and therefore stays out, like every other
Drupal-dependent function here — `tests/unit/ClaimTransactionEditTest.php`
says so in its docblock rather than omitting it silently.

Since SPEC 60, `tests/unit/ClaimTransactionTitleTest.php` covers
`myapi_claim_transaction_title()`, which composes the autogenerated title of a
`claim_transaction` (`Reclamo #128 · En proceso · 03/08/2026 14:30 ·
comentario…`) out of four values it receives already resolved. Taking the
values instead of the node is what keeps it in this layer: the Field API half
lives in `myapi_claim_transaction_set_title()`, which stays out, together with
the `hook_node_presave()` glue that calls it and the `myapi_update_7020()`
backfill. `ClaimTransactionEditTest` grew four cases in the same spec, for the
native "Título" field that alter now hides.

Since SPEC 61, `tests/unit/ClaimTransactionInitialCommentTest.php` covers
`myapi_claim_transaction_initial_comment()`, the acknowledgement text the
automatic initial transaction of a claim is born with, whose only variable part
is the noun taken from `field_claim_type`. Same split as above: reading that
field off the node and saving the transaction is
`myapi_claim_transaction_create_initial()`, which stays out of this layer. Its
last case composes a title out of the comment, so the two SPEC 60/61 functions
are also checked together.

Since SPEC 68, `tests/unit/ClaimNotificationTest.php` covers the pure half of
`includes/myapi.claim_notification.inc`: the noun taken from
`field_claim_type` (`myapi_claim_type_label()` / `..._noun()`), the four status
labels of SPEC 62's catalogue (`myapi_claim_status_label()`, which answers
`NULL` for anything it cannot resolve), the 80/120 cuts with `…`
(`myapi_claim_excerpt()`) and the **four title/body pairs** of the push and
inbox texts — creation and publication, transaction to the requester and
transaction to the neighbours. The degraded shapes are the point of the class:
an empty comment, a status with no resolvable label, an unknown claim type and
an empty subject each drop their line or their clause instead of leaving a
dangling separator, and two cross-cutting cases assert that no text ever prints
a `YYYY-MM-DD` date and that the first line of a body can never be reached by
`myapi_onesignal_truncate_body()`'s 200-character cut. Same split as above: the
Field API half (`myapi_claim_notification_row()`), the recipient resolvers
(`db_select()` plus `myapi_condominium_member_uids()`), the three detectors and
the three orchestrators all stay out, and the class docblock names them one by
one rather than omitting them in silence. This file needed **no new stub** in
`bootstrap.php`: its only Drupal calls are `t()`, `format_date()` and
`truncate_utf8()`, all already there.

Since SPEC 73 the layer also covers four things that are pure but were never
reached, three of them shared by every resource rather than by `auth` alone:

- `tests/unit/RequestValidationTest.php` — `includes/myapi.request.inc`: the
  presence check (`myapi_request_require_fields()`), the presence+type+length
  check (`myapi_request_require_strings()`), the lax date-range filter
  (`myapi_valid_iso_date()` / `myapi_parse_date_range_param()`) and the thin
  readers over `$_SERVER`/`$_POST`. These are the validators the whole API
  funnels its input through, so a change here changes every endpoint at once.
  They had gone untested because they reject by calling `myapi_error()`, which
  never returns — see the stub note below. Two behaviours are **pinned rather
  than fixed** and say so in their docblocks: length is measured in bytes
  (`strlen()`, matching the 255-byte column) and is measured *without*
  trimming, though emptiness is judged *with* it. Where the limit is editorial
  instead of structural the resources deliberately don't use this helper —
  `myapi_claim_validate_close_reason()` counts characters (SPEC 70) and
  `ClaimCloseReasonTest` asserts the opposite outcome for the same input.
- `tests/unit/I18nTest.php` — `includes/myapi.i18n.inc`. The parity cases are
  the point: a key present in `es` and missing from `en` doesn't fail, it
  silently ships the raw key (`reservation_overlap`) to the app's screen. The
  class reads the key list out of the source of `myapi_t()` by reflection
  (the catalogue is a local array, so there is no runtime handle) and asserts
  that both languages carry the same keys, the same `@placeholder` set per
  key, no duplicates, and no key resolving to empty. `myapi_get_lang()` is
  tested with `@runInSeparateProcess`, one case per process, because it
  memoises the resolved language in a static that no test can reset.
- `tests/unit/AuthUserPayloadTest.php` — `myapi_user_build_payload()`,
  the `data.user` sub-object login, refresh and `users/me` share so they cannot drift
  apart. The app picks its screens off `data.user.roles[].uid`, so the int
  casts and the list (not object) shape of `roles` are the assertions that
  matter; the payload is compared whole, which pins the key order too.
- `tests/unit/UserProfileEndpointTest.php` — `GET` and `PUT /api/v1/users/me`
  (SPEC 141). The `PUT` cases call `myapi_user_me_update()` with the body as an
  argument, because `myapi_request_body()` reads `php://input`; the token half
  goes through the dispatcher. Saves are asserted on the `$edit` that reaches
  the `user_save()` stub (`$GLOBALS['myapi_test_user_saves']`), and the 429 on
  the counting mode of the `flood_is_allowed()` stub
  (`$GLOBALS['myapi_test_flood_counting']`). `tearDown()` calls
  `myapi_set_user_lang(NULL)`: the middleware registers the token user's
  language, and in a test process the request never ends.
- `tests/unit/PasswordResetPageTest.php` — the whole `password/reset` page: the
  four renderers (`..._html_shell()`, `..._html_message()`, `..._html_form()`,
  `..._page_script()`) and the three request handlers (`..._page()`,
  `..._page_get()`, `..._page_post()`). This is the only screen of the project
  a real user looks at and the only place an attacker-supplied value (the
  token, straight off the query string) is printed into a document, so the
  escaping cases — `check_plain()` on the token and the error message,
  `rawurlencode()` before it on the deep link — are what the class is for, and
  the handler cases prove that escaping is applied on the real route and not
  only when a renderer is called by hand.
- `tests/unit/ResponseEnvelopeTest.php` — `myapi_respond()` and `myapi_error()`
  themselves. The envelope CLAUDE.md calls "no exceptions" had never been
  asserted anywhere, because both functions end in `drupal_exit()`. These cases
  run the REAL helpers and assert the REAL bytes they print — envelope shape
  and key order, status codes, the optional translated `message`, and the
  `JSON_HEX_*` escaping `drupal_json_encode()` applies to every response.
- `tests/unit/FloodTest.php` — `includes/myapi.flood.inc` (SPEC 06), which
  until now had exactly **one** test in the whole project, over seven
  counters. What these functions are responsible for is arithmetic over Drupal
  variables, and the failure mode is silent by construction: a misspelled
  variable name falls back to the catch-all 10/3600 and a swapped
  threshold/window still returns a boolean. The class carries the seven
  documented thresholds transcribed from SPECS 06/07 — a second, independent
  statement of the numbers — and two cases read the real call sites in
  `auth.resource.inc` to check that each event uses its own variables and that
  no counter stopped being consulted.
- `tests/unit/PingTest.php` — `resources/ping.resource.inc` (SPEC 01), the
  reference resource every other one is copied from, which had no coverage in
  any layer.
- `tests/unit/AuthEndpointGuardsTest.php` — the guards in front of the 5 JSON
  endpoints: method routing (all POST-only), the flood gate, and the first
  validation gate of each. **Read the scope carefully**: this covers each
  endpoint up to its first `db_select()` and no further. Credentials, token
  lookups, rotation, the email and the password write remain entirely
  `tests/integration`'s job.
- `tests/unit/AuthLoginIdentifierTest.php` (SPEC 120) — logging in with an
  email address: `myapi_user_load_by_identifier()` (which column is queried, in
  which order, and when the second one is skipped) and
  `myapi_auth_login_flood_subjects()` (which counters one attempt is charged
  against). The second is the half worth having here — a rate limit that
  silently doubles still answers `200` to every legitimate login, so nothing
  but an assertion catches it. The `user_load_by_name()` / `user_load_by_mail()`
  stubs it needs read the same `$GLOBALS['myapi_test_users']` fixture
  `user_load()` does, and compare case-insensitively because the real ones run
  under a `_ci` collation.
- `tests/unit/TokenTest.php` grew the three TTL resolvers. Nothing asserted
  them at any layer before — the integration suite executes them but never
  reads their value, and `expires_in` is not checked anywhere — so a typo in a
  variable name would have pinned a TTL to its default for ever.

SPEC 73 also made the one production change this layer has ever caused, and it
came from a failing test: `myapi_valid_iso_date()` matched `"2026-08-06\n"`,
because PCRE lets `$` match just before a trailing newline, and returned the
value **with** the newline still in it. The pattern now carries the `D`
modifier.

Since SPEC 74 the layer also covers **the whole of `GET /api/v1/units`** (SPECS
08/09/10), which is the first resource here whose functions start at a
`db_select()`. Three classes:

- `tests/unit/UnitBuildPropertiesTest.php` — `myapi_unit_build_properties()`,
  the one pure function of the endpoint: the grouping by condominium, the drop
  of a unit whose parent condominium is not visible, the NULL of every value
  that may be missing, and the casts (a result row carries `"92.00"` and `"3"`
  as strings, and the app reads numbers).
- `tests/unit/UnitQueriesTest.php` — the four fetchers plus
  `myapi_unit_related_nids()`: the maps they build, the fallback chains
  (`field_ocupantes` before `field_ocupante`, `"nombre apellidos"` before
  `users.name`), the early returns that skip a query for an empty input, and
  the shape of the SQL built.
- `tests/unit/UnitEndpointTest.php` — `myapi_unit_dispatch()` and
  `myapi_unit_list()` end to end: the dispatcher is called the way
  `hook_menu()` calls it and the assertions read the printed JSON and the
  status code, including the five ways an access token can fail and the two
  ways its user can.

**Read the scope carefully.** `db_select()` in `bootstrap.php` is a *fixture
query builder*, not a database (its `@file` block states the rules in full).
What runs for real is every line of production PHP after the query; what is
asserted structurally is the SQL *built* (`type`, `status`, `deleted = 0`,
`entity_type`, the `IN` list, the `ORDER BY delta`); what is not covered at all
is the engine's own semantics — whether a `LEFT JOIN` over a multi-value field
duplicates a row is a question only `tests/integration` can answer. Because a
fake can make a suite green without proving anything, SPEC 74 verified the
harness by mutation: seven deliberate breakages of `resources/unit.resource.inc`
and `includes/myapi.unit_access.inc`, each one caught. The spec lists them, and
lists the one equivalent mutant that correctly does *not* fail.

SPEC 74 also pinned a fact about the response that is documented in
`docs/unit.md` and changes nothing in production: `json_encode()` prints a float
with no fractional part as an integer literal, so `area_m2` travels as `92` for
one unit and `15.5` for the next.

Since SPEC 76 the layer also covers **the whole of `GET /api/v1/banks`**
(SPEC 18), the one resource that reads the taxonomy API instead of a table. Two
classes:

- `tests/unit/BankBuildItemTest.php` — `myapi_bank_build_item()`, the pure
  mapper: the three documented keys and their order, the `(int)` cast of the
  `tid`, the `check_plain()` of both texts, and the empty description that must
  travel as `""` and never as `null`.
- `tests/unit/BankEndpointTest.php` — `myapi_bank_dispatch()` and
  `myapi_bank_list()` end to end: the 405 that costs no query, the access-token
  guard (SPEC 18 made this catalogue non-public because the descriptions carry
  account numbers, and every rejection case asserts the vocabulary is never even
  loaded), the two degraded paths that both answer `200 {"banks":[]}`, and the
  ordering.

Since SPEC 77 the layer also covers **the claims domain** (SPECS 55–71), the
largest one in the module: six classes, 255 cases.

- `tests/unit/ClaimEndpointTest.php` — `GET /api/v1/claims` and
  `GET /api/v1/claims/%` end to end. Its reason to exist is the visibility rule
  of `myapi_claim_base_query()` — condominium of the reader AND (public OR filed
  by them) — which is what stands between a resident and their neighbours'
  private claims, and had no test in any layer.
- `tests/unit/ClaimWriteGuardsTest.php` — the three write paths and the ORDER of
  their guards: 403 before 409, both before the body.
- `tests/unit/ClaimFileAccessTest.php` — `includes/myapi.claims_files.inc`
  (which had zero tests) and the binary endpoint that serves the private files.
- `tests/unit/ClaimNotificationRowTest.php` — the resolved row every text reads,
  the three detectors that decide whether anything is sent, and the audience.
- `tests/unit/ClaimsAdminPageTest.php` — the back-office listing, including the
  `->addTag('node_access')` that is the only thing scoping it per condominium.
- `tests/unit/ClaimTimelineTest.php` — the transactions timeline, the edit link
  and the status-date validator.

That spec is also where the layer's stub set grew the most: `db_or()`/`db_and()`
condition groups, `addTag()`/`extend()`/`limit()`, `field_info_field()`,
`node_load()`, `file_load()`, `node_access()`, `l()`, `drupal_static()`,
`file_transfer()` and — the ones that need the loudest disclaimer — `node_save()`
and the `file_usage_*` family **as recorders**. A test can assert the node the
resource handed to `node_save()`, which is the whole contract of
`myapi_claim_build_node()`; it can never assert that Drupal stored it, that
`hook_node_insert()` created the initial transaction, or that the closing sync
moved the claim's status. SPEC 77 verified all of it by mutation — 26 deliberate
breakages, 26 caught, two of which survived the first pass and got the tests
corrected — and lists three things it deliberately leaves out: the file-upload
path, the happy path of `PUT /claims/%/close` (its JSON body cannot be injected,
because `myapi_request_body()` reads `php://input` and memoises it), and the
notification orchestrators.

Its two stubs — `taxonomy_vocabulary_machine_name_load()` and
`taxonomy_get_tree()` — are the same kind of fixture as `db_select()`: they
answer what `myapi_test_taxonomy_seed()` seeded and record every call with its
arguments (read them back with `myapi_test_taxonomy_calls()`). What they do not
do is build a tree: hierarchy, weight order and term access are Drupal's.
SPEC 76 verified the harness by mutation as well — eighteen deliberate
breakages of `resources/bank.resource.inc`, each one caught, plus one equivalent
mutant that correctly does not fail — and recorded three findings: the shipped
`sort` orders by `name` and not by `id` as `specs/banks/18-banks-list.md` still
said (the spec now carries an erratum; `docs/bank.md` was always right),
`strcasecmp()` sorts accented initials after every ASCII name, and the ordering
is applied over the already-escaped text.

Since SPEC 94, `tests/unit/ServiceTransactionAdminTest.php` covers the pure
half of the marketplace's back-office timeline
(`includes/myapi.service_transaction_admin.inc`): the author cell, the six
cells of a table row, the `AAAA-MM-DD HH:MM` validator, the two FAPI walks
(`field_request_status` to `#disabled` on the request's form,
`field_request`'s nested `target_id` on the transaction's) and the redirect
back to the request. Three of its cases are guards rather than checks of
today's output — the status date must never be passed through `strtotime()`
(the field is `tz_handling = 'none'`, so a conversion would shift a naive local
time), every delta of every langcode must be locked and not just the first, and
the redirect handler must be appended last. Same split as everywhere else here:
the timeline query, the two link builders, the status sync, the two submit
handlers that save or delete and the two access callbacks stay out — they are
`db_select()`, `node_load()`, `node_save()` and `node_access()` — and the class
docblock names them one by one rather than omitting them in silence. The two
link builders are still *reached*, because the table builder calls them, so the
`node_access()` fixture is left answering `TRUE` by default and one case pins
the empty cell a denied delete produces.

That spec also **rewrote a guard instead of deleting it**:
`ServiceTransactionTest::testNodeInsertHasNoServiceTransactionBranch()` existed
to make adding that branch a deliberate, visible act (SPEC 92). SPEC 94 added
it, the guard fired, and it now pins the branch *and* the only function it may
delegate to — plus a second one asserting `myapi_node_update()` still has no
`'service_request'` branch, which is the half the status sync actually depends
on to not loop. This file needed **no new stub** in `bootstrap.php`.

**Run one class in isolation** when you touch this layer —
`vendor/bin/phpunit --filter FloodTest`. Every class here passes alone as well
as in the suite, which is what keeps the globals the stubs read
(`myapi_test_variables`, `myapi_test_flood_*`, `myapi_test_ip`) from turning
into order-dependent state. Five classes assert `myapi_get_lang() === 'es'` in
`setUp()` for the same reason: the language is memoised in a static for the
whole process, so a file that resolved it to `en` first would silently change
what every later class expects.

**Prerequisites:** PHP 8.3, Composer.

**Run:**

```bash
scripts/run-unit-tests.sh    # or .ps1 on Windows
# equivalent to:
composer install --no-interaction && vendor/bin/phpunit
```

**Design constraint — `tests/unit/bootstrap.php`:** the production `.inc`
files are `require`d directly, outside Drupal, with no copies. The only
Drupal-level call any of them makes at file scope (not inside a function) is
`module_load_include()`, at the top of `resources/auth.resource.inc`.
`bootstrap.php` stubs it as a no-op so the `require` succeeds. **If a future
change adds another file-scope call to a Drupal function** in one of the
`.inc` files exercised here, this stub needs to grow to cover it too, or the
`require` will fatal.

`bootstrap.php` also stubs four text helpers Drupal would provide —
`drupal_strlen()`, `check_plain()`, `decode_entities()` and `format_date()`
with the `'custom'` type — each a faithful one-liner over the PHP function
Drupal itself wraps. Unlike the one above, these are called from *inside* the
functions under test (the cancellation-reason validation and the notification
and email texts of SPEC 50). It also stubs `drupal_get_path()` and sets
`$base_url` (SPEC 54): `myapi_mail_logo_url()` builds the email header logo URL
out of both, and every HTML email template calls it, so without them the whole
email suite fatals. `element_children()` (SPEC 59) is the newest of this kind:
it is the only Drupal function
`myapi_claim_transaction_transaction_form_alter()` calls from inside, to walk
the `langcode`/`delta` levels of the `field_claim` widget. The stub leaves out
the `#weight` sort of the original — which `myapi` never asks for — and adds an
`is_int($key)` guard the original lacks, because a widget's deltas are integer
keys and `$key[0]` on an `int` raises a PHP 7.4 warning; an integer key is
never a `#property`, so the branch is faithful rather than a deviation.
`form_load_include()` (SPEC 59 too) is stubbed for its **bookkeeping** half
only — recording the file in `$form_state['build_info']['files']`, which is
what lets a `#submit` handler living in an `.inc` survive a cached form; its
loading half is the `module_load_include()` no-op above. `truncate_utf8()` and
its dependency `drupal_substr()` (SPEC 60) reproduce core's algorithm — the
ellipsis discounts its own character, `$min_wordsafe_length` bounds the search,
and a string with no boundary in range is cut hard — with one declared
divergence: core finds the cut with its `PREG_CLASS_UNICODE_WORD_BOUNDARY`
class and the stub uses `\s`. Every fixture in `ClaimTransactionTitleTest` cuts
on a plain space, where the two agree. `variable_get()` and `url()` (SPEC 73)
are the last two of this kind: the reset page reads its deep-link base out of a
variable and builds its form action with `url()`, and neither has any meaning
outside a site. `variable_get()` answers the call site's default unless the
test put a value in `$GLOBALS['myapi_test_variables']` first — the same two
outcomes a site with and without an override produces. Up to SPEC 73 these stubs kept the suite's rule
intact: no database, pure logic only, and anything running `db_select()`,
`node_load()` or the mail queue stayed out — that is why
`myapi_reservation_calendar_rows()` and
`myapi_reservation_enqueue_admin_mails()` have no unit test.

**SPEC 74 moved that line, once and deliberately**, with `db_select()`,
`user_load()` and `REQUEST_TIME`. The rule now reads: no *database*, but a
function that reads one is testable here **through fixtures**, for the part of
it that is PHP. `MyapiTestSelectQuery` answers the rows a test seeded with
`myapi_test_db_seed()`, applying the conditions and the `ORDER BY` over the
columns the fixture carries and projecting the fields the query asked for; it
records every call in `$GLOBALS['myapi_test_db_queries']` (read them back with
`myapi_test_db_queries()`), and it throws on any query method it does not
support, so an unhandled `groupBy()` fails loudly instead of passing for the
wrong reason. Joins are recorded, never resolved: a joined column is seeded flat
on the row under the alias the query gives it. `node_load()` and the mail queue
are still out.

**The three stubs that opened the biggest door** are `drupal_exit()`,
`drupal_add_http_header()` and `drupal_json_encode()` (SPEC 73). Everything
that *answers* in this module — `myapi_respond()`, `myapi_error()`, and through
them every dispatcher and the whole `password/reset` page — ends by printing a
body and calling `drupal_exit()`, which is why none of it could be tested here
before. With that trio stubbed, the body goes to an output buffer, the status
goes to a recorded header, and "and then the request ends" becomes a thrown
`MyapiExit`. `myapi_test_capture()` is the single helper that knows this: it
returns `output` / `json` / `status` / `headers`, and closes the buffer in a
`finally` so a callable that throws something else — a real bug in the code
under test — cannot swallow the rest of the suite's output. **Never nest one
capture inside another**; the inner one consumes the buffer and the outer sees
an empty string. `ip_address()` and the three Flood API functions are the same
idea for `myapi.flood.inc`: they record every call so a test can assert the
threshold, window and identifier it was handed.

Worth stating because it is not free: `myapi_user_fetch_profile_fields()` is
the one stub here that replaces a **myapi** function rather than a Drupal one
(it returns a row the test controls instead of running four `LEFT JOIN`s,
because what SPEC 73 tests is that function's *consumer*). The real definition
in `includes/myapi.user.inc` is **not** `function_exists()`-guarded, so a
future test file that `require`s that `.inc` will fatal with *"Cannot
redeclare"*. That is deliberate, and `bootstrap.php` says so in its `@file`
block, which is where the fatal points.

---

### The harness since SPEC 121

`bootstrap.php` grew in five directions, each documented in its own block inside
the file:

1. **The write side APPLIES instead of throwing.** `db_insert()`, `db_update()`,
   `db_delete()` and `db_merge()` now modify `$GLOBALS['myapi_test_db']` and
   answer the affected-row count, which is what makes an endpoint that *writes
   and then answers* observable — the idempotence of
   `PUT /notifications/%/read`, the `marked` counter of `read-all`, the row a
   fan-out inserted. Every call is still recorded in
   `$GLOBALS['myapi_test_db_writes']` with the same `['call', 'table']` shape it
   always had. **It is not a database**: no types, no constraints, no
   transactions, no cascades, and a naive `max+1` for ids.
2. **A failing write is now asked for out loud.** `myapi_test_db_fail_writes('<table>')`
   makes every write to that table throw, which is how the best-effort contract
   of the notification triggers is proven now that writes succeed by default.
3. **A parser for compound `where()` fragments**, because the reservation
   resource writes `(A) OR (B AND C)`. The grammar is closed; anything outside
   it still throws rather than evaporating.
4. **`SUM()` / `AVG()`**, and the single row SQL answers for an ungrouped
   aggregate over zero rows — plus SQL's three-valued logic in every comparison,
   so `NULL <> 'x'` excludes the row the way MySQL does and not the way PHP
   does.
5. **New stubs**: `DrupalQueue` (a recorder), `file_load_multiple()`,
   `user_load_multiple()`, `drupal_mail()`, `language_default()`,
   `valid_email_address()`, `drupal_basename()`, `user_access()`,
   `user_view_access()`, `fetchAllKeyed()`, and `exists()` inside a condition
   group.

New fixture helpers, all resettable from `setUp()`:
`myapi_test_db_writes()`, `myapi_test_db_fail_writes()`,
`myapi_test_queue_items()` / `myapi_test_queue_reset()`,
`myapi_test_mails()` / `myapi_test_mail_reset()`,
`myapi_test_file_load_multiple_calls()`.

## Integration tests

Covers all 5 endpoints end-to-end (success + every documented error) via real
HTTP requests against SimpleTest's own temporary Drupal install — never by
calling the resource's PHP functions in-process.

**Design constraint:** `myapi_respond()` / `myapi_error()` both end in
`drupal_exit()`, which would kill the test runner if called in-process. Every
test in `MyapiAuthTestCase.test` goes through `curlExec()` (raw JSON, not
`drupalPost()`, which targets Drupal's Form API) — the only way to exercise
this resource from outside.

The tests are packaged as a dev-only companion module, `myapi_test`
(`tests/integration/myapi_test.info` + `.module`), so a normal deploy via
`scripts/deploy.sh` never ships test code — it only uploads `myapi.info`,
`myapi.install`, `myapi.module`, `includes/` and `resources/`.

**Prerequisites:** SSH access to the server (`scripts/crespcord.pem`), `drush`
installed there (used only to enable/disable `myapi_test`).

**Run:**

```bash
scripts/run-integration-tests.sh    # or .ps1 on Windows
```

This uploads `tests/integration/` to `sites/all/modules/myapi_test`, runs
`drush en myapi_test -y` followed by Drupal core's own SimpleTest runner, and
disables the module again at the end — **even if the test run itself fails** (a
trap/`finally` block guarantees the cleanup runs). If that cleanup also fails
(e.g. the SSH connection dropped), undo it by hand:

```bash
ssh -i scripts/crespcord.pem ubuntu@crespcord.lamotora.com \
  "cd /var/www/html && sudo -u www-data drush dis myapi_test -y"
```

**Design constraints — discovered while getting the suite green** (all against
the production server, Drush 8 / PHP 7.4):

- **The runner is `scripts/run-tests.sh`, not `drush test-run`.** Drush 8
  dropped the `test-run`/`test-clean` commands that Drush 5/6 shipped; Drupal
  core's native runner is the supported path:
  `php scripts/run-tests.sh --class MyapiAuthTestCase --url <site>`.
- **`run-tests.sh` scans *every* `.test` file on the site to discover
  classes.** A single contrib file that does not parse under PHP 7.4
  (`sites/all/modules/rules_forms/rules_forms.test`) fataled the whole run.
  The script moves that file aside for the duration of the run and restores it
  in the cleanup block. Safe because the module is disabled and `.test` files
  only load during test runs — even if the restore is skipped, production
  runtime is unaffected. If discovery starts fataling again, lint the site's
  `.test` files (`php -l`) to find the new offender.
- **The reset email needs the mail system forced back to `TestingMailSystem`
  in `setUp()`.** `myapi_enable()` (in `myapi.install`) maps the
  `myapi_password_reset` mail key to `MyapiHtmlMailSystem`, whose `mail()`
  really sends instead of storing the message in SimpleTest's collector — so
  `drupalGetMails()` would come back empty. `setUp()` rewrites the sandbox's
  `mail_system` variable for that key only; production code is never touched.
- **Raw `curlExec()` does not refresh the parent's variables.** Unlike
  `drupalGet()`, `curlExec()` skips `refreshVariables()`, so changes the
  request thread made to variables (notably `drupal_test_email_collector`,
  which backs `drupalGetMails()`) stay invisible to the test. `myapiRequest()`
  calls `refreshVariables()` after every request, exactly as `drupalGet()`
  does.
- **Expect ~14 harmless exceptions from the contrib `entity` module.**
  `entity_metadata_convert_schema()` emits PHP 7.4 notices/warnings during the
  test bootstrap. They come from contrib code, not from `myapi` or these tests
  (no assertion is involved), but SimpleTest counts them, so `run-tests.sh`
  exits non-zero even on a fully passing run. Judge the result by the
  **`N pases, 0 fallos`** line, not the exit code.

---

## E2E tests

Covers the full `login → refresh → logout` flow, cheap non-destructive
negatives (`401`, `422`, `405`), a smoke check of `/forgot`, and — separately,
via a Node script — the full `/forgot → /reset` roundtrip against a real
mailbox over IMAP.

**Prerequisites:**
- Node.js 18+ (uses the global `fetch` API) and npm.
- A dedicated QA account on production and a mailbox with IMAP access,
  already provisioned (not created by this suite — see
  `specs/21-auth-testing.md`, "Decisiones tomadas y descartadas").

**Provisioning credentials** (never commit the real files — both are already
gitignored):

```bash
cp tests/e2e/auth.postman_environment.example.json tests/e2e/auth.postman_environment.json
# then fill in base_url, test_username, test_password, test_mail,
# imap_host, imap_port, imap_user, imap_password
```

```bash
# tests/e2e/.env — same keys, KEY=value lines, consumed by
# password-reset-roundtrip.js (it doesn't read the Postman environment file,
# since it runs outside Postman's own JS sandbox)
base_url=https://crespcord.lamotora.com
test_username=...
test_password=...
imap_host=...
imap_port=993
imap_user=...
imap_password=...
```

**Run:**

```bash
scripts/run-e2e-tests.sh    # or .ps1 on Windows
```

This runs `newman run tests/e2e/auth.postman_collection.json -e <env>`
followed by `node tests/e2e/password-reset-roundtrip.js`.

**Design constraints:**
- A reset token is never persisted in plaintext — only its SHA-256 hash, in
  `myapi_password_reset_tokens`. There is no way to read it back from the
  database; `password-reset-roundtrip.js` polls the real mailbox via IMAP
  (with retries/timeout) and extracts it from the reset link instead.
- `password-reset-roundtrip.js` resets the password to the **same value it
  already had**, so the account is left exactly as it was found and the run
  is repeatable without a second roundtrip to restore anything.
- Every negative case runs exactly once per run, far below the real flood
  thresholds (5 failed logins/h per username, 20/h per IP) — a run never
  risks locking out the test account or the runner's own IP for an hour.

---

## Scope note

`tests/integration/` and `tests/e2e/` cover `auth` only, and no back-office
screen has integration or e2e coverage in any domain.

`tests/unit/` covers **every resource of the module** since SPEC 121, which
closed the eight that had none (`payment`, `receipt`, `extra_fee`, `expense`,
`condominium`, `bulletin`, `notification`, `payment_method`) plus the reservation
endpoints, the reservation calendar, the notification fan-outs, the payment
verification workflow, the HTML email templates and the shared helpers that had
no owner. Measured over `includes/` + `resources/`: 586 of 731 functions are
exercised by name, and only 14 are unreachable from the suite — all of them Form
API callbacks and page callbacks, listed as out of scope in
`specs/_shared/121-remaining-unit-tests.md`.

That count was a proxy — a function named in a test file, which is neither
necessary (a helper reached through its dispatcher is covered without ever being
named) nor sufficient (naming it is not running it). Since SPEC 124 the real
figure is measured on every CI run and enforced by `scripts/coverage-gate.php`;
the proxy above is kept as the historical record of what SPEC 121 closed.

What the unit layer can and cannot say about a database-backed resource is
documented in `specs/units/74-units-unit-tests.md`; what it cannot say about a
WRITE is in the `MyapiTestWriteQuery` block of `bootstrap.php`. Two limitations
bound several classes and are restated in each of their docblocks:
`myapi_request_body()` reads `php://input`, which a unit test cannot write (so a
JSON-bodied create is only reachable up to its first guard), and
`file_save_upload()` is Drupal's (so upload branches stop before it).

The three-layer pattern (`myapi_test` companion module for integration, Postman
+ Node for e2e) is still meant to be replicated for the other resources in
future specs — see `specs/auth/21-auth-testing.md`, "Fuera de este spec".
