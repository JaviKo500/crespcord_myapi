# User

The authenticated user's own profile (SPEC 141). There is no id in the path:
the account is always the one behind the access token.

---

## GET /api/v1/users/me

Returns the profile of the authenticated user: the same `user` object that
`POST /api/v1/auth/login` and `POST /api/v1/auth/refresh` return, directly in
`data` (without a `user` wrapper).

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Request body**

None.

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "uid": 42,
    "name": "jperez",
    "mail": "jperez@example.com",
    "first_name": "Juan",
    "last_name": "Pérez",
    "dni": "1712345678",
    "phone": "+593 99 123 4567",
    "language": "es",
    "picture": null,
    "roles": [{ "name": "authenticated user", "uid": 2 }]
  }
}
```

Notes:
- `first_name`, `last_name`, `dni` and `phone` come from `field_nombre`,
  `field_apellidos`, `field_cedula` and `field_telefono`; any of them is `null`
  when the field has no value.
- `language` is `users.language`: `en` when it is `en`, `es` otherwise,
  including an empty value.
- `picture` is always `null`.
- Each `roles` entry is `{ name, uid }`, where `uid` is the role id (`rid`).

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization`: no `Authorization` header. `invalid_token`: unknown, revoked or expired token, or blocked user. |
| 405  | `method_not_allowed`: any method other than `GET` or `PUT`. |

---

## PUT /api/v1/users/me

Partial update of the authenticated user's profile. Only the keys that arrive
are changed; a key that is not sent keeps its value. Saved with `user_save()`,
so Drupal's hooks run. Returns the updated `user` object (same shape as `GET`)
with a translated `message`.

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |
| Content-Type | application/json |

**Request body**
```json
{
  "first_name": "Juan",
  "last_name": "Pérez",
  "phone": "+593 99 123 4567",
  "dni": "1712345678",
  "language": "en"
}
```

Every key is optional, but at least one must be sent. Text values are trimmed
with `trim()` before they are validated, and lengths are counted in characters.

| Key | Rule | `null` |
|-----|------|--------|
| `first_name` | String, 1 to 128 characters; no control characters, no 4-byte characters | not allowed |
| `last_name` | String, 1 to 128 characters; no control characters, no 4-byte characters | not allowed |
| `phone` | String, 7 to 20 characters; only digits, spaces, `+` and `-` | allowed: clears the phone |
| `dni` | String of exactly 10 or 13 digits (no check digit validation) | not allowed |
| `language` | Exactly `es` or `en` | not allowed |

- In `first_name` and `last_name`, **control characters** (line break, tab,
  NUL, …) inside the value are refused; at the edges `trim()` removes them
  first. **Characters outside the Basic Multilingual Plane** (4 bytes in UTF-8,
  such as emoji) are refused too, because the field columns are `utf8mb3`.
  Accented letters, `ñ` and symbols such as `€` are accepted.
- Any other key (`mail`, `name`, `uid`, `roles`, `picture`, …) is refused with
  `422`, so an attempt to change it never looks like it worked. Email,
  password, username and picture cannot be changed here.
- Validation stops at the first error: unknown keys first, then the five keys
  in the order of the table above. If anything fails, **nothing** is saved.
- `dni` is checked for uniqueness only when it **changes**: sending the user's
  own current `dni` is accepted even if another account has the same one.

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "uid": 42,
    "name": "jperez",
    "mail": "jperez@example.com",
    "first_name": "Juan",
    "last_name": "Pérez",
    "dni": "1712345678",
    "phone": "+593 99 123 4567",
    "language": "en",
    "picture": null,
    "roles": [{ "name": "authenticated user", "uid": 2 }]
  },
  "message": "Profile updated successfully."
}
```

Notes:
- **Tokens are not revoked.** The access and refresh tokens used before the
  `PUT` stay valid.
- **Response language.** Messages follow `?lang` → `Accept-Language` → the
  user's `language` → `es` (see `docs/i18n.md`). A `PUT` that changes
  `language` answers in the language that results with the **new** value, so
  without `?lang` or `Accept-Language` the example above answers in English.
- **Push notifications.** The backend does not touch OneSignal: the push
  language follows the OneSignal user. When the user changes `language`, the
  app must also update it with the OneSignal SDK.
- **E-mail.** The payment receipt e-mail reads `users.language`, so it follows
  the new value from the next receipt on.
- **Rate limit.** 10 `PUT` per hour per user, valid or not; the attempt is
  counted before the body is validated. Configurable with the Drupal variables
  `myapi_flood_profile_update_limit` (default `10`) and
  `myapi_flood_profile_update_window` (default `3600` seconds).

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization`: no `Authorization` header. `invalid_token`: unknown, revoked or expired token, or blocked user. |
| 405  | `method_not_allowed`: any method other than `GET` or `PUT`. |
| 409  | `dni_already_in_use`: `dni` differs from the current one and another user already has it. |
| 422  | `invalid_field` (`@field`): unknown key; wrong type or format (including a control or 4-byte character in a name); `null` where it is not allowed; or a body that is empty, missing, not valid JSON or not an object (`@field` = `body`). |
| 422  | `field_too_short` / `field_too_long` (`@field`): `first_name`, `last_name` or `phone` outside its length range (an empty or blank name is `field_too_short`). |
| 429  | `too_many_attempts`: more than 10 `PUT` in one hour for this user. |
| 500  | `server_error`: the save failed unexpectedly. Nothing was written (the transaction is rolled back) and the error is logged in the watchdog. |
