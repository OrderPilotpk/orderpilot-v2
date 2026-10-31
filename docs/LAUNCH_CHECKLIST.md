# Launch checklist (bot)

Roman Urdu mein, seedhe steps. Branch: **`release/qa-batch-2`**. Mera kaam (Claude) aur aap ka kaam alag likha hai.

## A. Merge aur staging (pehle ye)
1. **Aap:** GitHub par Actions minutes check karein (org -> Settings -> Billing and licensing -> Usage). 120+ minute hone chahiye.
2. **Claude (aap ke "haan" par):** PR 1 `ci/save-actions-minutes`, phir PR 2 `release/qa-batch-2` ko `develop` mein merge. Staging deploy ~20 min.
3. **Deploy ke baad checks (staging):**
   1. Login, menu.
   2. Settings -> Business Profile: opening/closing time dalein, Save, F5. Time wapas wahi ho.
   3. Logo upload.
   4. WhatsApp par "biryani" (chhote harf) likhein: Chicken Biryani milni chahiye.
   5. Ek location pin bhej kar dekhein: bot address ke taur par samajhe.
   6. Ek sticker bhej kar dekhein: koi jawab nahi, chat flag nahi.

## B. Bot ko real customers ke liye on karna (staging par pehle, phir production)
Environment variables (ECS task definition / Secrets). **Production ko haath lagane se pehle aap ki ijazat zaroori.**

| Variable | Value | Matlab |
|---|---|---|
| `AGENT_KERNEL_ENABLED` | `true` | Naya bot (Kernel) on |
| `AGENT_ORDERING_ENABLED` | `true` | Order lena on |
| `AGENT_KERNEL_MODEL` | (khali chhodein) | Default ab Haiku 5.5 hai |
| `AGENT_ROLLOUT_MODE` | `opt_in` pehle, phir `all` | Kis ke liye on |
| `AI_BEDROCK_PROMPT_CACHING` | `true` | Kharch ~64% kam (naapa hua) |
| `AI_BEDROCK_PRICING_ENABLED` | `true` | AI ka kharch rupaye mein dikhe |
| `AGENT_BUSINESS_DAILY_TURNS` | jaise `500` (khali/0 = band) | Restaurant ke din bhar ke bot-jawab ki hadd |
| `AGENT_CONVERSATION_MESSAGES` / `..._WINDOW_MINUTES` | default 20 / 10 | Ek chat ki rate limit |

Pehle `opt_in`: superadmin API `POST /api/v1/superadmin/businesses/{id}/features` mein `feature_key: ai_kernel`, `admin_override: true`. Ek ya do restaurants par kuch din dekhein, phir `AGENT_ROLLOUT_MODE=all`.
Wapas jane ka tareeqa: us business ke liye `ai_kernel` = `false` (ya `AGENT_ROLLOUT_MODE=off`). Dhyan: jo chat Kernel ko mil chuki, wo purane bot ko wapas nahi jati; mode off ho to us ka message ruk jata hai aur chat staff ke liye flag hoti hai.

## C. Release gate (har bare badlav se pehle)
```
foreach ($s in 'kernel_ordering','kernel_quality','kernel_facts','kernel_menu','kernel_restaurant','kernel','kernel_consent','kernel_heldout','kernel_largemenu') {
  php artisan ai:eval --suite=$s --min-pass-rate=0.9 --model=global.anthropic.claude-haiku-5-5
}
```
(PowerShell; har suite alag chalti hai.) Pass rate 90% se kam, model block, ya koi zero-tolerance galti ho to command error deti hai.
Sirf Sonnet judge (default) istemal karein. `kernel_heldout` par tuning na karein.

## D. Nigrani (launch ke baad roz)
- `php artisan bot:health --hours=24` ya superadmin `GET /api/v1/superadmin/bot-health`.
- Status `alert` (5% se zyada turns fail), `warn` (Bedrock throttling ya atke hue run): foran dekhein.
- "Chats waiting for staff" ginti ko dekhein; owner ko inbox mein jawab dena hai.

## E. Launch ke baad (abhi nahi)
Haiku-only safayi (BYOK/Gemini screens hatana), Laravel 12, non-root container, baqi P1/P2 list (`docs/QA_TRACKER.md`).
