# Notifications

Per-user notification inbox (requirement 4.2.7 "Mis Notificaciones") plus the
initial OneSignal push integration.

Notifications are stored as a fan-out: **one row per recipient per source** in
`myapi_notifications`, so read/unread is a column of the row and the inbox is a
plain `SELECT ... WHERE uid = ?`. In this release the only source is a published
`boletin` node: when one is created, `hook_node_insert` resolves the recipients,
inserts a row for each, and enqueues a push. Every endpoint is authenticated and
scoped to the caller — a user never sees or touches another user's rows.

**Body is plain text.** `field_mensaje` may come from a WYSIWYG, so it is
flattened to plain text at fan-out time (`myapi_notification_plain_text()`:
block breaks → newlines, `strip_tags`, entity decode) before it is stored. Each
line is then trimmed, internal space runs are squeezed to one, and blank lines
are dropped, so WYSIWYG indentation and empty paragraphs do not leak through as
extra whitespace — the banner reads as tight, single-spaced lines. The
same value feeds both the inbox `body` and the push `contents`, and a push
banner cannot render HTML. Rich formatting (a separate sanitized `body_html`) is
left for a future spec.

**Push body is capped at 200 characters.** The inbox row keeps the full text,
but the push `contents` is truncated to `MYAPI_ONESIGNAL_MAX_BODY_LENGTH` (200)
in the transport layer (`myapi_onesignal_truncate_body()`): a longer body is cut
and `...` is appended so the banner stays compact and the total, ellipsis
included, never exceeds 200. Truncation is multibyte-safe, so accented text is
never split mid-character.

**Push is best-effort, the inbox is the source of truth.** The rows are written
synchronously; the push is deferred to a cron queue (`myapi_onesignal_push`). If
OneSignal is unconfigured or fails, the notification is still in the inbox — only
the push is missed. Targeting uses **External User ID**: the app calls
`OneSignal.login(<uid>)`, so the backend sends `include_external_user_ids` with
the Drupal `uid` as a string. Drupal stores no device tokens.

> **Field API coupling.** Recipient resolution reads `field_data_field_*` tables
> directly (`field_tipo_de_boletin`, `field_enviar_a`, `field_condominio`,
> `field_propietario`, `field_ocupante`, `field_ocupantes`, `field_personalizar`,
> `field_mensaje`). Renaming any of these fields or changing their cardinality
> breaks resolution silently.

---

## GET /api/v1/notifications

Paginated list of the authenticated user's notifications, ordered `created DESC`.

**Authentication:** required (Bearer access token)

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Query parameters**
| Param | Default | Notes |
|-------|---------|-------|
| `page` | `1` | 1-based. Any non-positive-integer value falls back to the default silently (no `422`). |
| `limit` | `20` | Clamped to `[1, 50]`. Any non-positive-integer or out-of-range value falls back to the default/clamp silently. Special value `-1` disables pagination: every notification is returned in one response, `page` is forced to `1`, and `total_pages` is `1` (or `0` when `total` is `0`). |
| `unread` | absent = all | `1` returns only unread notifications. Any other value (or absent) returns all. |
| `condominium` | absent = full inbox | Positive-integer condominium nid to scope the inbox to. Any non-positive-integer value falls back to "no scope" silently (no `422`). See the scope rules below. |
| `unit` | absent | Positive-integer unit (vivienda) nid. Only honoured when `condominium` is present and valid; ignored otherwise. |

**Condominium/unit scope**

When `condominium` is present, the inbox is filtered to what the user should see
from that condominium/unit context, following these rules:

- A notification with **no condominium** (`condominium IS NULL`, e.g. a `General`
  or `Personalizado` bulletin fan-out) is **always visible**, regardless of the
  requested scope.
- A notification addressed to a **provider** (`deep_link.target =
  "service_request_provider"`) is **always visible** too. Its `condominium` is
  the one of the *request* — the resident's — which the provider does not
  belong to, so scoping it would hide every service notice from an account
  that is both a resident and a provider. See the note below.
- Otherwise the notification must belong to the requested `condominium`, and
  either have **no unit** (`unit IS NULL`, condominium-wide) **or** match the
  requested `unit`.
