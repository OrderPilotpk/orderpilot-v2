# Where the legal pages must be shown

Drafts: `PRIVACY_POLICY_DRAFT.md`, `TERMS_OF_SERVICE_DRAFT.md`, `REFUND_AND_CANCELLATION_DRAFT.md` in this folder. They need lawyer review first (see the note at the top of each).

## What the code already does

The code already links to two pages, both on a host this repository does not contain:

| Place | What exists | File |
|---|---|---|
| Restaurant sign-up (dashboard) | A required checkbox "agree" with links to `https://www.orderpilot.pk/terms` (Terms of Service) and `https://www.orderpilot.pk/privacy` (Privacy Policy). The sign-up cannot continue unless it is ticked. The tick is checked in the browser only: the backend does not receive or store it. | `frontend/src/features/auth/SignupPage.tsx` (lines about 508 to 536), `frontend/src/lib/validations.ts` (`agreeTerms`) |
| Storefront checkout | Under the "Place Order" button: "By placing this order, you agree to our Terms of Service and Privacy Policy", linking to the same two URLs (open in a new tab). The page also accepts custom links as props. A test locks the URLs. | `webui/src/features/storefront/customer-checkout-page.tsx` (lines about 115, 116, 635 to 645), `webui/src/__tests__/checkoutLegalLinks.test.tsx` |

## Gaps

1. The pages themselves are not in this repository. `https://www.orderpilot.pk/terms` and `https://www.orderpilot.pk/privacy` must exist and load before launch, or both links lead to an error page. [OWNER TO CONFIRM: is there a marketing site at `www.orderpilot.pk` and who edits it?] Nothing was checked online.
2. No link to the Refund and Cancellation page anywhere. It needs a URL (suggested `https://www.orderpilot.pk/refunds`) and a link in the places below.
3. The storefront has no footer and no menu-page link: customers only see the legal links at checkout. Customers who only browse, or who order through WhatsApp, never see them.
4. WhatsApp: no privacy notice is sent in the conversation. [OWNER TO CONFIRM WITH LAWYER: whether a short first-message notice or a link in the restaurant profile is required. Meta also requires a privacy policy URL for the WhatsApp Business account / app: confirm in the Meta app settings.]
5. Sign-up consent is not recorded on the server (no date, version or IP). If you need proof of acceptance, a small backend change is needed: store the accepted version and time. [ENGINEERING / OWNER TO DECIDE]
6. Dashboard: no link in the app footer, settings page or billing/wallet page. The Top-up flow should link to the refund policy next to the payment instructions.

## Where each page must be shown

| Page | Required places | Exists in code? |
|---|---|---|
| Terms of Service | Sign-up form; storefront checkout; footer of the public website; dashboard (settings or footer) | Sign-up: yes. Checkout: yes. Others: no |
| Privacy Policy | Sign-up form; storefront checkout; storefront footer/menu page; footer of the public website; Meta app and WhatsApp Business settings; dashboard | Sign-up: yes. Checkout: yes. Others: no |
| Refund and Cancellation | Wallet top-up screen in the dashboard; sign-up (optional); footer of the public website; storefront checkout (restaurant-level policy, see below) | No |

Note: the refund and cancellation text has two audiences. Section 1 to 6 is for restaurants (OrderPilot's wallet), shown in the dashboard and sign-up. Section 7 is about restaurants' own customers; the restaurant decides. Consider splitting the page, or adding a "cancellation and refund policy" field in each restaurant's settings, shown at checkout. [OWNER TO DECIDE]

## Smallest code changes if the owner agrees (not made)

- Add a footer to the storefront menu and checkout pages with Terms, Privacy and Refund links (`webui/src/features/storefront/customer-menu-page.tsx`, and the checkout page).
- Add the refund link beside the wallet top-up instructions in the dashboard Wallet and Billing page.
- Send the accepted terms version and time with the sign-up request and store it.

## Checklist before launch

- [ ] Lawyer has reviewed all three drafts and all `[OWNER TO CONFIRM]` marks are answered or removed.
- [ ] Pages are published and the two existing URLs return the final text.
- [ ] Refund page URL decided and linked.
- [ ] Meta business and app settings have the privacy policy URL.
- [ ] Support email or number in the policies works.
