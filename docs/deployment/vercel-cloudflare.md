# Vercel + Cloudflare Setup

Cloudflare should remain the DNS authority for `orderpilot.pk` so existing Email Routing records are preserved.

## DNS records

Keep all existing Cloudflare Email Routing MX/TXT records unchanged.

Add/update these application records:

| Name | Type | Target |
| --- | --- | --- |
| `orderpilot.pk` | A/CNAME | Vercel marketing project target |
| `app.orderpilot.pk` | CNAME | Vercel frontend project target |
| `*.orderpilot.pk` | CNAME | Vercel Web UI project target |
| `api.orderpilot.pk` | CNAME | AWS ALB DNS name |

## Vercel projects

Create two Vercel projects from the same GitHub repo:

### Admin frontend

- Root directory: `frontend`
- Build command: `npm run build`
- Output directory: `dist`
- Domain: `app.orderpilot.pk`
- Env:

```text
VITE_API_BASE_URL=https://api.orderpilot.pk/api/v1
```

### Tenant Web UI

- Root directory: `webui`
- Build command: `npm run build`
- Output directory: `dist`
- Domain: `*.orderpilot.pk`
- Env:

```text
VITE_API_BASE_URL=https://api.orderpilot.pk/api/v1
```

## Custom restaurant domains later

Custom domains should be managed through Laravel admin by calling the Vercel Domains API server-side.

Do not expose the Vercel API token in frontend code.

Suggested backend domain table:

- `business_id`
- `hostname`
- `type`: `default_subdomain` or `custom_domain`
- `status`: `pending`, `verifying`, `active`, `failed`
- `verification_token`
- `ssl_status`
- `is_primary`
- `verified_at`

## CORS direction

Do not leave production CORS as `*` once custom domains are active.

Recommended behavior:

- Allow `https://app.orderpilot.pk` for authenticated admin app.
- Allow verified tenant storefront hostnames for public storefront/order endpoints.
- Reject arbitrary unknown origins.