- When `unit` is absent, the unit constraint is dropped: every notification of
  the requested condominium (plus the always-visible no-condominium ones) is
  returned.

> **Why the provider exemption exists.** An account can hold `usuario` and
> `proveedor` at once: a resident of condominium A who also works as a
> provider. Its app asks for the inbox with `?condominium=A`, while every
> notice it receives as a provider carries the condominium of the requester,
> B. Without the exemption the list, the `total` and the `unread_count` all
> came back without them, although the rows were written and the push had
> already arrived on the phone. The discriminator is the **target** and not
> `deep_link.provider`: the offer-received notice of SPEC 110 goes to the
> resident, carries a `provider` as context, and stays scoped like any other
> condominium notice.

`GET /api/v1/notifications?condominium=333&unit=123` therefore returns: all
no-condominium notifications, plus condominium `333`'s notifications that are
either condominium-wide or for unit `123`. Omitting both parameters returns the
full inbox unchanged (back-compatible).

`unread_count` and `pagination.total` both reflect the same scope, so the badge
matches the filtered list the user is looking at.

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "notifications": [
      {
        "id": 4021,
        "type": "bulletin",
        "title": "Corte de agua programado",
        "body": "El sábado de 8:00 a 12:00 se suspende el servicio...",
        "deep_link": { "target": "bulletin", "id": 812, "unit": null, "condominium": null, "provider": null },
        "is_read": false,
        "created_at": 1752566400,
        "read_at": null
      }
    ],
    "unread_count": 3,
    "pagination": { "total": 12, "page": 1, "limit": 20, "total_pages": 1 }
  }
}
```

- `unread_count` is the user's unread count for the **current scope**
  (`condominium`/`unit`), independent of the `unread` filter and of pagination —
  it is meant for the app badge. With no scope requested it is the total unread.
- `body` is always a string. A row stored with a NULL body (a bulletin with
  no `field_mensaje`) answers `""`, never `null`.
- `deep_link.target` + `deep_link.id` are the same pair the push carries in its
  `data` payload, so opening from the list or from the push lands on the same
  screen.
- `deep_link.unit` / `deep_link.condominium` tie a notification to a specific
  unit and condominium (used by triggers such as approved payment or new
  alicuota). For `bulletin` notifications `unit` is always `NULL`, and
  `condominium` is set only for `Condominio`-scope bulletins (every recipient
  belongs to that one condominium); it stays `NULL` for `General` and
  `Personalizado` bulletins, which span several or unrelated condominiums.
- `deep_link.provider` (SPEC 109) is the `provider` node this notification is
  **about**. It is set only by the two service-request triggers: on a
  `provider`-audience row (SPEC 109) it tells the app which provider to enter
  as; on the SPEC 110 offer-received `resident`-audience row it is just
  context (which provider quoted). `NULL` on every other notification. See
  `docs/service-request-notifications.md`.

**Possible errors**
| Code | When |
|------|------|
| 401  | No `Authorization` header (`missing_authorization`), or invalid/expired/revoked token (`invalid_token`). |
| 405  | Any method other than `GET` (`method_not_allowed`). |

---

### Language of `title` and `body` (SPEC 154)

`title` and `body` are answered in the language of the **request**, resolved by
`myapi_get_lang()` (`?lang` → `Accept-Language` → `users.language` → `es`; see
`docs/i18n.md`). The response keys do not change.

- Each row stores the text twice: `title` / `body` (Spanish) and `title_en` /
  `body_en` (English, nullable — `myapi_update_7058()`).
- With `en`, the endpoint answers `title_en` when it is set and not empty, and
  `body_en` when it is not `NULL`; otherwise it answers the Spanish columns.
- A row written before SPEC 154, and every row of a type that is not bilingual,
  has both new columns `NULL` and reads in Spanish whatever the language.
- A user who switches language sees the whole inbox switch on the next request:
  nothing is fixed when the row is written.

Types written in both languages:

| Family | `type` |
|--------|--------|
| Payments | `payment_approved`, `payment_cancelled`, `payment_receipt_generated` |
| Fees | `receipt_sent`, `extra_fee_sent` |
| Reservations | `reservation_created`, `reservation_cancelled` |
| Claims | `claim_created`, `claim_published`, `claim_transaction_created` |
| Services | `service_request_open`, `service_request_direct`, `service_offer_received`, `service_offer_withdrawn`, `service_offer_accepted`, `service_offer_rejected`, `service_request_cancelled`, `service_request_rated`, `service_request_rejected` |

Not bilingual: **bulletins** (the text is written by an operator) and the
**chat message** push, which has no inbox row.

Only the words the server writes are translated. What a person typed — a
subject, a comment, a reason, an area or provider name — is the same in both
columns, so a body made only of those (the requester's claim transaction, an
offer rejected, a request cancelled) is identical in the two languages.

> **The push may be in another language than the inbox.** The push carries
> both texts and OneSignal picks one by the language of the *OneSignal user*,
> which the app sets with `OneSignal.User.setLanguage()`. If the app has not
> called it after the user changed language, the banner can arrive in one
> language and the inbox row read in the other. See the SPEC 140 note below.

## PUT /api/v1/notifications/{id}/read

Marks one of the user's own notifications as read. Idempotent: if it was already
read, responds `200` without changing `read_at`.

**Authentication:** required (Bearer access token)

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

`{id}` is the `myapi_notifications` row id and must be a **positive integer**.
Anything else — a word, `0`, a negative, a decimal, or a number with a suffix
such as `5abc` — returns `404` without touching a row, exactly like an id that
does not exist.

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "id": 4021,
    "type": "bulletin",
    "title": "Corte de agua programado",
    "body": "El sábado de 8:00 a 12:00 se suspende el servicio...",
    "deep_link": { "target": "bulletin", "id": 812, "unit": null, "condominium": null, "provider": null },
    "is_read": true,
    "created_at": 1752566400,
    "read_at": 1752570000
  },
  "message": "Notificación marcada como leída."
}
```

