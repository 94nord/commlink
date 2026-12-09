# Mobile app — implementation plan

Executable, ordered phases for `app/`. Each phase is independently shippable
and ends with a verification step. Work a phase to completion before starting
the next; tick the checkboxes as items land.

Covers the login surface, the profile screen, and the inbox. Supersedes the
"Auth / session — already solid, no open question here" line in
`docs/mobile-inbox-brainstorm.md`, and answers that doc's first open question
("read-only, or read+reply?") with **read first, reply next** — as two phases
rather than one release.

## Binding decisions

1. **Full-screen queue, stack push to conversation.** The list owns the whole
   screen; tapping a row pushes the conversation in from the right, and the
   back gesture returns. The web's two-pane master-detail
   (`web/src/pages/inbox/index.tsx`, `hidden md:flex`) is **not** ported at
   any width — a phone is never wide enough for it to earn its complexity.
2. **Face ID is an explicit gate in `AuthContext`**, not Keychain-level
   `requireAuthentication`. The latter throws when no biometrics are
   enrolled, breaks the Simulator E2E path, and silently invalidates the
   stored token when a face is re-enrolled.
3. **Face ID is opt-in from profile, never an interstitial.**
   `.maestro/login-success.yaml` asserts `'Signed in'` immediately after
   submit; a post-login prompt would break it. Default off keeps every
   existing flow passing untouched.
4. **A failed or cancelled Face ID does not clear the token.** It drops to
   the password form. Biometrics are a convenience over the session, not the
   session itself.
5. **A bottom tab bar carries everything that is not the queue** —
   profile, sign out, and whatever "more" grows into. `BottomTabInset`
   already exists in `src/constants/theme.ts`, so the shell anticipated
   this. The conversation screen pushes *over* the tabs and hides them
   (decision 1), so the ~50pt is spent on the queue, never on the screen
   where space is scarcest.
6. **Reply-only.** No cold compose, no customer-linking, no notes, no upload
   links in this plan — all exist on web and all are deferrable.
7. **Every user can answer every conversation.** Everyone in a corporation
   is an admin and no roles exist (`CLAUDE.md`, D2), so there is no
   field-staff/office split to model and no reply restriction to enforce.
   The brainstorm's role split describes a future, not the current schema.
8. **Polling before sockets.** iOS kills sockets on background, so freshness
   is TanStack Query's `refetchInterval` plus a refetch on `AppState`
   foreground. Reverb is dev-only per `CLAUDE.md`; the web's Echo listener is
   not ported yet.
9. **The E2E contract is frozen.** These must survive every phase:
   - testIDs — `login-email`, `login-password`, `login-submit`,
     `logout-button`
   - copy — `Log in`, `Signed in`,
     `These credentials do not match our records.`
10. **iOS only.** No Android project exists; biometrics degrade to
   "unavailable" rather than assuming Face ID.

## The screen-space budget

Why the inbox phases look different from the web rather than being a port.
Ported literally to a ~850pt phone screen (~95pt lost to notch and home
indicator), the web conversation pane stacks:

| Element | Web source | Cost |
|---|---|---|
| Header — back, name, customer badge, archive | `conversation.tsx:440` | ~56pt |
| Address selector row | `conversation.tsx:505` | ~48pt |
| Thread selector | `conversation.tsx:543` | ~48pt |
| Composer — rich text, toolbar, optional subject | `composer.tsx` | ~120pt |
| Keyboard | — | ~336pt |

That leaves ~150–200pt for messages while typing: about two bubbles. Every
inbox decision below is bought against this budget.

## Phase 1 — login: keyboard and layout

No new dependencies. Hot-reloadable.

The jank has one root cause: `KeyboardAvoidingView` with `behavior="padding"`
sits inside a `SafeAreaView` set to `justifyContent: 'center'`, and the KAV
has no `flex: 1` (`src/app/login.tsx:51`, `:123`). Padding-based avoidance on
a centred, non-flexed child jumps and squashes. Centring must come from the
scroll container.

- [ ] Restructure to `SafeAreaView(flex:1)` → `KeyboardAvoidingView(flex:1)`
      → `ScrollView` with `contentContainerStyle={{ flexGrow: 1,
      justifyContent: 'center' }}`.
- [ ] `keyboardShouldPersistTaps="handled"` — tap outside dismisses without
      eating the button press.
