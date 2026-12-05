# Brevo webhook: bounces, blocks, spam complaints, unsubscribes

Written for: you, the person who owns the Brevo and AWS accounts.

The code is in place and **switched off** until you do the steps below. Until `BREVO_WEBHOOK_SECRET` exists, the route answers 404 to everyone.

## What it does (VERIFIED from the code and Brevo's documentation)
- Brevo calls `POST https://<api host>/api/v1/webhooks/brevo` for each event on a transactional mail.
- Events kept: `hard_bounce`, `soft_bounce`, `invalid_email`, `blocked`, `spam`, `unsubscribed`, `error`. Everything else (delivered, opened, clicked) is ignored.
- Each kept event is a line in SuperAdmin > Email log (filter "Problems").
- `hard_bounce`, `invalid_email`, `blocked`, `spam` and `unsubscribed` also put the address on a suppression list. After that, billing and notice mails and top-up result mails are not sent to that address (the delivery is recorded as suppressed with the reason `address_suppressed`). A `soft_bounce` is only logged.
- Sign-up verification and password-reset mails are never held back by the list.

## Step 1: Make a secret
Generate a random value of at least 32 characters.

## Step 2: Put it in AWS (do this BEFORE the follow-up code change)
Add the key `BREVO_WEBHOOK_SECRET` to the Secrets Manager secret of the environment (staging: `staging/orderpilot/backend-*`).
A key that a task definition names but the secret lacks stops the task from starting. Therefore I will add `BREVO_WEBHOOK_SECRET` to the task definitions in a **separate small change, only after you tell me the key is in the secret**.

## Step 3: Create the webhook in Brevo
Brevo's API (`POST https://api.brevo.com/v3/webhooks`) accepts `url`, `events`, `type` (`transactional`), and custom `headers` (a list of `key` and `value`). In the Brevo dashboard the same options are in Transactional > Settings > Webhooks.
- URL: `https://<api host>/api/v1/webhooks/brevo` (staging: the staging API host).
- Type: transactional.
- Events: hard bounce, soft bounce, blocked, spam, invalid, unsubscribed.
- Custom header: `X-Webhook-Secret` = the secret from Step 1.

I could not verify from Brevo's documentation which authentication types its `auth` option accepts, so the code uses the custom header (documented). It also accepts `Authorization: Bearer <secret>`.

## Step 4: Test on staging
1. Send a mail to an address that does not exist (a verification mail from a test sign-up).
2. Within a few minutes SuperAdmin > Email log > Problems should show a `hard_bounce` or `invalid` line for it.
3. A top-up result or notice mail to that address must then be suppressed.

## Rollback
Remove the secret (or delete the webhook in Brevo). Lines already written stay; the suppression list stays and can be emptied by deleting rows from `email_suppressions`.