**Possible errors**
| Code | When |
|------|------|
| 401  | Missing/invalid token. |
| 404  | The id does not exist **or** belongs to another user (`notification_not_found`); the two cases are not distinguished. |
| 405  | Any method other than `PUT` (`method_not_allowed`). |

---

## PUT /api/v1/notifications/read-all

Marks the user's unread notifications as read: all of them, or only those of the
condominium/unit the app is showing.

**Authentication:** required (Bearer access token)

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Query parameters** (both optional; there is no request body)
| Param | Default | Notes |
|-------|---------|-------|
| `condominium` | absent = every unread notification | Positive-integer condominium nid. Any other value counts as absent (no `422`). |
| `unit` | absent | Positive-integer unit (vivienda) nid. Only honoured when `condominium` is present and valid; ignored otherwise. |

The scope is exactly the one of `GET /api/v1/notifications` (see
"Condominium/unit scope" above). With
`PUT /api/v1/notifications/read-all?condominium=333&unit=123`, notifications with
no condominium, condominium-wide ones and provider notices are marked too;
another unit's or another condominium's stay unread. The `unread_count` of a
`GET` with the same parameters is then `0`, unless a new notification arrived in
between.

**Success response (200)**
```json
{
  "success": true,
  "data": { "marked": 3 },
  "message": "Notificaciones marcadas como leídas."
}
```

- `marked` is how many rows of that scope were flipped to read (`0` if there
  were none).

**Possible errors**
| Code | When |
|------|------|
| 401  | Missing/invalid token. |
| 405  | Any method other than `PUT` (`method_not_allowed`). |

---

## Recipient resolution (boletin trigger)

When a **published** `boletin` node (`status = 1`) is inserted, recipients are
resolved by crossing its audience scope (`field_tipo_de_boletin`) with its role
(`field_enviar_a`). A draft (`status = 0`) notifies nobody; editing or
publishing it later does not fire either.

| `field_tipo_de_boletin` | Universe | Role filter (`field_enviar_a`) |
|---|---|---|
| `General` | Owners/occupants of every published `vivienda`. | Propietarios / Ocupantes / Todos. |
| `Condominio` | Owners/occupants of the `vivienda` nodes whose `field_condominio` is the bulletin's condominium. | Same. |
| `Personalizado` | Users referenced on the bulletin itself. `field_condominio` is ignored. | Propietarios → `field_personalizar`; Ocupantes → `field_ocupantes`; Todos → both. |

