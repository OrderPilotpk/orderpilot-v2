# Local WhatsApp -> Laravel -> Bedrock Sonnet 5.5

Real WhatsApp message -> Meta -> ngrok -> local Laravel -> Agent Kernel -> AWS Bedrock Sonnet 5.5 -> reply through the same Meta connection.
Everything runs natively on Windows. Docker is not used (the two containers Docker Desktop may show are unrelated: `sales-copilot-db`, and `orderpilot-pg-test` which is only the PostgreSQL test database).

## What runs

| Piece | Local value |
|---|---|
| API | `http://127.0.0.1:8000` (`php artisan serve`) |
| Queue | `database` driver, exactly **one** `queue:work` |
| Database | isolated SQLite file `backend/storage/local-dev/local-dev.sqlite` |
| Cache / session | `database` (no Redis needed) |
| Media | `local` disk |
| Scheduler | not needed for this flow |
| AWS | profile `orderpilot-local-bedrock` (IAM user `claude-bedrock-dev`, not root) |
| Tunnel | ngrok -> `localhost:8000` only, on the reserved domain from your ngrok config |

## One-time setup (per checkout/worktree)

1. Give the checkout its **own** `backend/vendor` (`composer install`, or copy one). Never link `vendor` to another checkout: Composer then loads *that* checkout's classes. Verify:
   `php -r "require 'vendor/autoload.php'; echo (new ReflectionClass(App\Domain\Agent\Integration\AgentKernelRouting::class))->getFileName();"` must print a path inside this checkout.
2. Create `backend/.env` from your existing one and apply `backend/.env.local-dev.example`.
3. `cd backend; php artisan migrate --force`
4. `php artisan local:whatsapp-test-tenant` -> prints `AGENT_PILOT_BUSINESS_ID`; put it in `.env`.
5. Put the tester's WhatsApp ID (digits) in `AGENT_PILOT_NUMBERS`.
6. Link the development number (token is read from the environment, never an argument):
   `$env:LOCAL_META_ACCESS_TOKEN = '<token>'; php artisan local:whatsapp-test-tenant --phone-number-id=<id> --waba-id=<id>`
   (or leave the connection token empty and set `META_SYSTEM_USER_TOKEN` in `.env`; replies fall back to it).

## Start / stop

```powershell
# from the checkout root
powershell -ExecutionPolicy Bypass -File scripts\local-dev\local-dev.ps1 -Action up -Tunnel   # API + 1 worker + ngrok
powershell -ExecutionPolicy Bypass -File scripts\local-dev\local-dev.ps1 -Action status
powershell -ExecutionPolicy Bypass -File scripts\local-dev\local-dev.ps1 -Action down
```

`up` refuses to start if `APP_ENV` is not `local`, the DB is not a `local-dev` SQLite file, the queue is not `database`, port 8000 is busy, **any other queue worker is running**, or Bedrock does not answer as a non-root identity. It starts children with only the dedicated AWS profile (static keys and any other exported `AWS_PROFILE` are dropped).
Set `NGROK_CONFIG` (or pass `-NgrokConfig`) to your ngrok config; the domain is read from its `domain:` line. Only the API port is tunnelled.

## AWS Bedrock

```powershell
aws login --profile orderpilot-local-bedrock      # when ExpiredToken / the check fails
cd backend; php artisan local:bedrock-check        # identity (no account number), model, provider, one real call
```

The PHP SDK reads the `aws login` session itself (aws-sdk-php >= 3.398 `LoginCredentialProvider`). The check refuses a root identity. `AI_PROVIDER` is not read anywhere; the per-business provider mode decides: managed text -> Bedrock (fails closed, never retries on Gemini); business-API (BYOK) -> Gemini; managed voice -> Gemini.
Note: Laravel's `.env` loader does **not** override variables already exported in your shell; `local-dev.ps1` clears them for its children, but if you run `php artisan` by hand check `$env:AWS_PROFILE`.

## Meta webhook (manual switch)

The same Meta app serves staging, and its WhatsApp callback is one URL at a time.

**Before the first switch**, a read-only record of the live configuration was saved at `%USERPROFILE%\.orderpilot-local\meta-callback-record.json` (callback URL, subscribed fields). At that time:

- `whatsapp_business_account` (field `messages`) -> `https://staging-api.orderpilot.pk/api/v1/whatsapp/meta-webhook`
- `permissions` and `catalog` -> `https://api.orderpilot.pk/api/webhooks/whatsapp` (not affected by the switch below)

Meta never returns the verify token. Keep staging's verify token from its secret store; you need it to restore staging.

**Switch to local:** App Dashboard -> WhatsApp -> Configuration -> Webhook -> Edit.
Callback URL `https://<reserved-domain>.ngrok-free.dev/api/v1/whatsapp/meta-webhook`, verify token = `META_WEBHOOK_VERIFY_TOKEN` from the local `.env`, then subscribe to `messages`.
**Restore staging:** put the recorded staging URL and staging's verify token back. While the callback points at ngrok, staging receives **no** WhatsApp events for any WABA on this app.

## Safety rules

- **Never click "Disconnect" in a local dashboard** if the local DB holds the real WABA/token: `MetaCloudGateway::disconnect()` calls Meta to unsubscribe the app from the WABA and revoke the token.
- One worker only, one database, one queue. Do not point `QUEUE_CONNECTION` at a Redis/queue shared with staging or another checkout.
- Do not disable signature validation for ngrok. Stop the tunnel (`-Action down`) when not testing: it exposes the whole local API (authenticated routes stay protected; `.env` and the SQLite file are not served).
- Webhook checks (`GET` challenge, signature, ignore unknown numbers) can be repeated without Meta using a signed POST computed with `META_APP_SECRET`.

## Webhook routing defect (fixed on a separate branch)

`MetaWebhookController` used to find a connection by `phone_number_id OR waba_id` and then overwrite the connection's stored ids with the event's. Both ids are unique per connection, so tenants cannot share a WABA, but a WABA can hold numbers this platform never linked. For such a sibling number the old code (a) processed its customers' messages as the linked tenant's, (b) re-pointed the tenant's stored number to the sibling (replies could leave from the wrong number), and (c) let a lifecycle event for the sibling disconnect the tenant. Identifiers naming two different rows also matched both and `first()` picked one.

The fix is on `fix/meta-webhook-connection-routing` (exact phone number is authoritative, a WABA never substitutes for it, stored ids are never rewritten). **Run live tests only from a checkout that contains it**; this tooling branch alone still has the old routing.
