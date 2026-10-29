# Local par test karne ki guide (QA batch 2)

Ye guide `E:\op-worktrees\local-dev` ke liye hai. Roman Urdu mein, har kaam numbered steps mein. Commands **PowerShell** ke liye hain.

Branch: **`test/local-qa-batch-2`** = aap ki purani local branch (`test/local-e2e-sonnet-whatsapp`) + `release/qa-batch-2` (saare 11 fixes) + 2 local helper commands.

## Kya test hoga

| Fix | Kaise test hoga |
|---|---|
| BUG-H1 opening/closing time save | Dashboard (browser) |
| FEAT-H2 bot sirf khulne ke waqt | Dashboard + `local:chat` |
| BOT-E5 English order | `local:chat` |
| SEC-B1 logo/flyer upload | Dashboard (browser) |
| BOT-E2, BOT-E1, PRF-D2, PRF-D3, SEC-A1, SES-1, OPS-F2/F3/F4 | Automated tests (neeche step 5). Asli WhatsApp ke baghair inhe haath se chalana mushkil hai. |

**Is guide mein WhatsApp, ngrok aur Meta webhook ki zaroorat nahi.** Bot ko `local:chat` command seedha test conversation par chalata hai (asli Sonnet 5.5, Bedrock ke zariye), aur kisi asli phone ko kuch nahi jata. Asli WhatsApp wala test (Meta webhook badalna) alag hai, wo aakhir mein "Optional" mein hai.

---

## 1. Ek baar ka setup

1. **PowerShell kholein aur local-dev mein jayein:**
   `cd E:\op-worktrees\local-dev`
2. **Dekhein ke koi apna kaam adhoora to nahi:** `git status`. Sirf `backend/storage/local-dev/` untracked dikhna chahiye. Agar kuch aur badla hua hai to pehle mujhe batayein.
3. **Nayi branch par jayein:**
   `git fetch origin`
   `git switch test/local-qa-batch-2`
4. **Backend packages update karein** (symfony/commonmark update hua hai):
   `cd backend`
   `composer install`
5. **Database update karein:**
   `php artisan migrate --force`
6. **Test restaurant aur khule hours:**
   `php artisan local:whatsapp-test-tenant --hours=open`
   (Agar pehle Meta number link tha to wo jaisa tha waisa rehta hai.)
7. **Dashboard ka login banayein:**
   `php artisan local:dashboard-user`
   **Screen par jo e-mail aur password aaye, wo kahin note kar lein.** Password sirf ek baar dikhta hai. Dobara chalane se naya password ban jata hai.
8. **AWS (bot ke liye) check karein:**
   `php artisan local:bedrock-check`
   Agar `ExpiredToken` aaye to pehle: `aws login --profile orderpilot-local-bedrock`
9. **Frontend ke packages:**
   `cd ..\frontend`
   `npm ci`

## 2. Start karna (2 terminal)

1. **Terminal 1 (backend):**
   `cd E:\op-worktrees\local-dev`
   `powershell -ExecutionPolicy Bypass -File scripts\local-dev\local-dev.ps1 -Action up`
   (Ye API `http://127.0.0.1:8000` aur 1 worker chalata hai. `-Tunnel` **mat** lagayein.)
2. **Terminal 2 (frontend):**
   `cd E:\op-worktrees\local-dev\frontend`
   `npm run dev`
3. **Browser mein kholein:** `http://localhost:5173` aur step 1.7 wale e-mail/password se login karein.

Agar `local-dev.ps1` kisi check par ruk jaye (jaise port 8000 busy ya doosra worker chal raha hai), to jo wajah likhi aaye wo theek karein. Wo script jaan-boojh kar bahut strict hai.

---

## 3. Dashboard tests

### Test A: opening/closing time save hota hai (BUG-H1)

1. **Settings → Business Profile kholein.**
2. **Opening Time `09:30`, Closing Time `23:15` dalein, "Save Changes" dabayein.** "updated successfully" aana chahiye.
3. **Page refresh (F5) karein.** Dono time boxes mein `09:30` aur `23:15` hi dikhne chahiyen. `--:--` nahi.
   Pehle (purane code mein) refresh par purani time wapas aati thi aur box khali dikhta tha.
4. **Raat wali closing:** Opening `12:00`, Closing `03:00`, Save, F5. Dono wapas wahi dikhne chahiyen.
5. **Galat input:** sirf Opening dalein aur Closing khali chhodein, Save. Error aana chahiye aur purani time nahi badlni chahiye.

### Test B: bot sirf khulne ke waqt (FEAT-H2), dashboard wala hissa

1. **Settings → AI Preferences kholein.** "Reply only during opening hours" ka switch **OFF** hona chahiye (default).
2. **Switch ON karein.**
3. **Fallback Message mein likhein:** `Hum abhi band hain, subah 10 baje milte hain.`
4. **"Save AI Preferences" dabayein, phir F5.** Switch ON hi rehna chahiye aur message wohi.

### Test C: logo upload (SEC-B1)

1. **Settings → Business Profile mein logo upload karein** (ek normal PNG). Logo dikhna chahiye.
2. **File check karein:** naye PowerShell mein
   `Get-ChildItem E:\op-worktrees\local-dev\backend\storage\app\public\business-logos | Sort-Object LastWriteTime | Select-Object -Last 3`
   Naya file `logo_....png` hona chahiye.