Role rules for `General` / `Condominio`: `Propietarios` = uids of
`field_propietario`; `Ocupantes` = union of `field_ocupante` (legacy) and
`field_ocupantes` (multi-value); `Todos` = both. In every scope the result is
filtered to **active** users (`users.status = 1`) and deduplicated (a user who is
both owner and occupant, or in several matching units, gets a single row).

Fail-safe: an unknown scope or role, a `Condominio` bulletin with no condominium,
or a `Personalizado` bulletin with no referenced users all resolve to an empty
recipient set — no rows inserted, no push enqueued, a `watchdog` warning logged.
Never an accidental fan-out to everyone.

## Fee-issued trigger (recibo / alicuota_extra)

When a `recibo` or `alicuota_extra` node **transitions to `field_estado =
"Enviado"` while being edited** (`hook_node_update`), the occupants of its unit
are notified. Only the transition on edit fires: a node created directly in
`"Enviado"` does not, and re-saving a node that was already `"Enviado"` does not
re-notify (the trigger compares the previous stored status against the incoming
one — see `myapi_fee_is_sent_transition()`).

**Recipient:** the occupant(s) of the unit referenced by `field_vivienda`,
resolved via `myapi_unit_member_uids([$unit_id], 'ocupantes')` — never the
owners nor the node author. If the unit has no resoluble occupant, or the node
has no `field_vivienda`, the recipient set is empty and nothing is created
(no-op, no error).

| `$node->type` | `source_type` | `type` | `title` | `body` |
|---|---|---|---|---|
| `recibo` | `receipt` | `receipt_sent` | `Nueva alícuota generada` | `Nueva alícuota registrada para {unit}\nValor total: {total}` |
| `alicuota_extra` | `extra_fee` | `extra_fee_sent` | `Nueva alícuota extra generada` | `Nueva alícuota extra registrada para {unit}\nValor total: {value}` |

Where `{unit}` is the referenced unit node's `title` (empty string if it cannot
be resolved), and `{total}`/`{value}` is `field_total_mes` (recibo) or
`field_valor_extra` (alicuota_extra) formatted with `number_format(…, 2)` — a
missing value yields `"0.00"`.

Since SPEC 154 both are written in Spanish and English (the table shows the
Spanish text):

| `type` | `title` (`en`) | `body` (`en`) |
|---|---|---|
| `receipt_sent` | `New fee issued` | `New fee recorded for {unit}\nTotal amount: {total}` |
| `extra_fee_sent` | `New extra fee issued` | `New extra fee recorded for {unit}\nTotal amount: {value}` |

**Deep link:** `deep_link.target` = the `source_type` (`receipt` / `extra_fee`)
and `deep_link.id` = the fee node's nid (same shape as the payment trigger).
The context columns are also populated: `deep_link.unit` = the unit nid
(`field_vivienda`) and `deep_link.condominium` = the condominium nid
(`field_condominio` of the unit, or `NULL` if it cannot be resolved).

**Idempotency:** the notification is emitted at most once per node per request.
A fee node can be re-saved within the same request (e.g. a Rule recalculating
balances reuses the same `$node` object, so `$node->original` keeps its stale
pre-transition status); a `drupal_static` guard in `myapi_fee_notify_issued()`
prevents the duplicate row.

## Service request trigger (SPEC 109)

When a resident creates a service request from
`POST /api/v1/service-requests`, the providers that can answer it are notified —
every **active** provider of the request's category when it is born `open`, and
only the awarded one when it is born `direct`. One call per provider, so the
rows of a batch all carry the same `provider_id`.

| Case | `source_type` | `type` | `title` |
|---|---|---|---|
| Open request | `service_request` | `service_request_open` | `Nueva solicitud de servicio` |
| Direct request | `service_request` | `service_request_direct` | `Nueva solicitud directa para ti` |

