# PR banane aur merge karne ka order

Last updated: 2026-10-29. `release/qa-batch-2` ab `68dcb25` par hai. Roman Urdu mein, simple steps. Aap ne 2026-10-29 ko ijazat di hai ke **1 November ke baad Claude khud PR 1 phir PR 2 develop mein merge karega** (sirf ye do; production, Meta webhook aur AWS ko haath nahi lagayega). Agar aap khud merge karna chahein to neeche ke steps wohi hain.

## Pehle ye samajh lein

- GitHub Actions ke minutes **1 November** ko reset honge. Us se pehle sirf 10% (~197 min) bache hain, aur budget `$0` hai, is liye minutes khatam hone par Actions ruk jayega (koi bill nahi).
- Har PR par CI chalti hai, aur har merge ke baad staging deploy chalta hai (~20 min). Isliye maine saare fixes **sirf 2 PR** mein jama kar diye hain.
- Dono PR ka base **`develop`** hona chahiye.
- Local par maine in dono ko `develop` ke upar merge karke poori tests chalayi hain: backend **2005 pass**, frontend **710 pass**, TypeScript clean. Koi conflict nahi.

## Order (1 November ke baad)

### PR 1: `ci/save-actions-minutes` (chhota, pehle)

Kya karta hai: CI ke minutes bachata hai (purani run cancel, docs-only change par CI nahi, `develop` par merge ke baad CI dobara nahi).

1. **GitHub → Pull requests → New pull request. base `develop`, compare `ci/save-actions-minutes`. Create karein.**
2. **CI green hone ka intezar karein, phir Merge karein.**
3. **Staging deploy ki zaroorat nahi** (sirf CI file badli hai, backend/frontend nahi). Agar deploy chale to chalne dein.

### PR 2: `release/qa-batch-2` (bada, 25 fixes ek saath)

Kya shamil hai (saare ek hi PR mein):

| Item | Kya theek hua |
|---|---|
| SES-1 | Meta webhook ka routing fix (connection ke hisaab se) |
| SEC-A1 | Cookie wala login token ab expire/revoke ka khayal rakhta hai |
| PRF-D3 | Bedrock ke timeouts (AI call latak nahi sakti) |
| PRF-D2 | Bot job ka timeout, retry aur fallback jawab |
| BOT-E1 | WhatsApp send fail hone par retry aur chat flag |
| SEC-B1 | Logo/flyer upload ki extension content se, nginx rule |
| OPS-F4 | `.dockerignore` aur worker `stopTimeout` 120 |
| OPS-F3 | Production frontend deploy se pehle `npm test`, aur deploys ek saath nahi chalte |
| BOT-E2 | Worker beech mein mar jaye to retry cart mein same cheez dobara nahi daalta (staff ko flag) |
| BOT-E7 | AI kharch ke guard: bohat lamba message kaat diya jata hai, ek chat 10 minute mein 20 se zyada messages nahi, aur (optional) business ka daily budget |
| BOT-C1 | Bedrock calls ka kharch (dollar) hisaab mein aata hai, default band (`AI_BEDROCK_PRICING_ENABLED`) |
| BOT-C2 | Prompt caching (default band, `AI_BEDROCK_PROMPT_CACHING`): test mein kharch 64% kam, jawab wohi |
| BOT-Q1 | Haiku bot ki tuning: seedha add karna, "g" se confirm, Roman Urdu lafz (test ke saath, examples generic) |
| BOT-Q2 | Sasta Haiku model ek ek restaurant ke liye on karna (superadmin feature `ai_efficient_model`), default band |
| PRF-D15 | Menu/category/add-on/deal ki search ab bade-chhote harf ka farq nahi karti (PostgreSQL par "biryani" ab "Chicken Biryani" milti hai) |
| SES-3 | Voice note aaye to owner ka likha jawab (Settings > AI Preferences > Voice Note Reply), warna default text |
| SES-2 | Naye bot (Kernel) ko real customers ke liye on karne ka switch `AGENT_ROLLOUT_MODE` (default band) |
| BOT-E4 | Sticker/reaction ignore, location pin address ban kar bot ko, unreadable type par naram note |
| SES-5 | Bade menu (163 items) ka fixture aur test, Roman Urdu lafz aur menu summary ki zabaan theek |
| SES-7, SES-8 | `bot:health` (bot theek hai?) aur `ai:eval --min-pass-rate` (release gate) |
| Haiku default | `AGENT_KERNEL_MODEL` ka default ab Haiku 5.5 |
| BUG-H1 | Opening/closing time ab save hota hai, time box sahi dikhta hai |
| FEAT-H2 | Naya option: "Reply only during opening hours" (default OFF) |