3. **Naam badal kar:** Explorer mein ek PNG ki copy banayein aur uska naam `photo.jpg` rakhein. Wo upload karein. Upload ho jayegi, lekin saved file ka naam phir bhi `.png` par khatam hona chahiye (asal content ke mutabiq), `.jpg` par nahi.
4. **PHP naam:** ek PNG ka naam `shell.php` rakhein aur upload karein. **Error aana chahiye** ("Supported formats..."), file save nahi honi chahiye.
5. **Menu flyer** bhi isi tarah (Menu section ka flyer upload) ek normal PNG se check karein.

---

## 4. Bot tests (`local:chat`, bina WhatsApp ke)

Ye commands `E:\op-worktrees\local-dev\backend` mein chalayein. Har command ek customer message bhejta hai aur bot ka jawab dikhata hai.

### Test D: English order (BOT-E5)

1. **Nayi baat shuru karein:** `php artisan local:chat "reset"`
2. **English order:** `php artisan local:chat "I want 2 chicken biryani please" --cart`
   **Bot ka jawab English mein hona chahiye** aur `Cart: 2 x Chicken Biryani` dikhna chahiye.
3. **Roman Urdu:** `php artisan local:chat "bhai ek zinger burger chahiye" --cart`
   Jawab Roman Urdu mein.
   **Note:** model pichli baat-cheet ki zabaan se bhi asar leta hai. Pehle Roman Urdu mein baat hui ho to English ka pehla jawab kabhi Roman Urdu mein aa sakta hai. Ghalat tabhi samjhein jab fresh `reset` ke baad bhi English message ka jawab Roman Urdu mein aaye.

(PowerShell mein `"/reset"` bhi chalta hai. Git Bash mein `/reset` ka path ban jata hai, wahan sirf `reset` likhein.)

### Test E: bot sirf khulne ke waqt (FEAT-H2), bot wala hissa

Pehle Test B poora ho (switch ON, fallback message saved).

1. **Restaurant ko "band" karein:**
   `php artisan local:whatsapp-test-tenant --hours=closed`
2. **Pehla message:** `php artisan local:chat "menu bhejo" --fresh-notice`
   Jawab **bilkul aap ka fallback message** hona chahiye, `[closed_hours_notice]` tag ke saath. Bot ne AI call nahi ki.
3. **Dobara message (ek ghante ke andar):** `php artisan local:chat "koi hai?"`
   **Koi jawab nahi** ("no reply. Quiet on purpose..." likha aayega). Notice ek ghante mein sirf ek baar jata hai.
4. **Dobara notice dekhne ke liye:** `php artisan local:chat "menu bhejo" --fresh-notice`
5. **Fallback message khali kar ke** (Settings → AI Preferences → message mita kar Save), phir `local:chat "menu bhejo" --fresh-notice`: default message aana chahiye ("Hum abhi band hain. ...").
6. **Restaurant "khula" karein:**
   `php artisan local:whatsapp-test-tenant --hours=open`
   `php artisan local:chat "menu bhejo"`
   **Ab bot normal jawab (menu) de.**
7. **Switch OFF ka test:** band karein (`--hours=closed`), Settings mein switch **OFF** karke Save karein, `php artisan local:chat "menu bhejo"` — bot **normal jawab** de, notice nahi.
8. **Hours na hon to bot chale:** ye step optional hai, automated tests isko cover karte hain.

Note: `--hours=open/closed` har din ko khula ya band mark karta hai. Test A mein aap ne jo time dale hain (09:30 to 23:15), "khula" tabhi hoga jab abhi ka waqt us range ke andar ho. Agar abhi us range ke bahar ho, to time badal dein (Test A ki tarah) ya `--hours=closed` wala natija hi dekhein.

---

## 5. Automated tests (sab fixes ek saath)

1. **Backend:** `cd E:\op-worktrees\local-dev\backend` phir `php artisan test`
   Natija: **sab pass** (lagbhag 2010 tests). 3 se 4 minute lagte hain.
2. **Frontend:** `cd E:\op-worktrees\local-dev\frontend` phir `npm test`
   Natija: **710 pass**. `npx tsc --noEmit` mein koi error nahi aani chahiye.

---

## 6. Band karna aur wapas jana

1. **Dono terminal band:**
   `powershell -ExecutionPolicy Bypass -File scripts\local-dev\local-dev.ps1 -Action down` (Terminal 1 ke folder se)
   Terminal 2 mein `Ctrl+C`.
2. **Apni purani branch par wapas:** `git switch test/local-e2e-sonnet-whatsapp`

## Optional: asli WhatsApp par test

Iske liye Meta webhook ko ngrok par badalna padta hai, jisse staging ke WhatsApp events kuch der ke liye ruk jate hain. **Ye sirf aap ki ijazat aur interruption window ke saath, [docs/local-dev-whatsapp-sonnet.md](local-dev-whatsapp-sonnet.md) ke "Cutover and restore" steps ke mutabiq hoga.** Mujhe batayein jab karna ho.

## Agar kuch ghalat lage

- **`ExpiredToken` / bot ka jawab nahi:** `aws login --profile orderpilot-local-bedrock`, phir `php artisan local:bedrock-check`.
- **"Refusing to run":** `.env` mein `APP_ENV=local` aur `DB_DATABASE` ka path `local-dev` wale SQLite file ka hona chahiye (`backend/.env.local-dev.example` dekhein).
- **Login nahi hota:** `php artisan local:dashboard-user` dobara chalayein, naya password lein.
- **Frontend "network error":** Terminal 1 (API) chal raha ho aur `http://127.0.0.1:8000/up` khulta ho.
- **Koi test fail ho:** poora error text (screenshot ya copy) mujhe bhej dein, aur batayein ke kaunsa Test (A, B, C, D ya E) tha.
