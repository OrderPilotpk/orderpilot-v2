# Staging end-to-end test plan

Run this on **staging** (`develop`) before the production deploy, and run the short smoke test again on production right after it.
No real money is used anywhere in this plan: wallet top-ups on staging are test requests with a dummy receipt, verified by a SuperAdmin test account. Never use a real restaurant's account or a real customer's phone number except the owner's own test phone.

## 0. Before you start

| Item | Detail |
| --- | --- |
| Environment | Dashboard `https://staging.orderpilot.pk`, API `https://staging-api.orderpilot.pk`, storefront at the restaurant's staging address (`<slug>.staging.orderpilot.pk` when subdomains are used) |
| Accounts | Two separate test restaurants (A and B) each with an owner; one manager and one operator in restaurant A; one SuperAdmin test account |
| Phones | One phone for the customer role, one for the owner's WhatsApp |
| Build | Note the commit shown in the last staging deploy and write it in the result table |
| Time | About 90 minutes for the whole plan |

Run the automated smoke test first. It takes under a minute and needs no login:

```
bash scripts/smoke/public-smoke.sh https://staging-api.orderpilot.pk https://staging.orderpilot.pk <storefront-url-or->
```

Stop and fix anything that FAILs before going on.

## 1. How to record results

For each scenario write **Pass**, **Fail** or **Blocked**, the time, who ran it, and a screenshot or the order number for any Fail. A scenario passes only if every "Expect" line is true. One Fail on a section marked **Blocker** stops the launch until it is fixed and the section is run again from the top.

## 2. Scenarios

### A. Customer orders from the web storefront (Blocker)
1. On a phone, open restaurant A's storefront link. **Expect:** menu loads in under 3 seconds on mobile data, photos show, prices are in Rs.
2. Add two dishes, one with a size or add-on. **Expect:** cart total is correct, add-on price is added once.
3. Choose **Pickup**, enter a name and the test phone number, add an order note, place the order. **Expect:** a confirmation screen with an order number. Pressing the button twice quickly creates **one** order.
4. Open the tracking page from the confirmation. **Expect:** status "Order received", steps worded for pickup (Collected, not Delivered).
5. Repeat with **Delivery** and an address inside the delivery area, then one outside it. **Expect:** inside gets a delivery fee, outside is refused with a clear message, no server error.
6. Open a made-up tracking address. **Expect:** a clean "not found", never a blank page.

### B. Restaurant handles the order in the dashboard (Blocker)
1. As owner of A, within 30 seconds the new order appears in Orders and on Home ("1 new order waiting"). **Expect:** the alert sound or strip appears if enabled.
2. Open the order. **Expect:** items, note, customer phone, total all match what the customer saw.
3. Press **Confirm**. **Expect:** status changes, customer's tracking page changes to "Confirmed" within about 30 seconds.
4. Move it through **Start preparing, Mark ready, Mark collected** (or delivered). **Expect:** each step shows in the order history with a time; customer page follows.
5. Use **Send update on WhatsApp** from the order. **Expect:** WhatsApp opens with the customer's number and a message that matches the status. Nothing is sent until you press send.
6. Cancel a second test order with a reason. **Expect:** it cannot be cancelled without a reason of at least 3 characters; the customer sees "cancelled".
7. As the operator account, try to cancel a **paid** order and to verify a payment. **Expect:** both are refused with a clear message.

