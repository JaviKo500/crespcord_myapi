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
| 405  | `method_not_allowed`: any method other than `GET`. |
