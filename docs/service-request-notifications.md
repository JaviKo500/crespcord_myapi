# Service request notifications

This is **not a REST endpoint**. It is two behaviors, each hanging off its own
POST of the service marketplace:

- **Request created** (SPEC 109), off `POST /api/v1/service-requests`: when a
  resident creates a service request from the app, the providers who can
  answer it are told. See the section right below.
- **Offer received** (SPEC 110), off
  `POST /api/v1/service-requests/{id}/offers`: when a provider bids on a
  request, its resident is told. See the
  [dedicated section](#offer-received-spec-110) further down.
- **Offer withdrawn** (SPEC 111), off
  `PUT /api/v1/service-offers/{id}/withdraw`: when a provider withdraws their
  offer, its resident is told. See the
  [dedicated section](#offer-withdrawn-spec-111) further down.
- **Offer awarded** (SPEC 112), off `PUT /api/v1/service-offers/{id}/accept`:
  when a resident awards an offer, the winning provider, every losing
  provider and the `backend` role are told. See the
  [dedicated section](#offer-awarded-spec-112) further down.
- **Request cancelled** (SPEC 113), off
  `PUT /api/v1/service-requests/{id}/cancel`: when a resident cancels a
  request, every provider whose offer was still `sent` or `selected` and the
  `backend` role are told. See the
  [dedicated section](#request-cancelled-spec-113) further down.
- **Request closed / rated** (SPEC 114), off
  `PUT /api/v1/service-requests/{id}/close`: when a resident closes a
  request, the rated provider (if there was one) and the `backend` role are
  told. See the
  [dedicated section](#request-closed--rated-spec-114) further down.

## Request created (SPEC 109)

- A request born **open** notifies **every active provider of its category** —
  one notice per provider — through push, inbox and email.
- A request born **direct** (created with `assigned_provider_id`) notifies
  **only the awarded provider**, through the same three channels.
- In **both** cases the `backend` role also receives a detail email.

`POST /api/v1/service-requests` did not change its contract: it still answers
`201` with the same nineteen-key body of SPEC 90. See `docs/service-request.md`
for the endpoint itself.

**One notice per provider, not one per batch.** `provider_id` is a column of the
inbox row, so an open request makes as many calls to
`myapi_notification_create()` as its category has active providers, each with
that provider's own accounts. An account that operates **two** active providers
of the category therefore gets **two** rows, **two** pushes and **two** emails,
with a different `provider_id` in each. That is a consequence of the model, not
an oversight: the app needs to know which provider it is entering as.

What each of those notices does NOT share is its **body**: the push, the inbox
row and the email all carry a `Proveedor` line naming the business the notice
belongs to, so the two notices of such an account read as one per business
instead of as the same message twice. The title and the subject ARE shared —
they are the headline of the event, and the event is one.

**The provider never sees the home or the person.** Not in the push, not in the
inbox row (`unit_id` is `NULL`), not in the email: no unit, no requester, no
requester email, no description. That detail belongs to
`GET /api/v1/service-requests/{nid}`, which already decides what each `viewer`
is allowed to read.

**The trigger lives in the endpoint, not in a node hook.** A request typed into
`node/add/service_request` by an operator, or created by drush or an import,
notifies nobody — the same criterion as payments (SPEC 80) and reservations
(SPEC 48), and the opposite of claims (SPEC 68), whose two creation paths made
the hook the right home. It is also why the back office is not told about
requests it created itself.

---

## Files

| File | Role |
|------|------|
| `includes/myapi.service_request_notification.inc` | All six behaviors: constants, the recipient resolvers, the pure text builders and the six orchestrators (`myapi_service_request_notify_created()`, `myapi_service_request_notify_offer_received()` (SPEC 110), `myapi_service_request_notify_offer_withdrawn()` (SPEC 111), `myapi_service_request_notify_offer_accepted()` (SPEC 112), `myapi_service_request_notify_cancelled()` (SPEC 113) and, since SPEC 114, `myapi_service_request_notify_closed()`). |
| `includes/myapi.service_offer.inc` | `myapi_service_offer_sent_offers_for_request()` (SPEC 112) and `myapi_service_offer_live_offers_for_request()` (SPEC 113) — the two read-only queries that list a cancellation's or an award's affected offers, next to `myapi_service_offer_reject_live()`. |
| `includes/myapi.notification.inc` | `myapi_notification_create()` (inbox rows + push enqueue), which SPEC 109 taught the `provider_id` and `audience` params, and `myapi_notification_role_uids()` for the `backend` audience. |
| `includes/myapi.provider_query.inc` | `myapi_provider_apply_active_conditions()` — the SQL half of "an active provider" (SPEC 83), reused as-is by the category lookup. |
| `includes/myapi.mail_queue.inc` | Generic deferred mail queue (`myapi_mail_send`), shared with every other email of the module. |
| `includes/myapi.mail.inc` | The eleven mail formatters (two of SPEC 109, one of SPEC 110, one of SPEC 111, three of SPEC 112, two of SPEC 113, two of SPEC 114) and their HTML builders, on the shared CrespCord shell. |
| `myapi.module` | Glue only: the eleven `hook_mail()` branches. |
| `resources/service_request.resource.inc` | **Three calls**: `myapi_service_request_create()`, after the `file_usage_add()` calls and before the `201`; `myapi_service_request_cancel()` (SPEC 113), after the offer sweep and before the `200`; `myapi_service_request_close()` (SPEC 114), after the rating/request/transaction writes and before the `200`. |
| `resources/service_offer.resource.inc` | **Three calls**: `myapi_service_offer_create()` (SPEC 110), after the offer/transition/transaction writes and before the `201`; `myapi_service_offer_withdraw()` (SPEC 111), after the `node_save()` and before the `200`; `myapi_service_offer_accept()` (SPEC 112), after the losers are swept and before the `200`. |
| `resources/notification.resource.inc` | Selects `provider_id` and exposes it as `deep_link.provider`. |
| `myapi.install` | The `provider_id` column (`myapi_update_7036()`, SPEC 109) and the eleven mail keys in `myapi_html_mail_keys()`, registered by `myapi_update_7037()` (SPEC 110), `myapi_update_7038()` (SPEC 111), `myapi_update_7039()` (SPEC 112), `myapi_update_7040()` (SPEC 113) and `myapi_update_7041()` (SPEC 114, no schema change either). |

After deploying, run:

```bash
drush updb && drush cc all
```

`drush updb` is **not optional**: without `myapi_update_7036()` there is no
`provider_id` column to write to, and without every update hook the mail keys
they register fall back to `DefaultMailSystem`, which delivers their HTML body
converted to plain text.

---

## Who is notified

| Request | Audience | Resolved by |
|---------|----------|-------------|
| Open (`status = open`) | Every **active** provider whose `field_categories` contains the request's category | `myapi_service_request_active_providers_for_category()` |
| Direct (`status = direct`) | Only the provider in `field_assigned_provider` | The id the endpoint already validated |
| Both | Every **active** user holding the `backend` role (email only) | `myapi_notification_role_uids('backend')` |

### What "active provider" means here

Exactly what it means in `GET /api/v1/providers`, because it is the same SQL:
`myapi_provider_apply_active_conditions()` adds the `field_license_expiry`
INNER JOIN, `node.status = 1` and `field_license_expiry_value >= REQUEST_TIME`.
So a provider that is **unpublished**, has an **expired licence** or has **no
licence row at all** receives nothing, through any of the three channels. The
comparison is `>=`, so a licence is valid throughout its expiry timestamp.

The direct branch does **not** re-check any of this:
`myapi_service_request_validate_provider()` (SPEC 90) checked it two steps
earlier in the same request, and restating the rule here would be its third
home.

### Which accounts of a provider

`field_provider_users`, filtered to `users.status = 1` and `uid > 0`. The
`proveedor` **role is not required**: the field is the source of truth of who
operates a provider (SPEC 78), so an account listed there is notified whether or
not somebody remembered to give it the role. An account listed twice on the same
provider is one recipient.

### Three empty sets that are not errors

| Case | Behavior |
|------|----------|
| A category with no active provider | Nothing is written, nothing is enqueued, the `201` is unchanged. |
| A provider with no account attached | That provider is skipped; the others are still notified. |
| Nobody holding `backend` | No detail email; everything else is unchanged. |

---

## Languages (SPEC 154)

Every push, inbox row and end-user email of this document is written in
Spanish and English. The examples in each section are the Spanish half; this
is the English one.

- **Push + inbox** carry both texts (`title_i18n` / `body_i18n`); the inbox is
  read in the language of the request. See `docs/notification.md`.
- **Emails to a resident or a provider** are written in the recipient's
  language (`users.language`), read when the mail is enqueued
  (`myapi_mail_params_for_account()`) and carried in the item as `lang`. An
  item without `lang` is Spanish.
- **Emails to the back office** (`*_admin`) stay in Spanish and ignore `lang`.
- Titles, names, comments and reasons are printed as typed. The amount text
  (`150.00 (Precio cerrado)`, `A presupuestar en sitio`) is not translated.

Push and inbox:

| `type` | `title` (`es`) | `title` (`en`) |
|--------|----------------|----------------|
| `service_request_open` | `Nueva solicitud de servicio` | `New service request` |
| `service_request_direct` | `Nueva solicitud directa para ti` | `New direct request for you` |
| `service_offer_received` | `Nueva oferta recibida` | `New offer received` |
| `service_offer_received` (direct award) | `Tu proveedor tomó el trabajo` | `Your provider took the job` |
| `service_offer_withdrawn` | `Oferta retirada` | `Offer withdrawn` |
| `service_offer_accepted` | `¡Fuiste seleccionado!` | `You were selected!` |
| `service_offer_rejected` | `Ya se seleccionó un proveedor` | `A provider has already been selected` |
| `service_request_cancelled` | `Solicitud cancelada` | `Request cancelled` |
| `service_request_rated` | `¡Te calificaron!` | `You were rated!` |
| `service_request_rejected` | `El proveedor canceló tu solicitud` | `The provider cancelled your request` |

Body labels: `Proveedor` / `Provider`, `Categoría` / `Category`, `Condominio` /
`Condominium`, `Inicio` / `Start`, `Monto` / `Amount`, `Motivo` / `Reason`;
`{n} estrellas` / `{n} stars`; direct award sentence `The provider sent their
quote and took the job.` The bodies of `service_offer_rejected` and
`service_request_cancelled` are the request title alone, identical in both
languages.

Emails (subject is `{headline} — {request title}`):

| Mail key | Headline (`en`) | Context sentence (`en`) |
|----------|-----------------|-------------------------|
| `service_request_provider` | `New service request` | `A resident created a service request in one of your categories.` |
| `service_request_provider` (direct) | `New direct request` | `A resident created a service request and assigned it directly to you.` |
| `service_request_offer_resident` | `New offer received` | `You received a new offer for your service request.` |
| `service_request_offer_resident` (direct award) | `Your provider took the job` | `The provider you chose sent their quote and took the job. Your request is now awarded.` |
| `service_request_offer_withdrawn_resident` | `Offer withdrawn` | `The provider withdrew the offer they had sent for your service request.` |
| `service_request_offer_accepted_provider` | `You were selected` | `Your offer was chosen for this service request.` |
| `service_request_offer_rejected_provider` | `Request awarded` | `Another provider was selected for this service request.` |
| `service_request_cancelled_provider` | `Request cancelled` | `The resident cancelled this service request.` |
| `service_request_rated_provider` | `You were rated` | `The resident rated your work on this service request.` |
| `service_request_rejected_resident` | `The provider cancelled your request` | `The provider you had chosen cannot take the job, so your request was cancelled.` |

Common to all: title `Request #{nid}`; greeting `Hello {name}` / `Hello` in the
resident emails; lines `Subject`, `Provider`, `Category`, `Start date`,
`Condominium`, `Amount`, `Stars`, `Comment`, `Reason`; footers `Check the
request in the app.`, `You can see the full details from the button below.`
and, for the rejection, `You can create a new request from the button below.`;
button `View request`.

---

## Push + inbox

One call to `myapi_notification_create()` **per provider** inserts that
provider's inbox rows and enqueues its push, exactly as every other trigger of
the module. The inbox is synchronous and immediate; the push is deferred to the
`myapi_onesignal_push` queue.

Common to **every** row this feature writes:

| Column | Value |
|--------|-------|
| `source_type` | `service_request` |
| `source_nid` | nid of the request |
| `type` | `service_request_open` · `service_request_direct` |
| `deep_link_target` | `service_request_provider` |
| `deep_link_id` | nid of the request |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | always `NULL` |
| `provider_id` | nid of **this** provider |

> **`deep_link.target = "service_request_provider"` is a new value for the
> app**, and deliberately different from the resident's `service_request`: the
> same nid opens a different screen depending on which side of the marketplace
> is looking. A client that does not know it **must degrade to opening the
> inbox**, never break.
>
> It is also what makes these rows **exempt from the condominium scope** of
> `GET /api/v1/notifications`: the `condominium_id` they carry is the
> requester's, not the provider's, so an account that is a resident somewhere
> and a provider elsewhere would otherwise never see them. See
> `docs/notification.md`.

### The texts

| Case | `title` | `body` |
|------|---------|--------|
| Open | `Nueva solicitud de servicio` | five lines, below |
| Direct | `Nueva solicitud directa para ti` | *identical shape* |

```
Título:  Nueva solicitud de servicio
Cuerpo:  Fuga en el calentador
         Proveedor: Plomería Sur
         Categoría: Plomería
         Condominio: Los Robles
         Inicio: 03/09/2026 09:30
```

The shape of the body is the same in both cases: what changes between an open
and a direct request is **who** is told, not **what** they are told. The title
is what tells those two cases apart, and it is the only line read on a locked
screen.

**The `Proveedor` line names the business the notice belongs to**, and that is
not decoration: the fan-out is one notice **per provider** (see above), so an
account operating two providers of the category receives two notices, and
without that line they were the same message twice — read as a duplicate,
reported as a bug. It matches the `provider` of the payload the app is about to
enter as. It is the second line, not the first: the request is the headline,
and it sits where the offer notice of SPEC 110 already puts it.

- `Proveedor` is the `title` of the provider node being told.
- `Categoría` is the `name` of the `field_category` term.
- `Condominio` is the `title` of the `field_condominium` node.
- `Inicio` is `field_desired_start` as `d/m/Y H:i`.
- Any value that does not resolve prints as `—`, never as an empty line.
- Since SPEC 154 the texts are written in **Spanish and English**; see
  [Languages](#languages-spec-154).
- The full body reaches the inbox; `myapi_onesignal_truncate_body()` cuts the
  banner to 200 characters as usual.

### The push payload

```json
{
  "target": "service_request_provider",
  "id": 1420,
  "unit": null,
  "condominium": 87,
  "notification_type": "service_request_open",
  "audience": "provider",
  "provider": 553
}
```

`audience` and `provider` are new in this spec and are emitted by **every** push
of the module. See `docs/notification.md`.

---

## Emails

Both are HTML (CrespCord branding, inline styles, the logo of
`myapi_mail_logo_url()`) and both leave through the deferred mail queue, so they
go out on the next cron.

| Mail key | Recipient | Subject |
|----------|-----------|---------|
| `service_request_provider` | One per **account** of each notified provider | `Nueva solicitud de servicio — {asunto}` · `Nueva solicitud directa — {asunto}` |
| `service_request_admin` | One per active user holding `backend` | `Nueva solicitud de servicio #{nid} — {condominio}` |

Params are enqueued **already resolved and escaped**, because the queue drains
on cron long after the request was saved: a condominium renamed or a provider
deleted in between must not change or break the message.

### To the provider (`service_request_provider`)

The same values as the push and nothing more — the email is a copy of the
notice for the account that does not have the app open, not a richer version of
it. `Proveedor` is in the table for the same reason it is in the push body:
this email is fanned out per provider, so one address can receive two copies of
it, and the trade name is what tells them apart. The **subject does not carry
it**, exactly like the push title.

```
Nueva solicitud de servicio

Un residente creó una solicitud de servicio en una de tus categorías.

  Asunto            Fuga en el calentador
  Proveedor         Plomería Sur
  Categoría         Plomería
  Fecha de inicio   03/09/2026 09:30
  Condominio        Los Robles

Revisa la solicitud en la app.
```

For a direct request the heading and the context sentence read
`Nueva solicitud directa` and *"Un residente creó una solicitud de servicio y te
la asignó directamente."*

A mail item enqueued **before** this param existed is still a valid item the
queue worker will hand over: it prints `Proveedor —`.

**There is no button**, unlike every other admin-facing email of this module: a
provider has no back office to land on, and a link into it would take them to an
access-denied page. The call to action is the app itself.

### To the back office (`service_request_admin`)

The whole request, because the `backend` role is the one audience allowed to see
it: the unit, the requester, their email and the description are here and in no
other channel of this spec.

```
Nueva solicitud de servicio

Un residente creó una solicitud de servicio desde la aplicación.

  Asunto                  Fuga en el calentador
  Tipo                    Abierta
  Categoría               Plomería
  Fecha de inicio         03/09/2026 09:30
  Vivienda                Casa 12
  Condominio              Los Robles
  Solicitante             Ana Pérez
  Email del solicitante   ana@example.com
  Descripción             El calentador del baño principal gotea desde el lunes.
  Creada el               28/08/2026 10:15

  [ Ver solicitud ]   →  node/1420 (absolute)

Solicitud #1420
```

- `Tipo` reads `Abierta`, or `Directa a {nombre comercial}` when the request was
  born with an awarded provider. A direct request whose provider was deleted in
  between still reads `Directa a —`: that it is direct is what the operator
  triages by.
- `Solicitante` is `field_nombre` + `field_apellidos`, falling back to the
  username when either is missing (`myapi_user_display_names()`, SPEC 89).
- The button opens the **node view** and not the edit form: unlike a payment
  (SPEC 80), whose next action is a status change, a request is read before it
  is touched.
- **Building admins are not included.** Only the `backend` role, as asked;
  widening the audience the way claims do (SPEC 68) is a one-line spec of its
  own.

### Degraded values

| Case | Behavior |
|------|----------|
| Deleted category, condominium or unit | The line prints `—`. |
| `field_desired_start` empty | `Inicio: —` in the push, `Fecha de inicio —` in both emails. |
| Requester with no profile name | The username. |
| Requester with no email | `—`. |
| Direct request whose provider node is gone | `Directa a —`; the notice still goes out. |

---

## What does NOT notify anybody (request created)

| Case | Why |
|------|-----|
| A request created from the back office, drush or an import | The trigger lives in the endpoint. Same criterion as payments and reservations. |
| The resident who created it | They just created it and got the `201` with the full detail. |
| Any other event of the marketplace | An offer created notifies the resident (SPEC 110), withdrawn notifies the resident (SPEC 111), awarded notifies the winner, the losers and `backend` (SPEC 112), a cancellation notifies every affected provider and `backend` (SPEC 113), and a close notifies the rated provider (if there was one) and `backend` (SPEC 114) — see their dedicated sections below. Updated (105) and an edit (96): neither notifies today, and neither starts here. |
| Providers of the category, when the request is **direct** | Its audience is the awarded provider and nobody else. |
| Building admins | Out of this spec's audience by decision. |

---

## Robustness (request created)

The whole trigger is **best-effort**. It runs after `node_save()` and after the
`file_usage_add()` calls, it is wrapped end to end, and every failure — a broken
queue, an invalid address, a deleted node in the middle — lands in `watchdog`
and stops there. It never throws, never undoes the node and never changes the
`201` the resident receives. The inbox rows that were written before a failure
stay written: a partial notification beats none.

The provider fan-out runs **before** the back-office email, so a failure mailing
the operators cannot cost the providers their notice.

---

## Offer received (SPEC 110)

One behavior hanging off `POST /api/v1/service-requests/{id}/offers`: when a
provider creates an offer on a request, the resident who requested it
(`field_requester`) is told — through push, inbox and email, **once per
offer**, whether it is the request's first offer or its fifth.

`POST /api/v1/service-requests/{id}/offers` did not change its contract: it
still answers `201` with the same `service_offer` (fifteen keys) + `request`
body of SPEC 100. See `docs/service-offer.md` for the endpoint itself.

**One notice per offer, not one per request.** Unlike the request-created
fan-out above, this trigger has exactly one recipient — the resident — so
there is no fan-out to speak of: `myapi_notification_create()` is called once,
with `uids = [requester_uid]`. A request with three offers from three
providers produces **three independent rows**, three pushes and three emails,
all to the same resident — the accepted consequence of "each offer is its own
event."

**Unlike the provider notice above, this one carries `condominium_id` and
`unit_id`.** It is the resident's own request; there is no privacy reason to
withhold either, the way the provider notice withholds `unit_id` to keep a
provider from learning which home asked.

**`source_type`/`source_nid` name the offer; `deep_link_target`/`deep_link_id`
name the request.** The event that fired is the offer, but there is no
per-offer screen to open (SPEC 100 never built one), so the app always lands on
the resident's own request detail. The two pairs are independent columns of
`myapi_notification_create()` — nothing forces them to agree, and the
request-created notice above already uses them independently too.

**The trigger lives in the endpoint, not in a node hook.** Same criterion as
the request-created trigger: an offer typed into `node/add/service_offer` by an
operator, or created by drush, notifies nobody.

### Who is notified

| Recipient | Resolved by |
|-----------|-------------|
| The resident who created the request (`field_requester`) | `requester_uid`, already resolved by the endpoint's own eligibility gate — nothing here re-queries the request. |

A requester account deleted between the request and the offer costs nothing:
`user_load()` answers `FALSE`, and the trigger returns without writing or
enqueuing anything.

### Push + inbox

One call to `myapi_notification_create()`:

| Column | Value |
|--------|-------|
| `source_type` | `service_offer` |
| `source_nid` | nid of the offer that was just created |
| `type` | `service_offer_received` |
| `deep_link_target` | `service_request` |
| `deep_link_id` | nid of the request (not the offer) |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | `field_unit` of the request |
| `provider_id` | nid of the provider that offered |

#### The texts

```
Título:  Nueva oferta recibida
Cuerpo:  Fuga en el calentador
         Proveedor: Plomería Sur
         Monto: 150.00 (Precio cerrado)
```

- The first line is the request's own `title`.
- `Monto` reads `A presupuestar en sitio` for an `on_site_quote` offer, or
  `{amount, 2 decimals} ({label})` for `fixed` / `estimate` / `hourly` — the
  label is `myapi_services_offer_amount_types()`'s (SPEC 100), never retyped.
  An `amount_type` outside that catalogue (corrupt data) falls back to the
  `on_site_quote` text rather than breaking the notice.
- Deliberately **without** the provider's free-text `message`: it can run long
  and would crowd the push banner. The resident reads it by opening the
  detail.
- Any value that does not resolve prints as `—`, never as an empty line. The
  text is written in Spanish and English since SPEC 154; see
  [Languages](#languages-spec-154).

#### On a `direct` the texts change, and the notice does not (SPEC 120)

When the quote arrives on the `direct` awarded to the very provider sending it,
[it awards the job](service-offer.md#your-quote-awards-the-job-spec-120) — so
the resident is told what actually happened:

```
Título:  Tu proveedor tomó el trabajo
Cuerpo:  Fuga en el calentador
         Proveedor: Plomería Sur
         Monto: 150.00 (Precio cerrado)
         El proveedor envió su presupuesto y tomó el trabajo.
```

**One act, one notice.** The provider does one thing — they price the job the
resident already gave them, and that prices it *and* commits it — so it produces
**one** inbox row, **one** push and **one** email. There is no separate "request
awarded" notification, and sending the ordinary offer text followed by an award
notice would be two alerts for one act.

**Everything else is identical**: the same `type` (`service_offer_received` —
the inbox groups by type, and what happened is still that an offer arrived), the
same `source_nid`, the same deep link, the same payload, the same mail key. Only
the title, the fourth body line and the email's subject and intro differ.

The `Monto` line needs no special case: `A presupuestar en sitio` reads
correctly under the closing sentence, so an `on_site_quote` direct award is one
notice like any other.

#### The push payload

```json
{
  "target": "service_request",
  "id": 1420,
  "unit": 55,
  "condominium": 87,
  "notification_type": "service_offer_received",
  "audience": "resident",
  "provider": 553
}
```

### Email (`service_request_offer_resident`)

HTML (same CrespCord shell as every other mail of the module), enqueued
already resolved and escaped, delivered on the next cron.

Subject: `Nueva oferta recibida — {asunto}`.

```
Hola Ana Pérez

Recibiste una nueva oferta para tu solicitud de servicio.

  Asunto      Fuga en el calentador
  Proveedor   Plomería Sur
  Monto       150.00 (Precio cerrado)

  [ Ver solicitud ]   →  myapp://service-requests/1420

Puedes ver el detalle completo desde el botón de abajo.
```

- The greeting reads `Hola {nombre}` when
  `myapi_user_fetch_profile_fields()` resolves a name, `Hola` alone otherwise
  — same criterion as the claim emails (SPEC 68).
- **Unlike the two request-created emails above, this one has a button.** The
  resident's next step is the app, the same reason the SPEC 07 password-reset
  email has one.

#### The deep link

The button's URL is built by `myapi_service_request_app_deep_link_url()`:

```php
$base = variable_get('myapi_service_request_deep_link_base', 'myapp://service-requests');
return check_plain($base . '/' . $request_nid);
```

| Variable | Default | Note |
|----------|---------|------|
| `myapi_service_request_deep_link_base` | `myapp://service-requests` | Base of the button's deep link. **Independent** of `myapi_password_reset_deep_link_base` (SPEC 07) — same custom-scheme pattern, different variable, changing one never changes the other. |

A resident with no app installed still sees the notice in
`GET /api/v1/notifications`; the button opening nothing is the same accepted
trade-off SPEC 07 already made for password reset.

### What does NOT notify anybody (offer received)

| Case | Why |
|------|-----|
| The provider who created the offer | They just created it and got the `201` with the full offer object. |
| The `backend` role | The request itself already told them (SPEC 109); an offer on a request they already know about does not earn a second email. |
| An offer created from the back office or drush | The trigger lives in the endpoint. |
| Any other offer event | Edited (without withdrawing), awarded, request closed or rated: none of them starts here. Each is its own future spec. Withdrawn is covered — see [Offer withdrawn (SPEC 111)](#offer-withdrawn-spec-111) below. |

### Robustness (offer received)

Same discipline as the request-created trigger: **best-effort**, run after the
offer/transition/transaction writes, wrapped end to end. A failure — a broken
queue, a deleted requester account, an invalid address — lands in `watchdog`
and never undoes the offer, the transition, the transaction, or the `201` of
`POST /api/v1/service-requests/{id}/offers`.

---

## Offer withdrawn (SPEC 111)

One behavior hanging off `PUT /api/v1/service-offers/{id}/withdraw`: when a
provider withdraws their offer, the resident who requested it
(`field_requester`) is told — through push, inbox and email, **once per
withdrawal**.

`PUT /api/v1/service-offers/{id}/withdraw` did not change its contract: it
still answers `200` with the same `service_offer` + `request` body of
SPEC 105. See `docs/service-offer.md` for the endpoint itself.

**Same shape as the offer-received notice above, minus the amount.** One
recipient, one call to `myapi_notification_create()` with
`uids = [requester_uid]`, `condominium_id`/`unit_id` populated (no privacy
reason to withhold them from the resident's own request), and
`source_type`/`source_nid` naming the offer while `deep_link_target`/
`deep_link_id` name the request — same reasoning as SPEC 110. The one
difference: the withdrawn offer's amount is **not** part of the content, since
it is no longer information the resident can act on.

**A second withdraw attempt never produces a second notice.** SPEC 105's gate
answers `409 service_offer_not_withdrawable` before this trigger is ever
reached, so exactly one notice exists per successful withdrawal.

**The trigger lives in the endpoint, not in a node hook.** Same criterion as
the other two triggers of this file: a withdrawal made from the back office or
by drush notifies nobody.

### Who is notified

| Recipient | Resolved by |
|-----------|-------------|
| The resident who created the request (`field_requester`) | `requester_uid`, already resolved by `myapi_service_offer_withdraw()`'s own write gate — nothing here re-queries the offer or the request. |

A requester account deleted between the request and the withdrawal costs
nothing: `user_load()` answers `FALSE`, and the trigger returns without
writing or enqueuing anything.

### Push + inbox

One call to `myapi_notification_create()`:

| Column | Value |
|--------|-------|
| `source_type` | `service_offer` |
| `source_nid` | nid of the offer that was just withdrawn |
| `type` | `service_offer_withdrawn` |
| `deep_link_target` | `service_request` |
| `deep_link_id` | nid of the request (not the offer) |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | `field_unit` of the request |
| `provider_id` | nid of the provider that withdrew |

#### The texts

```
Título:  Oferta retirada
Cuerpo:  Fuga en el calentador
         Proveedor: Plomería Sur
```

- The first line is the request's own `title`.
- **No amount anywhere** — the offer is no longer valid, so its figure is not
  something the resident needs to decide on.
- Any value that does not resolve prints as `—`, never as an empty line. The
  text is written in Spanish and English since SPEC 154; see
  [Languages](#languages-spec-154).

#### The push payload

```json
{
  "target": "service_request",
  "id": 1420,
  "unit": 55,
  "condominium": 87,
  "notification_type": "service_offer_withdrawn",
  "audience": "resident",
  "provider": 553
}
```

### Email (`service_request_offer_withdrawn_resident`)

HTML (same CrespCord shell as every other mail of the module), enqueued
already resolved and escaped, delivered on the next cron.

Subject: `Oferta retirada — {asunto}`.

```
Hola Ana Pérez

El proveedor retiró la oferta que había enviado para tu solicitud de servicio.

  Asunto      Fuga en el calentador
  Proveedor   Plomería Sur

  [ Ver solicitud ]   →  myapp://service-requests/1420

Puedes ver el detalle completo desde el botón de abajo.
```

- The greeting reads `Hola {nombre}` when
  `myapi_user_fetch_profile_fields()` resolves a name, `Hola` alone otherwise
  — same criterion as the offer-received email.
- **Has a button**, same reason as the offer-received email: the resident's
  next step is the app.

#### The deep link

Reuses `myapi_service_request_app_deep_link_url()` and
`myapi_service_request_deep_link_base` unchanged — see
[the offer-received section](#the-deep-link) above. No new variable.

### What does NOT notify anybody (offer withdrawn)

| Case | Why |
|------|-----|
| The provider who withdrew | They just received the `200` with the full offer object. |
| The `backend` role | The request itself already told them (SPEC 109); a withdrawal on a request they already know about does not earn a second email. |
| A withdrawal made from the back office or drush | The trigger lives in the endpoint. |
| A second withdraw attempt on the same offer | Rejected `409` by SPEC 105 before this trigger is ever reached. |
| Any other offer event | Edited (without withdrawing), a request closed or rated: none of them starts here. Awarded is covered — see [Offer awarded (SPEC 112)](#offer-awarded-spec-112) below. |

### Robustness (offer withdrawn)

Same discipline as the other two triggers: **best-effort**, run right after
the `node_save()` of the withdrawal, wrapped end to end. A failure — a broken
queue, a deleted requester account, an invalid address — lands in `watchdog`
and never undoes the withdrawal, or the `200` of
`PUT /api/v1/service-offers/{id}/withdraw`.

---

## Offer awarded (SPEC 112)

One behavior hanging off `PUT /api/v1/service-offers/{id}/accept`: when a
resident awards an offer, three audiences are told — through push, inbox and
email for two of them, and email only for the third:

- The **winning provider**, once, with the amount of their own offer.
- **Every losing provider** — every other offer that was `sent` on the same
  request and just swept to `rejected` by this same call — once each, without
  revealing who won or for how much.
- The **`backend` role**, once per active user, email only, with the full
  award detail.

`PUT /api/v1/service-offers/{id}/accept` did not change its contract: it
still answers `200` with the same `service_request` + `offers_rejected` body
of SPEC 106. See `docs/service-offer.md` for the endpoint itself.

**Same include, one more orchestrator.** `myapi_service_request_notify_offer_accepted()`
lives next to the other three of this file, reusing
`MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER` and
`MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER` unchanged — the same
deep link the request-created provider notice already uses, because there is
no per-offer screen for a provider to land on.

**The losers are captured BEFORE the sweep, not after.** The endpoint reads
`myapi_service_offer_sent_offers_for_request($request_nid, $nid)` — every
`sent` offer of the request except the winner — right before calling
`myapi_service_offer_reject_live()`. After the sweep runs, an offer that just
turned `rejected` and one that already was `rejected`/`withdrawn` look
identical; only the `sent` status, read at that exact moment, tells them
apart. A provider whose offer was already terminal before this call learns
nothing new and is not notified.

**A competitor never learns who won, or for how much.** Every channel
addressed to a loser — push, inbox row and email — carries only the
request's own subject. No `provider_name`, no `amount`, nothing that
identifies the winner or their price.

**The `backend` role gets email only**, same criterion as the request-created
admin email (SPEC 109): the role has no app, so push and inbox make no sense
for it.

### Who is notified

| Recipient | Resolved by |
|-----------|-------------|
| The winning provider | `provider_id`, already resolved by `myapi_service_offer_accept()`'s own gate. |
| Every losing provider | `myapi_service_offer_sent_offers_for_request()`, read before the sweep. |
| Every active user holding `backend` | `myapi_notification_role_uids('backend')`. |

A provider (winner or loser) with no account attached — `field_provider_users`
empty — is skipped; the others are still notified. Nobody holding `backend`
means no admin email; everything else is unchanged.

### Push + inbox

One call to `myapi_notification_create()` for the winner, and one **per
losing offer**:

| Column | Winner | Each loser |
|--------|--------|------------|
| `source_type` | `service_offer` | `service_offer` |
| `source_nid` | nid of the awarded offer | nid of **that** losing offer |
| `type` | `service_offer_accepted` | `service_offer_rejected` |
| `deep_link_target` | `service_request_provider` | `service_request_provider` |
| `deep_link_id` | nid of the request | nid of the request |
| `condominium_id` | `field_condominium` of the request | same |
| `unit_id` | always `NULL` | always `NULL` |
| `provider_id` | nid of the winning provider | nid of **that** losing provider |

`unit_id` is `NULL` for the same reason as the request-created provider
notice (SPEC 109): a provider never learns which home asked.

#### The texts

```
Ganador
Título:  ¡Fuiste seleccionado!
Cuerpo:  Fuga en el calentador
         Monto: 150.00 (Precio cerrado)

Perdedor
Título:  Ya se seleccionó un proveedor
Cuerpo:  Fuga en el calentador
```

- `Monto` on the winner's notice is `myapi_service_offer_amount_text()`'s
  (SPEC 110) — the same figure the winner is about to be paid, unlike the
  withdrawn notice (SPEC 111), whose amount is stale by the time it fires.
- The loser's body is **one line**: the request's own subject, nothing else.
- Any value that does not resolve prints as `—`, never as an empty line. The
  text is written in Spanish and English since SPEC 154; see
  [Languages](#languages-spec-154).
- A request with a single offer (no losers) produces only the winner's row —
  a silent no-op for the loser block, not an error.

#### The push payloads

```json
{
  "target": "service_request_provider",
  "id": 1420,
  "unit": null,
  "condominium": 87,
  "notification_type": "service_offer_accepted",
  "audience": "provider",
  "provider": 553
}
```

```json
{
  "target": "service_request_provider",
  "id": 1420,
  "unit": null,
  "condominium": 87,
  "notification_type": "service_offer_rejected",
  "audience": "provider",
  "provider": 601
}
```

### Emails

All three are HTML (same CrespCord shell), enqueued already resolved and
escaped, delivered on the next cron.

| Mail key | Recipient | Subject |
|----------|-----------|---------|
| `service_request_offer_accepted_provider` | One per account of the winning provider | `Fuiste seleccionado — {asunto}` |
| `service_request_offer_rejected_provider` | One per account of each losing provider | `Solicitud adjudicada — {asunto}` |
| `service_request_awarded_admin` | One per active user holding `backend` | `Solicitud adjudicada #{nid} — {condominio}` |

#### To the winning provider (`service_request_offer_accepted_provider`)

```
¡Fuiste seleccionado!

Tu oferta fue elegida para esta solicitud de servicio.

  Asunto   Fuga en el calentador
  Monto    150.00 (Precio cerrado)

Revisa la solicitud en la app.
```

**No button**, same criterion as `service_request_provider` (SPEC 109): a
provider has no back office to land on.

#### To each losing provider (`service_request_offer_rejected_provider`)

```
Ya se seleccionó un proveedor

Se seleccionó a otro proveedor para esta solicitud de servicio.

  Asunto   Fuga en el calentador

Revisa la solicitud en la app.
```

No button, no amount, no winner identity — the same rule as the push, applied
to every channel a loser reads.

#### To the back office (`service_request_awarded_admin`)

```
Solicitud adjudicada

Se adjudicó una solicitud de servicio a un proveedor.

  Asunto                 Fuga en el calentador
  Proveedor adjudicado   Plomería Sur
  Monto                  150.00 (Precio cerrado)
  Condominio             Los Robles
  Vivienda               Casa 12

  [ Ver solicitud ]   →  node/1420 (absolute)

Solicitud #1420
```

The button opens the **node view**, same reason as `service_request_admin`
(SPEC 109): the operator reads the award before touching it.

### Degraded values

| Case | Behavior |
|------|----------|
| A losing provider deleted or unpublished between the award and cron | The line prints `—`; the notice still goes out. |
| Deleted condominium or unit | The line prints `—`. |

### What does NOT notify anybody (offer awarded)

| Case | Why |
|------|-----|
| The resident who awarded | They already got the `200` with the full detail (SPEC 106). |
| The loser learning who won, or for how much | By decision — see the spec's decisions table. |
| The winner learning who lost | Not part of this notice either. |
| A provider whose offer was already `withdrawn` or `rejected` before this call | Read before the sweep by `field_offer_status = 'sent'`; already-terminal offers are not in the set. |
| A second accept attempt on the same offer | Rejected `409 service_offer_not_acceptable` by SPEC 106 before this trigger is ever reached. |
| An award made from the back office or drush | The trigger lives in the endpoint. |
| Push or inbox for `backend` | Email only, same criterion as the request-created admin email. |

### Robustness (offer awarded)

Same discipline as the other three triggers: **best-effort**, run right
after the losers are swept and before the `200` is assembled, wrapped end to
end. A failure — a broken queue, a deleted provider account, an invalid
address — lands in `watchdog` and never undoes the award, the sweep, or the
`200` of `PUT /api/v1/service-offers/{id}/accept`.

---

## Request cancelled (SPEC 113)

One behavior hanging off `PUT /api/v1/service-requests/{id}/cancel`: when a
resident cancels a request, two audiences are told — through push, inbox and
email for one of them, and email only for the other:

- **Every provider whose offer was `sent` or `selected`** at the instant of
  cancellation — the same set `offers_rejected` (SPEC 95) counts — once each,
  with no distinction between the two statuses and no mention of the
  resident's reason.
- The **`backend` role**, once per active user, email only, always — with
  or without an affected provider — carrying the resident's reason when
  they gave one.

`PUT /api/v1/service-requests/{id}/cancel` did not change its contract: it
still answers `200` with the same `service_request` + `offers_rejected` body
of SPEC 95. See `docs/service-request.md` for the endpoint itself.

**Same include, one more orchestrator.** `myapi_service_request_notify_cancelled()`
lives next to the other four of this file, reusing
`MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER` and
`MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER` unchanged — the same
deep link the request-created and offer-awarded provider notices already use,
because there is no per-offer screen for a provider to land on.

**The affected providers are captured BEFORE the sweep, not after.** The
endpoint reads `myapi_service_offer_live_offers_for_request($request_nid)` —
every offer of the request still `sent` or `selected` — right before calling
`myapi_service_offer_reject_live()`. After the sweep runs, an offer that just
turned `rejected` and one that already was `rejected`/`withdrawn` look
identical; only the `sent`/`selected` status, read at that exact moment,
tells them apart.

**No exception by nid, unlike the award's reader.** A cancellation has no
winner to spare: `myapi_service_offer_live_offers_for_request()` returns
every live offer, `sent` or `selected` alike, with nobody excluded. That is
also why it is a function of its own and not a widened
`myapi_service_offer_sent_offers_for_request()` (SPEC 112), which only ever
needs `sent` and always excludes the winner by nid — two contracts that stay
apart on purpose.

**The resident's reason never reaches a provider.** Every channel addressed
to an affected provider — push, inbox row and email — carries only the
request's own subject, the same criterion as the loser notice of SPEC 112.
It reaches `backend` only.

**One text for both `sent` and `selected`.** The provider who was never
chosen and the provider whose job just fell through read the identical
title and body — the spec's decision to keep this include's one new
constructor simple rather than branch on a distinction the provider
understands equally well either way.

### Who is notified

| Recipient | Resolved by |
|-----------|-------------|
| Every provider with a `sent` or `selected` offer on the request | `myapi_service_offer_live_offers_for_request()`, read before the sweep. |
| Every active user holding `backend` | `myapi_notification_role_uids('backend')`. |

A provider with no account attached — `field_provider_users` empty — is
skipped; the others are still notified. Nobody holding `backend` means no
admin email; everything else is unchanged. A request with no live offer
(`open` and never offered, or every offer already terminal) skips the
provider block entirely; the `backend` email still goes out.

### Push + inbox

One call to `myapi_notification_create()` **per affected provider**:

| Column | Value |
|--------|-------|
| `source_type` | `service_offer` |
| `source_nid` | nid of **that** offer |
| `type` | `service_request_cancelled` |
| `deep_link_target` | `service_request_provider` |
| `deep_link_id` | nid of the request |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | always `NULL` |
| `provider_id` | nid of **that** provider |

`unit_id` is `NULL` for the same reason as the other two provider-facing
notices of this file: a provider never learns which home asked.

#### The text

```
Título:  Solicitud cancelada
Cuerpo:  Fuga en el calentador
```

- The body is **one line**: the request's own subject, nothing else — no
  reason, no distinction between a `sent` and a `selected` offer.
- Any value that does not resolve prints as `—`, never as an empty line. The
  text is written in Spanish and English since SPEC 154; see
  [Languages](#languages-spec-154).

#### The push payload

```json
{
  "target": "service_request_provider",
  "id": 1420,
  "unit": null,
  "condominium": 87,
  "notification_type": "service_request_cancelled",
  "audience": "provider",
  "provider": 553
}
```

### Emails

Both are HTML (same CrespCord shell), enqueued already resolved and
escaped, delivered on the next cron.

| Mail key | Recipient | Subject |
|----------|-----------|---------|
| `service_request_cancelled_provider` | One per account of each affected provider | `Solicitud cancelada — {asunto}` |
| `service_request_cancelled_admin` | One per active user holding `backend` | `Solicitud cancelada #{nid} — {condominio}` |

#### To each affected provider (`service_request_cancelled_provider`)

```
Solicitud cancelada

El residente canceló esta solicitud de servicio.

  Asunto   Fuga en el calentador

Revisa la solicitud en la app.
```

**No button**, same criterion as every other provider-facing email of this
module: a provider has no back office to land on. **No reason**, same
criterion as the loser notice of SPEC 112.

#### To the back office (`service_request_cancelled_admin`)

```
Solicitud cancelada

Se canceló una solicitud de servicio.

  Asunto                  Fuga en el calentador
  Motivo                  Ya no lo necesito
  Proveedores afectados   2
  Condominio              Los Robles
  Vivienda                Casa 12

  [ Ver solicitud ]   →  node/1420 (absolute)

Solicitud #1420
```

- `Motivo` shows the resident's own text, or `—` when they cancelled with
  none — the one field this event's provider email never carries.
- `Proveedores afectados` is `count($providers)`, including `0`.
- The button opens the **node view**, same reason as `service_request_admin`
  (SPEC 109) and `service_request_awarded_admin` (SPEC 112): the operator
  reads the cancellation before touching it.

### Degraded values

| Case | Behavior |
|------|----------|
| An affected provider deleted or unpublished between the cancellation and cron | The line prints `—`; the notice still goes out. |
| Deleted condominium or unit | The line prints `—`. |
| The request's category term deleted (SPEC 95's degraded `200`) | The trigger still fires: its `$context` is built from `$node`, not from the detail row that branch is missing. |

### What does NOT notify anybody (request cancelled)

| Case | Why |
|------|-----|
| The resident who cancelled | They already got the `200` with the full detail (SPEC 95). |
| A provider revealing the resident's reason | By decision — the reason reaches `backend` only. |
| A provider whose offer was already `rejected` or `withdrawn` before this call | Read before the sweep by `field_offer_status IN ('sent', 'selected')`; already-terminal offers are not in the set. |
| A second cancel attempt on the same request | Rejected `409 service_request_not_cancellable` by SPEC 95 before this trigger is ever reached. |
| A cancellation made from the back office or drush | The trigger lives in the endpoint. |
| Push or inbox for `backend` | Email only, same criterion as the other two admin emails of this file. |

### Robustness (request cancelled)

Same discipline as the other four triggers: **best-effort**, run right
after the offer sweep and before the `200` is assembled — including the
degraded `200` SPEC 95 already documents — wrapped end to end. A failure — a
broken queue, a deleted provider account, an invalid address — lands in
`watchdog` and never undoes the cancellation, the sweep, or the `200` of
`PUT /api/v1/service-requests/{id}/cancel`.

---

## Request closed / rated (SPEC 114)

One behavior hanging off `PUT /api/v1/service-requests/{id}/close`: when a
resident closes a request, two audiences are told — through push, inbox and
email for one of them, and email only for the other:

- **The rated provider**, only when the close carried a rating (forms
  `assigned`/`direct` of SPEC 108) — once, with the full stars and comment
  the resident gave.
- The **`backend` role**, once per active user, email only, **always** —
  with or without a rating — carrying the rating section or a `Motivo` line,
  never both.

`PUT /api/v1/service-requests/{id}/close` did not change its contract: it
still answers `200` with the same `service_request` + `rating_id` body of
SPEC 108. See `docs/service-request.md` for the endpoint itself.

**Same include, one more orchestrator.** `myapi_service_request_notify_closed()`
lives next to the other five of this file. Its own `source_type`,
`MYAPI_NOTIFICATION_SOURCE_SERVICE_RATING`, is new — unlike SPEC 110-113,
which all reuse `MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER`, a `direct` close
has no offer to point at (`field_assigned_offer` is empty), but the rating
node always exists when this notice fires. Reuses
`MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER`,
`MYAPI_NOTIFICATION_AUDIENCE_PROVIDER` and `MYAPI_SERVICE_REQUEST_NOTIFY_ROLE`
unchanged.

**Nothing is re-queried.** `$provider_nid`/`$provider_name` were already
resolved by the endpoint's own gate (SPEC 108, condition 7) and `$rating_id`
by the rating write itself (step 8a); the orchestrator receives all three
already in hand, the same discipline as every trigger of this file.

**The full stars and comment travel to the provider, on purpose.** Unlike a
losing bidder (SPEC 112), there is no competitor to protect here: it is the
resident's own opinion of the provider's own work.

**One email to `backend`, never two.** Closing and rating are a single
atomic act (SPEC 108); `service_request_closed_admin` carries either the
rating section or the `Motivo` line, mutually exclusive, instead of firing a
second mail key for the rating.

### Who is notified

| Recipient | Resolved by | Fires when |
|-----------|-------------|------------|
| The rated provider | `myapi_service_request_provider_uids($rating['provider_id'])` | The close carried a rating (`assigned`/`direct`). |
| Every active user holding `backend` | `myapi_notification_role_uids('backend')` | Always, in either form. |

A rated provider with no account attached — `field_provider_users` empty —
receives nothing; the `backend` email is unaffected. Nobody holding
`backend` means no admin email; the provider notice (if any) is unaffected.
A close with no rating (form B — `offered`, with a `close_reason`) skips the
provider block entirely; the `backend` email still goes out, with the
`Motivo` line instead of the rating section.

### Push + inbox

One call to `myapi_notification_create()`, only when `$rating !== NULL`:

| Column | Value |
|--------|-------|
| `source_type` | `service_rating` |
| `source_nid` | nid of the rating node |
| `type` | `service_request_rated` |
| `deep_link_target` | `service_request_provider` |
| `deep_link_id` | nid of the request |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | always `NULL` |
| `provider_id` | nid of the rated provider |

`unit_id` is `NULL` for the same reason as every other provider-facing
notice of this file: a provider never learns which home asked.

#### The text

```
Título:  ¡Te calificaron!
Cuerpo:  Fuga en el calentador
         5 estrellas — Excelente trabajo
```

- The body is **two lines**: the request's own subject, and the stars with
  the comment appended to that same second line — only when there was one.
  A rating with no comment reads `5 estrellas`, with no trailing dash.
- Any value that does not resolve prints as `—`, never as an empty line. The
  text is written in Spanish and English since SPEC 154; see
  [Languages](#languages-spec-154).

#### The push payload

```json
{
  "target": "service_request_provider",
  "id": 1420,
  "unit": null,
  "condominium": 87,
  "notification_type": "service_request_rated",
  "audience": "provider",
  "provider": 553
}
```

### Emails

Both are HTML (same CrespCord shell), enqueued already resolved and
escaped, delivered on the next cron.

| Mail key | Recipient | Subject | Fires when |
|----------|-----------|---------|------------|
| `service_request_rated_provider` | One per account of the rated provider | `Te calificaron — {asunto}` | The close carried a rating. |
| `service_request_closed_admin` | One per active user holding `backend` | `Solicitud cerrada #{nid} — {condominio}` | Always, in either form. |

#### To the rated provider (`service_request_rated_provider`)

```
Te calificaron

El residente calificó tu trabajo en esta solicitud de servicio.

  Asunto       Fuga en el calentador
  Estrellas    5
  Comentario   Excelente trabajo

Revisa la solicitud en la app.
```

**No button**, same criterion as every other provider-facing email of this
module: a provider has no back office to land on. Stars and comment travel
**complete**, never truncated, up to the rating's own 1000-character limit
(SPEC 108).

#### To the back office (`service_request_closed_admin`) — with a rating

```
Solicitud cerrada

Se cerró una solicitud de servicio.

  Asunto                  Fuga en el calentador
  Proveedor calificado    Plomería Sur
  Estrellas               5
  Comentario              Excelente trabajo
  Condominio              Los Robles
  Vivienda                Casa 12

  [ Ver solicitud ]   →  node/1420 (absolute)

Solicitud #1420
```

#### To the back office (`service_request_closed_admin`) — without a rating

```
Solicitud cerrada

Se cerró una solicitud de servicio.

  Asunto        Fuga en el calentador
  Motivo        El proveedor no respondió
  Condominio    Los Robles
  Vivienda      Casa 12

  [ Ver solicitud ]   →  node/1420 (absolute)

Solicitud #1420
```

- The two bodies are **mutually exclusive**: a rated close never shows
  `Motivo`, and a reason-only close never shows `Proveedor calificado`,
  `Estrellas` or `Comentario`.
- `Comentario` shows `—` when the resident rated with no comment; `Motivo`
  never shows `—` — `close_reason` is required on a close with no award
  (SPEC 108).
- The button opens the **node view**, same reason as `service_request_admin`
  (SPEC 109) and the other two admin emails of this file: the operator reads
  the close before touching it.

### Degraded values

| Case | Behavior |
|------|----------|
| The rated provider deleted or unpublished between the close and cron | The line prints `—`; the notice still goes out. |
| Deleted condominium or unit | The line prints `—`. |
| The request's category term deleted (SPEC 108's degraded `200`) | The trigger still fires: its `$context` is built from `$node`, not from the detail row that branch is missing. |

### What does NOT notify anybody (request closed)

| Case | Why |
|------|-----|
| The resident who closed | They already got the `200` with the full detail (SPEC 108). |
| Push or inbox for `backend` | Email only, same criterion as the other two admin emails of this file. |
| A second email to `backend` for the rating | One combined email, by decision — closing and rating are a single atomic act. |
| A second close attempt on the same request | Rejected `409 service_request_not_closable` by SPEC 108 before this trigger is ever reached. |
| A close, or a rating created/edited, from the back office or drush | The trigger lives in the endpoint. |
| Reopening a closed request, or editing/withdrawing a rating from the app | `closed` stays terminal (SPEC 108); no such event exists to notify. |

### Robustness (request closed)

Same discipline as the other five triggers: **best-effort**, run right
after the three writes (rating → request → transaction) and before the
`200` is assembled — including the degraded `200` SPEC 108 already
documents — wrapped end to end. A failure — a broken queue, a deleted
provider account, an invalid address — lands in `watchdog` and never undoes
the close, the rating or the transaction of
`PUT /api/v1/service-requests/{id}/close`.

---

## Request rejected by the provider (SPEC 121)

One behaviour hanging off
[`PUT /api/v1/service-requests/{id}/reject`](service-request-provider.md#put-apiv1service-requestsidreject):
the awarded provider of a `direct` request says they cannot take the job, and
the resident who requested it is told — through push, inbox and email, **once
per rejection**.

It fires from `myapi_service_request_reject()` after the three writes and
before the `200` is assembled, and **never from a node hook**: a cancellation
made from the back office notifies nobody, the same criterion every other
trigger of this file follows.

### Who is notified

| Audience | How it is resolved |
|----------|--------------------|
| The resident who created the request (`field_requester`) | Read off the node the endpoint already loaded to write on it — nothing here re-queries the request. |

**Nobody else.** Two absences, both deliberate:

- **Not the provider who rejected it.** The only provider concerned is the one
  who just performed the act, and telling them what they did is not news.
- **Not the `backend` role.** Unlike the resident's own cancellation
  ([SPEC 113](#request-cancelled-spec-113)), which reaches the back office
  because it can affect several bidding companies at once, a rejection concerns
  exactly two people.

A requester account deleted between the request and the rejection costs nothing:
`user_load()` answers `FALSE`, and the trigger returns without writing or
enqueuing anything.

### Push + inbox

One call to `myapi_notification_create()`:

| Column | Value |
|--------|-------|
| `source_type` | `service_request` |
| `source_nid` | nid of the request |
| `type` | `service_request_rejected` |
| `deep_link_target` | `service_request` |
| `deep_link_id` | nid of the request |
| `condominium_id` | `field_condominium` of the request |
| `unit_id` | `field_unit` of the request |
| `provider_id` | nid of the provider that rejected |
| `audience` | `resident` |

**A type of its own, and not `service_request_cancelled`.** That one already
exists and points the other way: it is the *resident* cancelling and the
*provider* being told, with audience `provider` and the provider deep link.
Reusing it would file this row under an event with the opposite actor and the
wrong audience.

#### The texts

```
Título:  El proveedor canceló tu solicitud
Cuerpo:  Fuga en el calentador
         Proveedor: Plomería Sur
         Motivo: No tengo disponibilidad esta semana.
```

- **Not `Solicitud cancelada`**, which is what SPEC 113 sends. That title is
  true of this event too, and it is the exact confusion this spec exists to
  avoid: the resident did not cancel anything. The title names the actor.
- **The reason is on the push**, not only in the email. It is the whole point of
  the notice: a resident who reads *"el proveedor canceló"* and has to open the
  app to learn whether it was a scheduling clash or work the company does not do
  has been told half of something. It is mandatory at the endpoint, so it is
  always there.
- Any value that does not resolve prints as `—`, never as an empty line.

#### The push payload

```json
{
  "target": "service_request",
  "id": 1420,
  "unit": 55,
  "condominium": 87,
  "notification_type": "service_request_rejected",
  "audience": "resident",
  "provider": 553
}
```

### Email (`service_request_rejected_resident`)

HTML (same CrespCord shell as every other mail of the module), enqueued already
resolved and escaped, delivered on the next cron.

Subject: `El proveedor canceló tu solicitud — {asunto}`.

```
Hola Ana Pérez

El proveedor que habías elegido no puede tomar el trabajo, así que tu
solicitud quedó cancelada.

  Asunto      Fuga en el calentador
  Proveedor   Plomería Sur
  Motivo      No tengo disponibilidad esta semana.

Puedes crear una nueva solicitud desde el botón de abajo.

  [ Ver solicitud ]  →  myapp://service-requests/1420
```

The key is registered in `myapi_html_mail_keys()` and mapped to
`MyapiHtmlMailSystem` by `myapi_update_7045()`; without that mapping the body
would reach the resident with its HTML flattened to plain text.

### Degraded values

| Value | When it cannot be resolved | What is sent |
|-------|---------------------------|--------------|
| The provider's name | The node was unpublished or deleted between the award and the rejection | `—` in the push and the email; the timeline sentence falls back to *"El proveedor asignado canceló la solicitud: …"* |
| The request's title | Never, in practice — it is `NOT NULL` | `—` |
| The resident's name | The account has no SPEC 54 profile fields | The email greets `Hola` alone |

### What does NOT notify anybody (request rejected)

- **A rejection attempted and refused.** A `403` or a `409` writes nothing and
  notifies nobody: a second call on an already-rejected request is answered
  before this trigger is reached.
- **A request cancelled from the back office**, whatever the operator's reason.
  This trigger hangs off the endpoint, not off `hook_node_update()`.

### Robustness (request rejected)

Best-effort from end to end, the same discipline as every other trigger here:
the whole body is wrapped, a failure lands in `watchdog` through
`watchdog_exception()`, and **none of it undoes the rejection that was just
saved**. The `200` is never conditional on the notice going out.