**Deep link:** `deep_link.target` = `service_request_provider` (deliberately not
the resident's `service_request`: the same nid opens a different screen
depending on which side is looking) and `deep_link.id` = the request's nid.
`deep_link.condominium` carries `field_condominium`, `deep_link.unit` is
**always `NULL`** — a provider does not learn which home asked — and
`deep_link.provider` carries the nid of the provider that notice is about.

The push `data` of these two is the one place `audience` is `provider`.

The full contract — audiences, texts, the two emails and what a provider is
never told — is in `docs/service-request-notifications.md`.

## Offer-received trigger (SPEC 110)

When a provider creates an offer on a request from
`POST /api/v1/service-requests/{id}/offers`, the resident who requested it
(`field_requester`) is notified — once per offer, whether it is the first or a
repeat. One call to `myapi_notification_create()` per offer, `uids` always
`[requester_uid]`.

| `source_type` | `type` | `title` |
|---|---|---|
| `service_offer` | `service_offer_received` | `Nueva oferta recibida` |

**Deep link:** `deep_link.target` = `service_request` (the resident's own
request; there is no per-offer screen) and `deep_link.id` = the **request's**
nid, even though `source_type`/`source_nid` describe the **offer** — the two
pairs are independent and, unlike every trigger before SPEC 109, are allowed
to name different nodes on purpose. `deep_link.condominium` and
`deep_link.unit` are both populated (unlike the provider notice above, this is
the resident's own request, so there is no privacy reason to withhold either)
and `deep_link.provider` carries the nid of the provider that offered.

The push `data` of this trigger is `audience: "resident"` **with `provider`
populated** — the first case where a `resident` push carries a non-`null`
`provider`. See the corrected table below.

The full contract — the amount text, the email and its deep-link button — is
in `docs/service-request-notifications.md`.

## Offer-withdrawn trigger (SPEC 111)

When a provider withdraws their offer via
`PUT /api/v1/service-offers/{id}/withdraw`, the resident who requested it
(`field_requester`) is notified — once per withdrawal. One call to
`myapi_notification_create()`, `uids` always `[requester_uid]`.

| `source_type` | `type` | `title` |
|---|---|---|
| `service_offer` | `service_offer_withdrawn` | `Oferta retirada` |

**Deep link:** same shape as the offer-received trigger above —
`deep_link.target` = `service_request`, `deep_link.id` = the **request's**
nid, `deep_link.condominium`/`deep_link.unit` both populated, and
`deep_link.provider` carries the nid of the provider that withdrew.

The push `data` of this trigger is `audience: "resident"` **with `provider`
populated**, same as the offer-received trigger — a second case of a
`resident` push carrying a non-`null` `provider`.

A second withdraw attempt on the same offer never reaches this trigger: SPEC
105's gate answers `409` first.

The full contract — the texts and the email — is in
`docs/service-request-notifications.md`.

## Offer-awarded triggers (SPEC 112)

When a resident awards an offer via `PUT /api/v1/service-offers/{id}/accept`,
three audiences are notified: the winning provider (once), every losing
provider — every offer that was `sent` on the request and just got swept to
`rejected` by this same call (once each) — and the `backend` role (email
only, no push or inbox row; see `docs/service-request-notifications.md`).

| Case | `source_type` | `type` | `title` |
|---|---|---|---|
| Winning provider | `service_offer` | `service_offer_accepted` | `¡Fuiste seleccionado!` |
| Each losing provider | `service_offer` | `service_offer_rejected` | `Ya se seleccionó un proveedor` |

**Deep link:** same shape as the provider notices of SPEC 109 —
`deep_link.target` = `service_request_provider`, `deep_link.id` = the
request's nid, `deep_link.unit` **always `NULL`** (a provider never learns
which home asked), `deep_link.condominium` carries `field_condominium`, and
`deep_link.provider` carries the nid of **that** notice's own provider — the
winner's on the accepted row, that specific loser's on each rejected row.

The push `data` of both is `audience: "provider"`, same as the two SPEC 109
provider notices. The winner's `body` carries the amount of their own offer
(`myapi_service_offer_amount_text()`, SPEC 110); the loser's carries only the
request's subject — no amount, no winner identity, in the push, the inbox row
or the email.

A request with a single offer produces only the winner's row: an empty loser
set is a silent no-op, not an error. A second accept attempt on the same
offer never reaches this trigger: SPEC 106's gate answers `409` first.

