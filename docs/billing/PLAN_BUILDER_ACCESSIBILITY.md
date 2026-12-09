# Plan Builder keyboard accessibility pass

Method: real key presses (Tab, Shift+Tab, Space, Enter, Escape) in Chrome against the real Laravel backend (disposable SQLite, locally
seeded SuperAdmin). Repeatable: `frontend/e2e/plan-builder/plan-builder-a11y.spec.ts`; results in
`docs/billing/phase3-screenshots/plan-builder-a11y-results.json`. Unit coverage: `frontend/src/__tests__/planBuilderReasonsAndA11y.test.tsx`.
This is a keyboard and semantics pass, not a screen-reader session (no NVDA/VoiceOver run) and not a contrast audit.

## Checked and result

| Check | Result |
|---|---|
| Tab order: header action, status filters, then each row's actions, in visual order; no positive tabindex | pass |
| Visible focus ring on every button, link, input and switch reached by Tab | pass |
| Dialogs and the editor sheet: role=dialog with an accessible name (and description for the publish dialog) | pass |
| Focus trap: 90 Tab/Shift+Tab presses in the editor, 20 in the publish dialog never left the dialog | pass |
| Initial focus: publish/archive/restore dialogs land in the required reason field | pass |
| Escape closes every dialog and the editor | pass |
| Focus restore on close (New plan, Publish, History, Presentation, editor to publish hand-off) | **failed, fixed** (below) |
| Switches toggle with Space and with Enter; disabled switches skipped by Tab, reason bound with aria-describedby | pass |
| Dependency auto-enable is announced (role=status live region) | pass |
| Every editor control has a short accessible name from a real `<label>` | pass after fix |
| Errors: `aria-invalid`, `aria-describedby` to a `role=alert` message; focus moves to the first invalid field | pass after fix |
| No keyboard trap on the page (120 Tab presses visit 31 distinct controls) | pass |

## Material issues found and fixed

1. **Focus was lost when a dialog closed** (observed in the browser: after Escape the New plan button was not focused). The dialogs are opened by state, not by a Radix
   `Trigger`, and Radix cancels the browser's own focus return and focuses its Trigger, which does not exist. Fix: `useRestoreFocus` remembers the opener and returns focus to
   it (or to New plan when the opener is gone, e.g. a row archived out of a filtered list). Editor to publish keeps the original opener.
2. **Field labels contained their hint and error text** (found by reading the markup): the accessible name of "Slug" included the help and error sentences, and errors were not
   tied to the input. Fix: a `Field` wrapper with a label that holds only its text, hints and errors as separate elements wired by `aria-describedby`, `aria-invalid` on errors.
3. **Failed save left focus where it was.** Now focus moves to the first invalid field.
4. **Repeated row buttons ("Edit draft", "Publish...") did not say which plan** they act on. Each is now described by the plan name (`aria-describedby`), and the group is labelled by it.
5. **Feature reasons were not bound to the switch** and disabled switches gave no reason. Reasons are text next to the switch and part of its description.

## Known, not changed

- New plan is disabled until the catalog has loaded (a few hundred ms); keyboard users who Tab very early skip it. It is announced as disabled, not hidden.
- Colour contrast and screen-reader announcements were not measured here.
