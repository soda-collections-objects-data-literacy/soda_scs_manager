# Nextcloud credentials from the SSO session

How the Manager gets the Nextcloud app password of a user, and what happens
when Nextcloud or the login is not available.

## Stored app password

`SodaScsNextcloudHelpers::getValidatedStoredNextcloudCredentials()` checks the
stored app password with `testStoredCredentials()`, which returns one of
three states:

| Nextcloud answers | State | Stored password |
|---|---|---|
| 2xx | `CREDENTIALS_VALID` | kept, returned |
| 401, 403 | `CREDENTIALS_INVALID` | deleted ("Cleared invalid Nextcloud app password …") |
| anything else (503 in maintenance mode, timeout, connection error) | `CREDENTIALS_UNKNOWN` | kept, returned |

Only Nextcloud's own rejection proves the password wrong (#3642751).

## New app password via the OIDC access token (Flow B)

Without a stored password, `ensureCredentials()` creates one with the access
token of the user's session as bearer. Keycloak access tokens live minutes,
Drupal sessions days, and openid_connect stores the refresh token without
using it. `SodaScsOidcAccessToken` (service `soda_scs_manager.oidc_access_token`)
returns the token and renews it when it expires within 30 seconds
(#3642752):

- `grant_type=refresh_token` at the token endpoint of the login's OpenID
  Connect client (`retrieveClientName()`), with its client id and secret;
  access, refresh and ID token and the expiry go back into the session.
- No refresh token, or Keycloak rejects it (400 `invalid_grant` once the SSO
  session has ended): `current()` returns NULL, a notice "Could not refresh the
  expired OIDC access token of user …" is logged, and the same refresh token is
  not tried again for `REFRESH_RETRY_PAUSE_SECONDS` (300, `cache.default`,
  keyed by a hash of the token).
- An expired token is never sent to Nextcloud. `isLoginExpired()` tells the
  callers: WissKI creation asks the user to log in again with a link, the Drive
  status endpoint answers `login_expired: true` and `js/nextcloudConnect.js`
  shows a "Log in again" link instead of the Connect buttons.

A failed app password creation pauses further attempts for the user for
`APP_PASSWORD_RETRY_PAUSE_SECONDS` (60, #3642755).