The full contract — the texts, the three emails and the admin-only channel —
is in `docs/service-request-notifications.md`.

## Request-cancelled trigger (SPEC 113)

When a resident cancels a request via
`PUT /api/v1/service-requests/{id}/cancel`, every provider whose offer was
still `sent` or `selected` at that instant is notified — one call per
affected offer, no distinction between the two statuses — plus the
`backend` role (email only, no push or inbox row; see
`docs/service-request-notifications.md`).

| `source_type` | `type` | `title` |
|---|---|---|
| `service_offer` | `service_request_cancelled` | `Solicitud cancelada` |

**Deep link:** same shape as the SPEC 109/112 provider notices —
`deep_link.target` = `service_request_provider`, `deep_link.id` = the
request's nid, `deep_link.unit` **always `NULL`** (a provider never learns
which home asked), `deep_link.condominium` carries `field_condominium`, and
`deep_link.provider` carries the nid of **that** notice's own provider.

The push `data` is `audience: "provider"`, same as the SPEC 109/112 provider
notices. `body` carries only the request's subject — no reason, and no
distinction between an offer that was `sent` (never chosen) and one that was
`selected` (work already assigned): both read the identical text.

A request with no live offer produces no provider row: an empty affected set
is a silent no-op, not an error — the `backend` email still goes out. A
second cancel attempt on the same request never reaches this trigger: SPEC
95's gate answers `409` first.

The full contract — the texts, the two emails and the admin-only `Motivo`
line — is in `docs/service-request-notifications.md`.

## Request-closed / rated trigger (SPEC 114)

When a resident closes a request via
`PUT /api/v1/service-requests/{id}/close` **with a rating** (forms
`assigned`/`direct` of SPEC 108), the rated provider is notified — plus the
`backend` role (email only, no push or inbox row; see
`docs/service-request-notifications.md`), which is told **regardless** of
whether the close carried a rating.

| `source_type` | `type` | `title` |
|---|---|---|
| `service_rating` | `service_request_rated` | `¡Te calificaron!` |

`source_type` is a constant of its own and not `service_offer` (SPEC
110-113's reuse): a `direct` close has no offer to point at
(`field_assigned_offer` is empty), but the rating node always exists when
this notice fires — `source_nid` is that node's nid.

**Deep link:** same shape as the SPEC 109/112/113 provider notices —
`deep_link.target` = `service_request_provider`, `deep_link.id` = the
request's nid, `deep_link.unit` **always `NULL`** (a provider never learns
which home asked), `deep_link.condominium` carries `field_condominium`, and
`deep_link.provider` carries the nid of the rated provider.

The push `data` is `audience: "provider"`, same as the other provider
notices of this file. `body` carries the request's subject and the stars,
with the resident's **full comment** appended to the same line only when
there was one — no truncation, unlike a losing bidder's push (SPEC 112)
there is no competitor to protect here.

A close with no rating (form B — `offered`, with a `close_reason`) produces
no provider row: a `NULL` rating is a silent no-op for this channel — the
`backend` email still goes out, with a `Motivo` line instead of the rating
section. A second close attempt on the same request never reaches this
trigger: SPEC 108's gate answers `409` first.

The full contract — the texts, the two emails and the admin-only
conditional body — is in `docs/service-request-notifications.md`.

## Payment receipt generated trigger (SPEC 140)

Fired by the payment receipt queue worker
(`includes/myapi.payment_receipt_issue.inc`) once a completed payment's
receipt PDF has been stored. It comes after the `payment_approved`
notification of the same payment, on the next cron.

| Field | Value |
|---|---|
| `type` | `payment_receipt_generated` (`MYAPI_NOTIFICATION_TYPE_PAYMENT_RECEIPT_GENERATED`) |
| `source_type` / `source_nid` | `payment` / the payment's nid |
| Recipients | The receipt's payer only (`payer_uid`): nobody else can open the receipt in the app |
| `title` | `Comprobante N.º {number} generado`, with `{number}` padded to 6 digits |
| `body` | `Tu comprobante de pago (Ref. {reference}) ya está disponible. Código: {condominium_nid}-{number}.` |
| `deep_link` | `target = "payment"`, `id` = the payment's nid, plus the receipt's `unit` and `condominium` |

