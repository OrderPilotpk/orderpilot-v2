# Dashboard redesign, Part 2: WhatsApp inbox

Branch `design/dashboard-home-orders`, on top of Part 1 (`bb3d3ce`). Frontend only. No API, permission, polling, realtime, unread or
hand-off behaviour changed. No new dependencies.

Files: `features/inbox/WhatsAppInbox.tsx` (render block rewritten, logic above it untouched apart from the status icon and presence
helpers), `features/inbox/ActiveOrderReceiptCard.tsx` (rewritten as a chit), `features/inbox/SecureMedia.tsx` (tokens and copy).

## What the screen is for

A counter where staff answer customers quickly. Three questions, in order:

1. Who needs me? (the chat list: name, one-line preview, time, and a state only when it changes what staff should do)
2. What did they say, and who is answering them? (the thread, with one plain line about who is answering and the one action that changes it)
3. What do I need to know about them? (customer details: call, copy, their order in progress)

## Plan and critique

| Audit finding or template habit | Decision |
| --- | --- |
| The alert panel covered the open chat on phones | Already fixed by the foundation (in-page strip). Nothing floats over the composer now |
| 20 of 40 controls on an open conversation under 44px | Every control in the inbox is 44px on phones (36 to 40px on desktop through the kit sizes) |
| Every row said "AI Handled" in a tinted pill, plus a coloured dot on an avatar | No avatar in the list. A state is written only when it matters: "Needs a person" (warning), "You are replying", "Assistant paused", "Blocked" (danger). The usual case says nothing |
| Hand-off spread over two header buttons, a coloured ribbon and a second banner above the composer, all saying the same thing | One line under the header: who is answering, and one action (Take over / Hand back to assistant / Resume assistant / Unblock contact). Pausing, and taking over while paused, moved into Conversation options, so no behaviour is lost |
| `SYSTEM ALERT` and `CONVERSATION BLOCKED:` in capitals, a pulsing red ribbon | Plain sentences, warning or danger tint, no pulse |
| Bubbles in a hard-coded WhatsApp green, sender name in tiny bold text | Customer on the left on paper, assistant on the right on the counter tone, staff on the right on the accent tint. Every bubble starts with a screen-reader-only author ("Customer:", "Assistant:", "Sana (staff):") |
| One flat stream of messages | Day headings (Today, Yesterday, the date) when the server sends message times |
| Copy action only on hover, ticks in a one-off blue | Copy sits beside the time, visible on hover and keyboard focus. Ticks use the text roles and the accent for "read", with spoken labels |
| Active order as a tinted card with five coloured status pills | The same kitchen chit as the order board: number, stage as a dot and a word, item lines, totals in tabular figures, how it is paid and delivered, one "Open order" button |
| Customer panel with an avatar ring, uppercase metric labels | Name, number, presence in words, Call and Copy number (44px), two plain figures, the order in progress |
| Wordy placeholders ("Type your message...", "Search in this chat...") | "Type a reply", "Search this chat", "Search chats" |

The first draft kept the coloured avatar in the list. Compared with Part 1's ruled lists it read as the default chat template and did not
help anyone find a customer faster than the name does, so it was removed from the list and kept only (neutral, initials) in the
customer panel.

## Slop check (unslop)

