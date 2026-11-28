# Part 2 screenshots (Inbox)

Captured in the Part 1b pass with Playwright (system Chrome) against mocked API responses, fixture restaurant "Burger Barn". No backend, Docker or staging was used.

- `inbox-list-*`: the chat list (five chats: unread, staff replying, needs a person).
- `conversation-assistant-*`: a chat the assistant is answering, with Take over.
- `conversation-staff-*`: a chat staff took over, with Hand back to assistant.
- `customer-details-*`: the customer details sheet (phone) / side panel (desktop) with the order in progress.
- `inbox-empty-*`: no chats.
- Suffix is the viewport width: 390 (phone) and 1440 (desktop). `metrics.json` has the measured counts per screen.

Mock data follows the real API: `lastMessageTime` is a relative string ("6 minutes ago", `diffForHumans()` on the server) and a message `timestamp` is `h:i A`.

Re-taken in the Part 3 pass for the inbox follow-ups: `inbox-list-1440` (filter chips wrap) and `conversation-staff-390` (the full name fits; search and select are in the options menu).

The PNGs and `metrics.json` are kept out of git on purpose. Only this README is meant to be tracked.