- **Inbox:** stores both languages since SPEC 154 (see
  [Language of `title` and `body`](#language-of-title-and-body-spec-154)).
- **Push:** carries both languages. It is the first trigger that passes
  `title_i18n` / `body_i18n` to `myapi_notification_create()`, so `headings`
  and `contents` differ:
  `{"es": "Comprobante N.º 000277 generado", "en": "Receipt No. 000277 generated"}`.
  OneSignal picks the language **of the OneSignal user**, not of each device:
  with SDK v5 the language is one property per user, shared by all their
  subscriptions, and set by the last device that opened a session or by the
  app (`OneSignal.User.setLanguage()`). A user with an iPhone in Spanish and an
  Android in English gets the Spanish text on both. A language other than
  `es`/`en` falls back to `en`.
- **Code shown:** the code is `{condominium_nid}-{number}`, never the
  receipt's `security_code`.

### Per-language push (SPEC 140)

`myapi_notification_create()` accepts two optional keys, `title_i18n` and
`body_i18n`, each `['es' => …, 'en' => …]`:

- They travel in the push, and since SPEC 154 they also fill the inbox row:
  `es` goes to `title` / `body` and `en` to `title_en` / `body_en`. A language
  missing from the map falls back to the other one. With `title_i18n` present,
  `title` itself is optional.
- `myapi_t_all($key, $replacements)` builds such a map from one catalogue key;
  `myapi_t_each($build)` builds it from a callback run once per language.
- Without them, the queue item carries `title` / `body` as strings, exactly as
  before, and `title_en` / `body_en` stay `NULL`.
- `myapi_onesignal_send()` and its worker accept either shape:
  - a string goes out as the same text in `en` and `es`;
  - an array gives each language its own text, and a missing language falls
    back to the other one;
  - the body is truncated per language.
- An item queued before SPEC 140 is sent unchanged.

## OneSignal configuration

Set as Drupal variables (in `settings.php` via `$conf[...]` or with
`drush vset`), never hardcoded:

| Variable | Meaning |
|---|---|
| `myapi_onesignal_app_id` | OneSignal project App ID. |
| `myapi_onesignal_rest_api_key` | REST API Key (secret). |

If either is missing, the fan-out to the inbox still happens; only the push is
skipped, with a `watchdog(WATCHDOG_WARNING)`. The push `data` payload is
`{ "target": "bulletin", "id": <nid>, "unit": null, "condominium": <nid|null>, "notification_type": "bulletin", "audience": "resident", "provider": null }`.
`unit`/`condominium` mirror `deep_link.unit`/`deep_link.condominium`: `unit` is
always `NULL` for `bulletin` notifications and `condominium` carries the
condominium nid only for `Condominio`-scope bulletins (`NULL` otherwise).

`audience` and `provider` (SPEC 109) travel in the `data` of **every** push of
the module, and `provider` mirrors `deep_link.provider`:

| Key | Values | Meaning |
|---|---|---|
| `audience` | `resident` · `provider` | Which side of the app the notice belongs to. Every trigger written before SPEC 109 — bulletin, approved payment, cancelled payment, receipt, extra fee, claims, reservations — emits `resident`, and none of them changed in any other way. |
| `provider` | `<nid>` · `null` | The provider the notice is about. On a `provider`-audience push it is who to enter the app as; on the SPEC 110 offer-received and SPEC 111 offer-withdrawn `resident`-audience pushes it is just context (which provider quoted, or withdrew). `null` on every other `resident` push. |

Unlike `provider`, `audience` is **not** stored: it is derivable from the row's
`type` and `provider_id`, so it exists only in the payload. SPEC 110 is why
that derivation cannot be "provider_id set ⇒ audience provider": its
offer-received notice sets both `provider_id` and `audience: "resident"` —
SPEC 111's offer-withdrawn notice does the same.
External ids are chunked to OneSignal's 2000-per-request limit. A transport
failure re-queues the batch for the next cron (standard Queue API behaviour),
which may deliver a push twice — the inbox is never duplicated.