### C. Table QR ordering (Blocker if dine-in is offered at launch)
1. Create a table in Settings, download its QR, scan it with a phone. **Expect:** the menu opens with the table already set.
2. Place an order from the table, then a second one from the same table. **Expect:** both show against the table in the dashboard; cash orders must be marked paid before they can be completed.
3. Open an old or edited QR (rotate the table's code first). **Expect:** the old code is refused with a clear message.

### D. WhatsApp ordering with the wallet (Blocker)
1. Restaurant A on the **trial**: connect the WhatsApp test number. **Expect:** Settings shows connected; Home no longer shows the disconnected alert.
2. From the customer phone send "Hi" and order two dishes by chat. **Expect:** the assistant replies in the language used, quotes prices from the real menu, asks for the order type and address when needed, and confirms the order. The order appears in the dashboard marked as a WhatsApp order.
3. Ask for something not on the menu, ask for a discount, send a voice note, send a photo. **Expect:** no invented dishes, prices or promises; a polite answer or a handover to a person.
4. Press **Take over** in the inbox and reply as staff, then hand back. **Expect:** the assistant stops while a person is in charge and resumes after.
5. **Commission during the trial:** complete the order. **Expect:** commission is Rs. 0 (trial rate) in the order and in the wallet history.
6. Move restaurant B out of the trial. [Engineer to confirm how this is done safely on staging: for example by using a test restaurant whose trial has already ended. Do not edit production data.] Then repeat one order. **Expect:** the commission is 5% of the eligible order value, capped at Rs. 100 for the restaurant that has the Turkish Hub rate, and a hold appears first, then settles when the order completes. Cancel one order. **Expect:** the hold is released and the balance returns.
7. Note the exact balance, reserved and available figures before and after each step in the result table. They must match the wallet history line by line.

### E. Wallet top-up and SuperAdmin verification (Blocker, no real money)
1. As owner of B, open Wallet & Billing, press **Add money**, choose a test amount, attach a dummy receipt image. **Expect:** the request shows as "waiting for verification", the balance does **not** change yet.
2. As SuperAdmin, open Finance, find the request, **verify** it. **Expect:** the balance rises by exactly the amount, once; the request cannot be verified a second time; Finance overview and the restaurant's wallet show the same figure.
3. Submit a second request and **reject** it with a reason. **Expect:** no balance change; the restaurant sees the rejection and the reason.
4. Reverse the verified top-up as SuperAdmin if the action exists. **Expect:** the balance goes back and the ledger shows both lines.
5. Double-click the verify button, and verify from two browser tabs at once. **Expect:** still only one credit.

### F. Roles and tenant isolation (Blocker)
1. Log in as owner of A in one browser and owner of B in another.
2. Copy an order link or ID from A and try to open it while logged in as B (change the address by hand). **Expect:** not found or forbidden, never A's data.
3. Do the same for a menu item, a customer, a conversation and a table. **Expect:** same result.
4. As the manager and operator of A, open Settings, Wallet & Billing, SuperAdmin pages. **Expect:** each role sees only what its role allows; SuperAdmin pages refuse non-SuperAdmins.

### G. Failure behaviour (Blocker)
1. Turn the phone's internet off in the middle of placing an order. **Expect:** a clear message and no half-created order after the connection returns.
2. Disconnect WhatsApp in Settings. **Expect:** Home shows a clear alert with a Reconnect action; web orders still work.
3. Stop and restart the staging worker (or wait for a failed job to be forced) if the engineer can. **Expect:** orders and wallet are not duplicated after recovery.
4. Log out in one tab while another is open, and let a session expire. **Expect:** a sign-in screen, not a blank page or an error code.

### H. Phone and browser pass (Blocker for the top two rows)
| Browser | Device | Home | Orders | Order sheet | Settings | Storefront order |
| --- | --- | --- | --- | --- | --- | --- |
| Chrome | Android phone | | | | | |
| Safari | iPhone | | | | | |
| Samsung Internet | Android phone | | | | | |
| Chrome | Laptop | | | | | |
Check: nothing is cut off, every button is tappable with a thumb, text is readable without zooming, the keyboard does not hide the Save button.

### I. After you are done
1. Delete or mark every test order, test customer and test top-up so it cannot be mistaken for real data.
2. Re-run the smoke test.
3. Write the result table into the launch checklist.

## 3. Findings so far (from the automated smoke test run on staging on 24 Nov 2026)

| Result | Detail |
| --- | --- |
| Pass | API health, dashboard and its deep links, clean 404/422 on bad input, private routes refuse anonymous access, CORS accepts the dashboard and refuses an unknown origin, http redirects to https, certificates valid for 137 more days, answers under 1 second |
| Warning | The **dashboard host** (`staging.orderpilot.pk`) sends no `Strict-Transport-Security` and no `X-Content-Type-Options: nosniff` headers (the API host does). Fix: add a CloudFront response headers policy to the dashboard and storefront distributions (HSTS, nosniff, a frame option or CSP frame-ancestors, referrer policy). Do the same for production before launch. |
| Not tested | The storefront host (no restaurant address was supplied), everything that needs a login, WhatsApp, wallet |

## 4. Result table (copy for each run)

| Section | Result | Run by | Date and time | Build | Notes |
| --- | --- | --- | --- | --- | --- |
| Smoke | | | | | |
| A Web order | | | | | |
| B Dashboard | | | | | |
| C Table QR | | | | | |
| D WhatsApp and wallet | | | | | |
| E Top-up | | | | | |
| F Roles | | | | | |
| G Failures | | | | | |
| H Devices | | | | | |