- [ ] `keyboardDismissMode="interactive"` for drag-to-dismiss.
- [ ] Email field: `returnKeyType="next"`, `blurOnSubmit={false}`,
      `onSubmitEditing` focusing the password via a ref. Today only the
      password submits (`:86`); the email field is a dead end.
- [ ] Password field: `returnKeyType="go"`.
- [ ] Add `textContentType="username"` / `"password"` — iOS Keychain autofill
      keys off this, not the RN-generic `autoComplete` already present.
- [ ] Move `setPassword('')` out of `finally` (`:44`) so a network blip does
      not force a full retype.

**Verify:** `npx tsc --noEmit`, `npm run lint`; on device — no jump on
keyboard open, tap-outside and drag both dismiss, and email → password →
submit works from the keyboard alone.

## Phase 2 — login: visual polish

Still no new dependencies.

`Colors` (`src/constants/theme.ts`) has no accent at all — five neutrals per
mode. That is why the primary button reads as inert: it is painted
`backgroundSelected`, a light grey. The app already has a brand blue
(`#208AEF`, the splash background) that nothing references.

- [ ] Add `tint`, `onTint`, `danger` to both `Colors.light` and
      `Colors.dark`. `#208AEF` is the light `tint`; dark needs a lifted
      variant so it does not vibrate against black.
- [ ] Repaint the submit button with `tint`/`onTint`, add a pressed state,
      and replace the `'Logging in…'` label swap with an `ActivityIndicator`
      beside a stable label — the label changing width mid-press is its own
      small jank.
- [ ] Move the hardcoded `#dc2626` (`:139`) onto `theme.danger`.
- [ ] Replace the `ThemedView` field wrappers with plain `View`; they paint a
      redundant background over an identical parent.
- [ ] Product name above the "Log in" title, and cap content width for iPad.

**Verify:** `npx tsc --noEmit`, `npm run lint`, then look at it on device in
both light and dark mode.

## Phase 3 — Face ID

**Requires a native rebuild.** `expo-local-authentication` is not installed,
so this is `expo install` → pod install → `npx expo run:ios --device`.

- [ ] `npx expo install expo-local-authentication`.
- [ ] Add the plugin to `app.json` with an explicit `faceIDPermission`.
      `NSFaceIDUsageDescription` currently exists only in the generated
      `ios/Info.plist`, which is gitignored — without the plugin entry the
      next prebuild drops it.
- [ ] New `src/auth/biometrics.ts`: `isAvailable()` (hardware present *and*
      enrolled), `authenticate()`, and the opt-in flag through the existing
      SecureStore helper under its own key.
- [ ] `AuthContext` boot: if a token exists **and** the flag is on **and**
      biometrics are available, prompt before `refresh()`. On failure or
      cancel, leave the token, leave `user` null, let login offer a retry.
- [ ] Login screen: an "Unlock with Face ID" affordance, shown only when a
      token exists and the flag is on.

**Verify:** `npx tsc --noEmit`, `npm run lint`, rebuild; on device — enable,
force-quit, relaunch, confirm the prompt, and confirm cancelling lands on the
password form with the account still recoverable. Re-run `make app-test`:
the three existing flows never enable the flag, so the gate stays dormant.

## Phase 4 — profile

Small — `src/app/(app)/index.tsx` already renders name, email, admin flag and
logout. This gives it a real layout and a home.

- [ ] Introduce the tab navigator (decision 5): `Inbox` and `Profile`.
      Until phase 5 lands, the queue tab can hold the placeholder.
- [ ] Move the placeholder home screen to `src/app/(app)/profile.tsx`,
      keeping the `logout-button` testID and the `'Signed in'` string that
      `.maestro/logout.yaml` and `login-success.yaml` assert. Both flows tap
      through to it, so the tab must be reachable without a login change.
- [ ] Add the Face ID opt-in row, hidden entirely when `isAvailable()` is
      false so Simulator and non-enrolled devices never see a dead toggle.
- [ ] Group into sections — account, security, sign out — rather than one
      flat card, so "more" has somewhere to grow without a redesign.

**Verify:** `npx tsc --noEmit`, `npm run lint`, `make app-test` (all three
flows must still pass), and the toggle survives a relaunch.