1. **GitHub → New pull request. base `develop`, compare `release/qa-batch-2`. Create karein.**
2. **CI green hone ka intezar karein, phir Merge karein.**
3. **Staging deploy khatam hone ka intezar karein (~20 min). Backend deploy, frontend deploy aur webui deploy teeno GitHub Actions mein green hon.**

## Staging deploy ke baad check karein

1. **Login karein aur menu kholein. Chalna chahiye.**
2. **WhatsApp par English message bhejein: "I want 2 chicken biryani please". Jawab English mein aana chahiye.**
3. **Settings → Business Profile: opening aur closing time dalein, Save karein, page refresh karein. Time wapas na jaye aur time box mein `--:--` na aaye.**
4. **Settings → Business Profile: logo upload karein. Dikhna chahiye. Menu flyer bhi upload karke dekhein.**
5. **(Optional) Settings → AI Preferences: "Reply only during opening hours" ON karein, Fallback Message likhein, band waqt message bhej kar dekhein ke wohi message aaye. Test ke baad zaroorat na ho to OFF kar dein.**
6. **Agar prod/staging mein `DB_QUEUE_RETRY_AFTER` ya `REDIS_QUEUE_RETRY_AFTER` explicitly set hai, to usay 180 ya zyada kar dein (PRF-D2 ke liye).**

## Pehle se merge ho chuke

- PR #53 (OPS-F2, symfony/commonmark update) aur PR #54 (BOT-E5, English language detection) `develop` mein hain.

## Ye PR/branches mat merge karein

- **PR #55 (`fix/bot-e1-send-retry`)**: Close kar dein. Iska kaam `release/qa-batch-2` mein pehle se hai, warna wohi code do baar jayega.
- **PR #11 (`ebadwebdev9231`, Dual Billing)**: hamara nahi hai. `develop` se peeche hai aur 5 files mein conflict hai. Unhein bolein ke PR 1 aur PR 2 merge hone ke baad apni branch `develop` par rebase karein.
- **`docs/qa-tracker`**: sirf tracker hai. Merge karna zaroori nahi.
- Ye purani branches ab `release/qa-batch-2` mein shamil hain, in ke alag PR na banayein: `integration/qa-batch-1`, `fix/meta-webhook-connection-routing`, `fix/sec-a1-cookie-token-expiry`, `fix/prf-d3-bedrock-timeout`, `fix/prf-d2-queue-timing`, `fix/bot-e1-send-retry`, `fix/sec-b1-upload-extension`, `fix/ops-f4-container-hardening`, `fix/business-hours-save`, `feat/ai-only-during-open-hours`.

## Agar kuch toote

- Koi bug mile to PR revert karein (GitHub PR page par "Revert" button) aur mujhe batayein. Main alag se theek karunga.
- Agar Docker build fail ho to sab se pehle `backend/.dockerignore` (OPS-F4) ko shak ki nigah se dekhein, aur mujhe error bhejein.

## Abhi baqi (merge ke baad ki list)

- **OPS-F4b**: container ko non-root chalana. Docker test ke baghair nahi karunga.
- **OPS-F2b**: Laravel 11 se 12 upgrade. Aap ka faisla chahiye.
- **OPS-F3, BOT-E7** aur baqi tracker items: `docs/QA_TRACKER.md` dekhein.
