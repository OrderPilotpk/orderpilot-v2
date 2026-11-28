# WhatsApp (Meta) tokens: how they work and what to do when Meta refuses one

Symptom this page exists for: *"Error validating access token: The user has not authorized application <app id>"*
(Meta error 190), after which WhatsApp shows disconnected and connecting fails, until a new token is pasted into
Secrets Manager. It used to come back every few days. The causes and the fix are below.

## What was going wrong (fixed)

1. **Disconnect revoked the token.** Disconnecting a restaurant called Meta's `DELETE /me/permissions` with the token saved
   on its connection. When the connection was running on the platform's shared system user token, that revoked the shared
   token for everyone. The dashboard also revoked the signed-in Facebook user's app access in the browser. Neither happens any more.
2. **The shared token was copied into each restaurant's connection.** Rotating the secret therefore never reached those copies,
   and a copy could be revoked on its own. Connections now keep only a token that belongs to that restaurant. If a
   connection has none, the platform token is read from the server's secrets on every call.
3. **The dashboard and the server could use different Meta apps.** The dashboard had an app ID and configuration ID built in,
   while the server used `META_APP_ID` from AWS. Meta's sign-in code belongs to one app, so the server could not exchange it and
   quietly fell back to the shared token. The dashboard now asks the server (`GET /api/v1/whatsapp/meta-config`).

## What each environment needs

Staging and production have separate Meta apps, separate secrets and separate tokens. Nothing is shared between them: each
dashboard asks its own server which app to use, and each server only knows its own environment's secrets.

| Setting | Where | Notes |
|---|---|---|
| `META_APP_ID`, `META_APP_SECRET` | Secrets Manager (`.../backend` secret) | The Meta app of THIS environment. Staging and production use different apps. |
| `META_SYSTEM_USER_TOKEN` | Secrets Manager | System user token, expiry **Never**. Only a fallback and for webhook/media. |
| `META_WEBHOOK_VERIFY_TOKEN` | Secrets Manager | Webhook verification (the code reads exactly this name; `META_VERIFY_TOKEN` is not used). |
| `META_EMBEDDED_SIGNUP_CONFIG_ID` | Staging: GitHub variable `STAGING_META_EMBEDDED_SIGNUP_CONFIG_ID`. Production: GitHub variable `META_EMBEDDED_SIGNUP_CONFIG_ID`. Both are put on the API service by the deploy. | The Embedded Signup configuration of that same environment's app (Meta developer dashboard). Not a secret. Production needs it only if its `META_APP_ID` is not the original app `1290604882561765`, which keeps its built-in configuration. |

If the configuration ID is missing, the dashboard says *"Meta sign-in is not set up for this environment yet"* instead of using another app's.

## One setting in Meta that matters

In the Meta app's Embedded Signup configuration, set the access token type to **Business integration system user access token**.
Tokens from that type do not expire and are not tied to a person's Facebook session. The default (user access token) is
invalidated when that person changes their password, logs out, or after about 60 days (code 190, subcode 460).

## Rotating the platform token

1. Create the new system user token (expiry Never), save it in the `META_SYSTEM_USER_TOKEN` key of the secret.
2. Force a new deployment of the API, worker and scheduler services (see the restart commands).
3. Nobody needs to reconnect. Do not "Revoke" the old token in Business Manager first unless it is compromised: revoking a system
   user's tokens in Business Settings revokes **all** of that system user's tokens.

## Checking what happened (CloudWatch, log group `/ecs/orderpilot-backend-staging`)

- `Meta sign-in code could not be exchanged` : the dashboard and the server use different apps, or the app secret is wrong.
- `Meta Cloud API sendMessage failed` with `meta_error_code` 190 : Meta refused the token that was used for that send.
- `META_TOKEN_INVALID` on a connection (red banner for the owner) : that restaurant's own token was refused; it must reconnect.

## After deploying this fix

Connections saved earlier may still hold a copy of the old shared token. Reconnect those restaurants once; after that
they follow the secret and nothing needs re-pasting.