## Phase 5 — inbox: the queue

`/inbox` becomes the landing screen, mirroring web. Read-only: no swipe
actions yet, no compose.

- [ ] `GET /api/conversations` via TanStack Query, keyed by tab exactly as
      web does (`['conversations', tab]`), with `refetchInterval`.
- [ ] Refetch on `AppState` change to `active` — a phone that has been in a
      pocket is staler than a browser tab ever gets.
- [ ] Segmented control for `awaiting` / `open` / `archived`, defaulting to
      `awaiting` — the same default and the same reasoning as web.
- [ ] Collapsing large-title header; search revealed on pull-down rather than
      pinned. Web pins both tabs and search (`index.tsx:145–166`, ~100pt);
      on a phone that is permanent rent.
- [ ] Row design ported as-is — name + timestamp, preview + unread badge,
      amber waiting-age replacing the timestamp in the `awaiting` tab. Add an
      initials avatar for scanability; change nothing else.
- [ ] Skeleton rows shaped like real ones, as `ConversationListSkeleton`
      already does on web, so the list does not jump.
- [ ] Per-tab empty states — an empty "awaiting" is a good outcome, an empty
      archive is nothing at all.
- [ ] Queue sits in the `Inbox` tab; `Profile` is its sibling (decision 5).

**Verify:** `npx tsc --noEmit`, `npm run lint`; on device against the dev
stack — send an inbound SMS via `_dev/inbound-sms` and confirm the row
appears within one poll.

## Phase 6 — inbox: the conversation

Pushed onto the stack from a row tap (decision 1). This is where the
screen-space budget is spent.

- [ ] Native stack push with the default slide transition and back gesture.
      Hide the tab bar on push — this screen gets the full height.
- [ ] **One scope line, not three bars.** Address and thread selectors answer
      the same question — which slice of this person's history am I looking
      at. Collapse both into a tappable subtitle under the name
      (`SMS · +45 12 34 56 78`) opening a bottom sheet that lists addresses
      with their threads. Recovers ~96pt permanently, and the sheet gives
      each option more room than a 320px rail did.
- [ ] Message list inverted, paging backwards on scroll — replaces web's
      explicit "load earlier" button (`conversation.tsx:576`).
- [ ] Bubbles carry the channel icon and timestamp as web does; attachments
      render inline.
- [ ] Archive moves into a `⋯` menu in the nav bar, out of the header
      (`conversation.tsx:484`).
- [ ] `GET /conversations/{id}` marks read as a deliberate side effect
      (`CLAUDE.md`) — make sure a background refetch does not silently clear
      a badge the user never saw.

**Verify:** `npx tsc --noEmit`, `npm run lint`; on device — open a
conversation with two addresses and confirm the scope sheet switches between
them and that unread state clears correctly.

## Phase 7 — inbox: reply

- [ ] Composer starts as one line and grows. No permanent toolbar.
- [ ] **Controls live in an `InputAccessoryView`** — attach, send, and
      (email only) formatting ride on the keyboard, costing zero layout when
      it is closed. The web has nowhere to put such a thing; this is the one
      place mobile can beat it outright.
- [ ] Channel target as a chip showing where the reply goes, tapped to
      change — not the row of buttons web uses
      (`conversation.tsx:322`).
- [ ] Subject field appears only when composing email on a new thread.
- [ ] Optimistic append with a failed-send retry affordance — a phone on a
      job site has patchy signal in a way a desk browser does not.
- [ ] Swipe-to-archive on queue rows, now that the queue is not read-only.

**Verify:** `npx tsc --noEmit`, `npm run lint`; on device — reply over SMS
and confirm it lands in the web inbox, then reply from web and confirm it
arrives on the phone within one poll.

## Deferred

- Push notifications — blocked on the watchers/notifications product
  decision (`docs/mobile-inbox-brainstorm.md`).
- Cold compose, customer-linking, notes, upload links — all built on web.
- Reverb on mobile; polling first, per decision 8.
- A Maestro flow for the biometric path — Maestro cannot satisfy a Face ID
  prompt on the Simulator, so this needs a test-only bypass or manual
  coverage.
- Android biometrics and an Android project.
- Any per-user reply restriction. Not deferred so much as absent: every
  user is an admin (decision 7), and the role split in the brainstorm has no
  schema behind it.