Checked against the "signs" and "tokens" lists of **unslop** by Damir Sokolovsky (CC BY 4.0, https://github.com/heydamir/unslop).
Read only, nothing copied.

| Sign | Result |
| --- | --- |
| Uppercase tracked labels | Removed (`TEST`, `BLOCKED`, `TEST MODE`, `Local Simulation`, metric labels) |
| Glowing or tinted pills for status | Removed. Plain words in the text roles, colour only for warning and danger |
| Emoji in copy (`🎤`) | Removed |
| A sparkle for anything AI | Removed |
| `animate-pulse` on things that are not live | Removed (needs-attention badge, ribbon, typing, skeletons) |
| `transition-all`, hover scaling | Removed (bubbles, image preview, history button) |
| One-off pixel text (`text-[9px]`, `text-[10px]`, `text-[11px]`) | Removed; 12px only for meta text |
| Wordy placeholders | Shortened |
| Many tints of one hue | One accent, used for the unread count, the selected row bar, staff bubbles and the main action |

Enforced by `dashboardPart2InboxTokens.test.ts`: no hex colours, no palette classes, no `bg-white`, no deprecated `brand-*`/`status-*`
aliases, no `uppercase`, `tracking-wide*`, `transition-all`, `animate-pulse`, `text-[Npx]`, gradients, `hover:scale-`, `shadow-[`, emoji.

## What changed

### Chat list
- Header "Chats" with the count, "New test chat" (managers only, unchanged permission), search, and five filters as a pressed-state group.
- Rows: name (bold when unread), time, one-line preview, unread count (with a title) or the manual-unread dot, then the state line and the
  recent order number only when there is one. The selected row has `aria-current` and an accent bar.
- The row menu button is always visible on phones (it was hover-only, so unreachable by touch) and named after the customer.
- Sync error, loading, error and empty states reworded; "No chats yet", "No unread chats", "Choose All to see every chat".

### Conversation
- Header: back button (phones), name, number, area, "Test chat" marker; icon buttons for search, select, options and customer details,
  all 44px on phones with names and pressed state.
- Hand-off line as above (`data-testid="inbox-handling-line"`), with a role of status.
- Search bar with a label, result count announced politely, "Jump" / "Load and jump".
- Selection bar: "Select all", "Cancel", "Delete selected" (destructive button). Message select toggles are named and pressed.
- Thread as a log region, day headings, system events as quiet centred text, system alerts as a warning note.
- Composer pinned at the bottom with safe-area padding: labelled field ("Reply to …"), 44px Send. Placeholders explain why the field is off
  ("Take over to reply", "The assistant is paused. Take over to reply", "This contact is blocked").
- The second hand-off banner above the composer was removed; the hand-off line already says it.

### Customer details
- A side panel from 1024px, a full sheet below it, with a sticky header and a named close button.
- Presence in words ("Online now", "Typing", "Last seen 10:24"), Call (`tel:`) and Copy number.
- Order in progress as the chit (`ActiveOrderReceiptCard`), the vertical adapter's context unchanged.

### Copy (sentence case)
Menu and dialog copy moved to sentence case: "Mark as read", "Pin to top", "Archive conversation", "Clear chat history?", "Block contact",
"Delete selected messages?", and so on. Existing tests that looked these strings up were updated to the new words; none of their
behaviour assertions changed.

## Tests

- New `dashboardPart2Inbox.test.tsx` (12 tests): phone list, then conversation, then back; row states only when they matter; one hand-off
  action per state (ai / human / paused) calling the right API, and no hand-off button left in the header; pause still reachable from
  the options menu; labelled composer field and named 44px Send after the scrolling log; spoken author on every bubble and left/right
  sides; `messageAuthor` and `messageDayLabel`; the active order chit and its empty state.
- New `dashboardPart2InboxTokens.test.ts` (12 tests): the template-look guards above for the three inbox files.
- Updated for copy only: `inboxDraftRestorationSafety`, `inboxDuplicateMessageProtection`, `inboxHistoricalSearchIsolation`,
  `inboxMarkAsUnreadState`, `inboxRolePermissions`, `inboxSecureMediaAuth` (string lookups changed to the new words).

Full suite: tsc clean, vitest 133 files / 1,272 tests, build passes.

## Screenshots and metrics

**Taken later, in the Part 1b pass** (`dashboard-part2-screenshots/`, mocked API, see its README). Measured at 390px: 0 controls under 44px on all five screens (list 0/36, assistant chat 0/27, staff chat 0/27, customer details 0/31, empty 0/24); text under 14px 10 to 22 per screen (12px meta: times, states); 3 radii; 2 shadows; no overflow; no page errors.

What the screenshots showed and was fixed in `805c5df`: the customer details repeated the phone number (the presence fallback is "phone · area"), and below the order-in-progress card the restaurant customer context repeated the same order as an old-style block with an uppercase "DELIVERY LOCATION" eyebrow. The presence line now appears only for a real presence state; the restaurant context is restyled and skips the order when the card above shows it.

Originally: none for this part, because the brief says to stop screenshot runs when drive C: has less than 0.15 GB free; it had 0.09 GB (then 0.07 GB).
Playwright and Chrome were therefore not started, and no control-size, text-size, radius or shadow counts were measured. The Part 1
capture script (mocked API on port 5190) can be adapted to the inbox once there is space: it needs mocks for `/conversations`,
`/conversations/:id`, `/conversations/:id/messages`, `/active-order`, `/presence` and `/profile-picture`.

## Known gaps

- Not seen in a browser at all: layout, wrapping and the phone sheet were checked by tests and by reading the markup only.
- The copy button on bubbles is hover/focus only, so on a touch screen it is not reachable (it was the same before). A long-press or
  a per-message menu would fix it.
- The message search input and the chat search reuse `SearchInput` and `.control`, which are shared components outside this part.
- The vertical customer-context adapter (`renderInboxContext`) still renders its own older styles.
- `SecureMedia` image and audio players were only re-tokened, not redesigned.
- Day headings appear only when the server sends `createdAt` for messages.

## What could not be verified

- No screenshots, no real phone, no screen reader pass (roles and names are covered by tests only).
- No real backend, Docker or staging. Tests use mocked API calls.
- Contrast was chosen through the foundation tokens (AA), not measured per element.
