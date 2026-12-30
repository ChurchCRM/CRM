# RFC: Member mobile app

> **BLUF**
> ChurchCRM publishes one mobile app, **Church Member**, for iOS and Android. A member adds their church by scanning a QR code or typing a web address. The app then shows a church-branded Start screen (photo slideshow, logo, **Member Login**, **Learn More**) and tabs for Visit, Calendar, Contact, Give and Members. Signing in opens the Member Portal full-screen, and push notifications come from the church. A church that wants an app in its own name builds the same code with its church preset and publishes it under its own developer account. On the server, the app needs one new public endpoint, a **Mobile App** admin page, a sign-in handoff, a device registry and a notification model. It needs no change to the portal's pages. Two questions are open for maintainers: a push relay run by the project, and the legal identity that would own the store accounts.

**Status:** Accepted as the design direction ([#12915](https://github.com/ChurchCRM/CRM/issues/12915)); no release commitment.  
**Discussion:** [#13037](https://github.com/ChurchCRM/CRM/discussions/13037)  
**Audience:** Workflow feature — community feedback via its Feature Proposal discussion.
**Date:** 2026-12-08
**Owner:** @cwhorton
**Proposal issue:** [#12915](https://github.com/ChurchCRM/CRM/issues/12915) · **Depends on:** [RFC 0005](0005-online-payments.md) (public give page), [member sign-in design](../design/member-sign-in.md) · **Related:** [#9953](https://github.com/ChurchCRM/CRM/issues/9953) (church identity API), [#10660](https://github.com/ChurchCRM/CRM/issues/10660), [RFC 0006](0006-places.md), [RFC 0020](0020-multi-campus.md), [#10550](https://github.com/ChurchCRM/CRM/issues/10550)
**Numbering:** `0024` is provisional. Master has `0022-docker-hardened-php.md`, and open PRs #11873 and #12695 claim 0022 and 0023. A maintainer assigns the final numbers on merge.

## Summary

- **One app for every church.** A church gets a mobile presence without its own developer accounts, signing keys or yearly store updates. The project publishes and maintains **Church Member**.
- **The same code, branded.** A church that wants its own name in the stores builds the same codebase with a config file that presets its church. A branded build hides adding and switching churches.
- **No church directory.** A member adds a church by QR code or web address. The app checks that the address is a ChurchCRM install, or follows a pointer from the church's website to one. Nothing about a church leaves its own server.
- **Public screens come from one public endpoint.** A new **Mobile App** admin page holds the slideshow photos and service times. Contact and social links stay in system settings. One cacheable, unauthenticated endpoint returns all of it.
- **Signed in means the portal.** After sign-in the app shows the Member Portal and nothing else. Signing out in the portal brings back the Start screen.
- **Sign-in runs in the system sheet**, so passkeys and remembered devices work as they do in a browser. The sheet hands a one-time code back to the app.
- **Push from the church.** Church-wide notices (for example, a weather cancellation) reach every device that saved the church. Personal notices (for example, "You're scheduled to serve") come only from the church the member is signed in to. Email still carries every personal notice.
- **Give follows the stores' rules.** On iOS, Give opens RFC 0005's public page in Safari. On Android it stays in the app, with Google Pay.
- **Its own repository.** The app lives in a new repository with its own CI and store releases. Everything the server does for it stays in `ChurchCRM/CRM`, and a versioned schema keeps old apps and old servers working together.

## Questions for the maintainer

1. **Push relay (§3.6).** The generic app can receive push only through credentials held by its publisher. Does the project run a small relay service that church servers send through? Without it, only branded builds get push.
2. **Organizational identity (§4.1).** Apple and Google organization accounts need a legal entity, and Apple's also needs a D-U-N-S number. Which entity publishes Church Member? Who holds the signing keys and the push credentials, and who runs the sign-in return host (`app.churchcrm.io`, §3.5)? That host serves only two association files and never receives a sign-in code.
3. **Existing mobile work.** [#9953](https://github.com/ChurchCRM/CRM/issues/9953) mentions a ChurchCRM mobile app (`ChurchCRM/mobile-app`). Is it a staff client, and should this app share its code or stay separate?
4. **One identity endpoint (§3.2).** #9953 proposes `GET /api/public/system-info` (church name, address, logo, timezone). Should this RFC's endpoint replace it or extend it, so clients have a single public identity call?
5. **Android giving risk (§3.7).** Google Play exempts "tax exempt donations" from Play billing, but Google has asked at least one app for tax-exempt documentation. Many churches never get a determination letter. Is the risk acceptable for v1, given the fallback to Custom Tabs?

## 1. Goals and non-goals

### Goals

- A member can install the app, add their church in under a minute, and see who the church is, when it meets, what's on the calendar and how to reach it, all without signing in.
- A signed-in member uses the Member Portal exactly as the church configured it, with the sign-in methods the church allows, including passkeys.
- A church can send a notice that reaches members' phones, and a member gets personal notices from the church they're signed in to.
- A visitor or member can give from the app through RFC 0005's public page.
- A church that wants its own store listing can ship one without forking the code.
- Nothing about the church or its members passes through a project service except push delivery, and §3.6 keeps message text out of that too.

### Non-goals

- **No staff app.** Staff screens, the people editor and finance stay in the browser.
- **No native copy of the portal.** The portal stays the single interface for signed-in members, and the app shows it.
- **No church directory and no search** on any project site.
- **No in-app donations on iOS** in v1 (§4.3).
- **No offline mode** beyond the cached public profile.
- **No chat or messaging between members.**

## 2. Product decisions

| # | Decision |
|---|---|
| D1 | One codebase. **Church Member** is the default build. A branded build is the same app with a church preset, its own bundle ID, name and icons. It hides adding and switching churches. |
| D2 | A member adds a church by QR code or web address only. There is no directory. |
| D3 | Start screen: a slideshow of church photos as the background, the church logo centered at the top, a **Member Login** button, and a **Learn More** button under it. |
| D4 | Tabs while signed out: **Start**, **Visit** (service times, address, map), **Calendar** (public calendars), **Contact** (contact and social links), **Give** (RFC 0005 public page), **Members** (portal sign-in). **Member Login** on Start and the **Members** tab both open sign-in. The tab reaches it from every screen. |
| D5 | **Learn More** opens the church website inside the app, with the tabs still showing. Links that leave the website's host open in the system browser. |
| D6 | Signed in, the app shows the Member Portal full-screen with no tabs. The portal's own pages cover what a member needs. Signing out in the portal returns to Start and brings the tabs back. |
| D7 | One church is signed in at a time. To use another church, the member signs out in the portal first. |
| D8 | The only way to switch churches is to tap the church logo on Start. A sheet lists the saved churches, **Add church**, and **Remove…** with a confirm step. There are no home-screen quick actions. Branded builds show no sheet. |
| D9 | Sign-in runs in the system sign-in sheet (iOS `ASWebAuthenticationSession`, Android Custom Tabs), never inside the app's WebView (§3.5). |
| D10 | Church-wide notices go to every device that saved the church. Personal notices come only from the church the member is signed in to. Email still carries every personal notice. |
| D11 | Give opens in Safari (`SFSafariViewController`) on iOS. On Android it stays in the app's WebView with the Payment Request API turned on, and falls back to Custom Tabs (§3.7). |
| D12 | The **Mobile App** admin page holds the slideshow photos and service times. Contact and social links stay in system settings, and the endpoint reads both places. |

## 3. Architecture

### 3.1 Pieces

| Piece | Where | Needed for |
|---|---|---|
| Public profile endpoint | core, `/api/public/app/config` | Start, Visit, Calendar, Contact, discovery |
| **Mobile App** admin page | core, `/admin/mobile-app` | profile content, QR code, push setup |
| `/app` landing page | core | QR code target for phones without the app |
| Sign-in handoff | core, portal | Member Login |
| Device registry and notification model | core | push |
| Push relay | project-hosted service (Question 1) | push in the generic build |
| Sign-in return host | project-owned domain serving two association files (Question 2) | sign-in in the generic build |
| Church Member app | new repository (§3.11) | everything on the phone |

The app needs no change to the portal's pages. The portal recognizes the app by a user-agent suffix (`ChurchMemberApp/<version>`) for one thing only: the sign-out redirect (§3.5).

### 3.2 Public profile endpoint

`GET /api/public/app/config`. It needs no authentication, and it returns `404` unless an admin turns on **Publish the mobile app profile** on the Mobile App page.

```json
{
  "schema": 1,
  "church": {
    "name": "Grace Community Church",
    "logoUrl": "https://crm.example.org/…/logo.png",
    "website": "https://www.example.org",
    "timezone": "America/Chicago",
    "locale": "en_US"
  },
  "theme": { "primary": "#1f4e79" },
  "slides": [
    { "url": "https://crm.example.org/…/slide-1.jpg", "alt": "Sunday worship" }
  ],
  "visit": {
    "address": { "line1": "123 Main St", "city": "Springfield", "state": "IL", "zip": "62701", "country": "US" },
    "geo": { "lat": 39.7817, "lng": -89.6501 },
    "services": [
      { "label": "Worship", "day": "sunday", "time": "10:30", "note": "Childcare available" }
    ]
  },
  "contact": {
    "phone": "+1 555 0100",
    "email": "office@example.org",
    "social": { "facebook": "…", "instagram": "…", "x": "…", "youtube": "…" }
  },
  "calendars": [
    { "name": "Church events", "feedUrl": "https://crm.example.org/api/public/calendar/<token>/events" }
  ],
  "features": { "portal": true, "give": true, "push": "relay" },
  "app": { "minVersion": "1.0.0" }
}
```

- **Sources.** `church`, `visit.address` and `contact` come from the existing settings (`sChurchName`, `sChurchAddress`/`City`/`State`/`Zip`/`Country`, `sChurchPhone`, `sChurchEmail`, `sChurchWebSite`, `sChurchLogoURL`, `sChurchFacebook`/`Instagram`/`X`/`YouTube`). `geo` is the church's geocoded address. `slides` and `services` are new (§3.9). `calendars` lists the public calendars the admin ticks on the Mobile App page; their token routes exist today.
- **No version number.** The response leaves out the ChurchCRM version, so it can't be used to fingerprint an install (the trade-off #9953 raises). `app.minVersion` tells an old app to update.
- **Caching.** `ETag` and `Cache-Control: public, max-age=300`. The app keeps the last copy and shows it offline.
- **Privacy.** Every field is something the church already publishes. The admin page shows a preview of the exact JSON.

### 3.3 Finding a church

The member scans a QR code or types an address, such as `example.org` or `https://crm.example.org/churchcrm`.

1. Normalize the input to an HTTPS URL. Plain HTTP is refused (iOS blocks it anyway).
2. Try `<url>/api/public/app/config`. This works when the address is the ChurchCRM install itself, including an install in a subfolder.
3. Otherwise fetch `https://<host>/.well-known/churchcrm.json` (`{"churchcrm": "https://crm.example.org"}`).
4. If that file isn't there, look in the home page's `<head>` for `<link rel="churchcrm" href="https://crm.example.org">`. Squarespace and Wix can't serve files under `/.well-known/`, but both let a site add custom code to `<head>`.
5. Follow at most one pointer, then repeat step 2 on its target.
6. Show **Is this your church?** with the name, logo and ChurchCRM host. Save the church only after the member confirms.

**Verified mark.** When the pointer came from a website and the profile's `church.website` has the same host, the confirm screen shows a verified mark. That stops a stray site from pointing at another church's ChurchCRM.

The Mobile App admin page shows the `.well-known` file and the `<link>` tag ready to copy, with the install's URL filled in.

### 3.4 QR code and `/app` landing page

- The QR code holds a plain HTTPS URL: `https://crm.example.org/app`.
- Scanned in the app, it starts §3.3 at step 2.
- Scanned by a phone's camera without the app, it opens `/app`. That page shows the church name and logo, App Store and Google Play buttons, and **Open in app** (`churchmember://add?url=https://crm.example.org`).
- The generic app can't use universal links or App Links for church domains, because each church would have to host an association file naming the app. Branded builds can, since they have one church.
- The Mobile App page offers the QR code as PNG and SVG, plus a printable poster. The portal home page can show it too, so a signed-in member on a computer can put the app on their phone.

### 3.5 Sign-in handoff

The app's WebView can't use passkeys. On iOS, WebAuthn in a `WKWebView` works only for domains listed in the app's associated-domains entitlement, and the server has to publish a matching `apple-app-site-association` file. A generic app can't list every church. Sign-in therefore runs in the system sign-in sheet, which shares the system browser's passkeys and cookies.

1. The app creates a random `verifier` and its SHA-256 `challenge` (PKCE).
2. The app opens the system sheet at `/portal/app/authorize?challenge=<c>&redirect=<return link>`. The return link is a verified HTTPS link, never a custom scheme:
   - **Generic build:** `https://app.churchcrm.io/signed-in`, on a host the project owns. Its `apple-app-site-association` and `assetlinks.json` files name only Church Member, so the OS gives the link to that app and no other (Question 2 covers who runs the host).
   - **Branded build:** the universal-link host set on the Mobile App page, whose association files name only that church's app.
   - iOS receives the link through `ASWebAuthenticationSession`'s HTTPS callback (iOS 17.4+). Android receives it as a verified App Link from Custom Tabs.
   - **Redirect allowlist.** The server accepts exactly those return links. It refuses any other `redirect`, custom schemes included, before sign-in starts, and never sends a code to it.
3. The portal runs its normal sign-in: email code, password or passkey, with remembered devices and any 2FA.
4. **The member confirms.** Even when the browser's cookies would sign the member in without a prompt, the portal shows a confirm page in the sheet: "Open Grace Community Church in Church Member as Jane Smith?", with Continue and Cancel. No code is issued without that tap.
5. The portal issues a single-use code. The code expires after 60 seconds and is tied to the challenge and the return link. The portal redirects to the return link with the code in the fragment (`#code=<code>`). If the OS doesn't hand the link to the app and a browser opens it instead, the code never reaches the host's server.
6. The app loads `/portal/app/session` in its WebView with a POST of `code` and `verifier`, plus its device registration's `dev_ID` and device secret when it has one. The portal checks the code and verifier, starts a portal session and sets its cookie in the WebView. It links the device only as §3.6 **Linking a device at sign-in** allows. Without a valid device, the member is signed in with no personal push.

**Why another app can't get a session.** Another app could start its own request with its own verifier, so PKCE alone doesn't stop that app; the return link does:
- **Another app using the system sheet.** It can't receive the code: iOS refuses an HTTPS callback for a host that isn't the calling app's associated domain, and Android delivers a verified App Link only to the app it names.
- **Another app using its own web view.** The web view doesn't share the browser's sign-in, so the app gets nothing unless the member types their sign-in into it. That is ordinary phishing, which no redirect rule prevents.
- **Silent sign-in.** The confirm page stops a remembered browser session from issuing a code without the member's tap.
- **Interception in transit.** PKCE still covers a code seen on the way: without the verifier it is useless.

**Session ends.** When the WebView is sent to the portal's sign-in page (the session expired), the app goes back to Start and opens the system sheet again. It never shows the sign-in form inside the WebView.

**Sign-out.** When the request carries the app's user-agent suffix, portal sign-out redirects to `/portal/app/signed-out`. The app intercepts that URL, clears the WebView's cookies for that church and shows Start.

### 3.6 Push notifications

**Two kinds of registration**

| Kind | Created | Removed | Carries |
|---|---|---|---|
| Church-wide | the member saves the church | the member removes the church, or the token is reported invalid | notices to everyone: closures, weather, urgent changes |
| Personal | sign-in completes (§3.5) | sign-out, the session ends, or the server revokes the person's sessions (see **Revocation**) | notices to one person: serving schedules, group messages, giving receipts |

**Data.** A new table `app_device_dev`:

| Column | Notes |
|---|---|
| `dev_ID` | primary key |
| `dev_Token` | push token, unique |
| `dev_Platform` | `ios`, `android` |
| `dev_Transport` | `relay` (generic build) or `direct` (branded build) |
| `dev_Secret` | hash of a per-device secret, used to update or remove the registration |
| `dev_per_ID` | nullable. Set only while that person is signed in on the device. |
| `dev_SessionVersion` | the person's session version (member sign-in design §5) when the link was made |
| `dev_LinkId` | a random ID for the current link, made at link time and stored in the one portal session that made it |
| `dev_LinkActivity` | that session's last activity. Only requests in that session update it. |
| `dev_Created`, `dev_LastSeen` | timestamps |

**Endpoints.**
- `POST /api/public/app/devices` registers a token and returns the device secret. Admission happens in two stages, so a flood can't lock out real devices:
  - **Pending.** A new row is pending until the token proves it is real. The server sends one silent push carrying a nonce, and the app posts the nonce back with its device secret.
    - Pending rows sit in their own pool (1,000 by default) and expire after 15 minutes. They receive nothing but the nonce push.
    - New registrations are rate-limited per IP and across all addresses (60 a minute by default). A full pending pool refuses with `503` and frees itself within 15 minutes.
    - A fake token never confirms, so it never reaches the main table.
  - **Confirmed.** The main table is capped (10,000 rows by default). At the cap, a new confirmation evicts the church-wide row with the oldest `dev_LastSeen`; it is never refused. Rows with a personal link are never evicted.
    - An evicted device learns at its next app open, when the server answers that its registration is unknown, and registers again.
    - Sustained evictions raise an admin alert.
  - **A known token never adds a row, and a repeat `POST` for it changes the row only with the current device secret:**
    - **With the current device secret** (`Authorization: Bearer <secret>`): the server refreshes `dev_LastSeen` and may rotate the secret. The person link and confirmed state stay as they are, with no new nonce round trip.
    - **Without it, or with a wrong one:** refused with `409`, and the row is left unchanged. There is no recovery by push, because in the generic build every push passes through the relay, so a nonce proves nothing against the relay operator.
    - **A device that lost its secret, or whose first registration got `409` because the token was already registered, starts over.** The app keeps the secret where it survives a reinstall: the iOS Keychain, or Android's Block Store. If it is lost anyway, the app asks the push service for a new token (FCM `deleteToken`, then a new one; on iOS, registering again) and registers that as a new device.
      - The old token then becomes invalid. APNs or FCM reports it on the next send, and the old row is deleted.
      - If iOS returns the same token, the device stays refused until the old row is pruned: `dev_LastSeen` moves only with the secret, so that row ages out after 90 days.
    - So knowing a token, as the relay operator does, gets nobody a secret: a registration can't be changed, deleted or read without the secret its device holds.
    - **The nonce on a new registration** shows only that the caller can receive pushes on the token, or relays them. In the generic build the relay could confirm a token it carries that isn't registered yet. A row created that way has no person link and gets only church-wide notices, which are public anyway.
  - A nightly timer job deletes church-wide rows whose `dev_LastSeen` is older than 90 days. The app refreshes `dev_LastSeen` when it opens.
  - **Remaining risk.** Someone who mints real push tokens in bulk can still confirm rows. The global rate limit sets how fast that can evict real devices, and an evicted device recovers on its next open.
- `DELETE /api/public/app/devices/{id}` removes it, authorized by the secret.
- **Linking a device at sign-in.** At step 6 of §3.5 the portal sets `dev_per_ID`, `dev_SessionVersion`, `dev_LinkId` and `dev_LinkActivity`, and stores `dev_ID` and `dev_LinkId` in the portal session. It does so only when all of these hold:
  - **Selector:** the row is chosen by the `dev_ID` the app sends, never by push token.
  - **Proof:** the app presents that row's device secret, and the row is confirmed.
  - **Why the relay can't produce the proof:** the church server returns a device secret over HTTPS, only to the caller that created the row. A row the app created carries a secret the relay has never seen. A row the relay created carries a secret the app doesn't have.
  - **A row the relay registered** (or anyone else did first) answers the app's own first registration with `409`, just as for a lost secret. The app never receives that row's secret, so it can't link it. It gets a new push token and registers that instead, as §3.6 describes for a lost secret. The planted row is never linked to a person, so it only ever gets church-wide notices.
- **One session owns the link.** `PortalSessionMiddleware` updates `dev_LinkActivity` only when the session's `dev_LinkId` equals the device row's. Sign-out clears the link only under the same condition.
  - A new sign-in on the device replaces `dev_LinkId`. An older session that still holds the device's ID no longer updates the activity and can't clear the new link.
  - The new link's idle time is counted from its own session alone.
  - Signing out of the owning session clears all four columns.
- `GET /api/public/app/notifications/{id}` returns a notification's title and text to the device it was sent to (see **Fetching the text**).

**Revocation.** The portal notices a revoked session only on the member's next request (member sign-in design §5), and the app may send none for days. Two rules keep personal pushes and their text from outliving a session:
- **Cleared when revoked.** Disable sign-in, Sign out everywhere, and removing the person's remembered devices clear `dev_per_ID` on all of that person's devices in the same transaction. Turning member sign-in off clears every personal link.
- **Checked before each send and each fetch.** One check decides whether a personal link is live. It reloads the person and their sign-in row and applies what `PortalSessionMiddleware` applies on a request:
  - the blocks and member rule in §4 of the member sign-in design, which cover a deactivated family;
  - a session version equal to `dev_SessionVersion`;
  - a `dev_LinkActivity` within the current `iPortalIdleMinutes`, read at check time, so the session's idle time hasn't run out. Lowering the setting takes effect on existing links at once, as it does for portal sessions.

  The sender runs this check before each personal push, and the server runs it again when the device fetches the text (**Fetching the text**). If it fails at either point, the server clears the link and sends no push or no text. The email still goes. A member who leaves the app unused past the portal's idle limit gets personal notices by email only until they sign in again.

**Sending.**
- An **Announcements** section on the Mobile App page sends church-wide notices. Who may send is decided in Question 3 of §7.
- Personal notices are new templates on the existing notification points: volunteer scheduling, group email and giving receipts. They go out alongside the email, never instead of it. A member can turn each kind off in the portal.

**Transport**
- **Branded build:** the church server sends straight to APNs and FCM, with credentials the admin uploads on the Mobile App page.
- **Generic build:** the church server sends through the project's relay (Question 1). The relay holds the APNs key and the FCM service account. Each ChurchCRM install registers with it and gets an install key. The relay delivers only to tokens registered under that key, and it rate-limits per install.
- **Content-free relay (proposed).** The church server sends the relay only a notification ID and its church URL. On iOS, a Notification Service Extension fetches the title and text from the church server before showing it. Android does the same in a data-message handler. The relay never sees message text or who it's for.

**Fetching the text.** Only the device a notification was sent to can read it.
- The device secret from `POST /api/public/app/devices` is the credential. The device creates its registration directly with the church server, so the relay never sees the secret. The app keeps it in the iOS Keychain, in an access group shared with the Notification Service Extension, or in Android's encrypted storage.
- The fetch sends `Authorization: Bearer <device secret>`. The server hashes it and serves the text only when it matches `dev_Secret` of the device the notification was addressed to.
- For a personal notice, the server also requires that device's `dev_per_ID` to still name the recipient, and the link to pass the live-link check in **Revocation** at fetch time. A notice sent before the member lost portal access returns nothing after.
- Notification IDs are random, not sequential. A wrong or missing secret, an unknown ID and a notice for another device all get the same `404`. A notification ID with the church URL, which is all the relay holds, reads nothing.

### 3.7 Give

- Give needs RFC 0005's public page. The tab is hidden until `features.give` is true.
- **iOS.** Give opens in `SFSafariViewController`. Apple's rules let apps collect for charities only outside the app (Safari or SMS), unless every organization receiving the money is an Apple-approved nonprofit and the app supports Apple Pay (§4.3). Apple Pay on the web works inside the Safari view once RFC 0005's processor has registered the church's domain.
- **Android.** Give stays in the WebView. Google Pay works there when:
  - the device has WebView 137 or later and Google Play services 25.18.30 or later
  - the app uses `androidx.webkit` 1.14.0 or later and calls `WebSettingsCompat.setPaymentRequestEnabled(settings, true)`
  - the manifest declares the `org.chromium.intent.action.PAY`, `IS_READY_TO_PAY` and `UPDATE_PAYMENT_DETAILS` intents under `<queries>`
- **Still to test.** RFC 0005's processor's own Google Pay button must be tested in WebView.
- **Fallback.** If Play review objects, or Google Pay doesn't work, Give opens in Custom Tabs, as on iOS.
- RFC 0005 forbids framing its public page (`X-Frame-Options: SAMEORIGIN`). A WebView isn't a frame, so nothing changes there.

### 3.8 Navigation and WebView rules

- The WebView loads only two origins: the church's ChurchCRM, and the church website's origin for **Learn More**. Every other link opens in the system browser.
- There's no JavaScript bridge. The app reacts only to URLs it intercepts: `/portal/app/signed-out`, the portal sign-in page, the sign-in return link (§3.5), and `churchmember://add` (§3.4). The custom scheme only adds a church and never carries a secret.
- Each saved church keeps its cookies under its own host. Removing a church clears its cookies, its cached profile and its device registration.

### 3.9 Data and settings

- **Slides.** Images are stored under the uploads folder, with a small table `app_slide_sld` (id, file, alt text, order). The Mobile App page caps them at 8, resizes them to 1600 px on the long side and asks for alt text.
- **Service times.** A table `app_service_svc` (id, label, day, time, note, order).
  - Once [RFC 0006](0006-places.md) ships, a service can name a place.
  - Under [RFC 0020](0020-multi-campus.md), a service would name a campus, and Visit would group services by campus.
- **Settings** (category-less `ConfigItem`s on `/admin/mobile-app`):
  - profile on or off
  - theme color
  - ticked public calendars
  - store links for a branded build
  - push transport
- **Push credentials for a branded build** (the APNs key and the FCM service account) are never stored in the database. Plugin passwords sit in `config_cfg` as plaintext, so a database dump would expose them.
  - They go in `Include/Config.php` or environment variables, next to the database password.
  - The Mobile App page shows only whether they're set, with a test-send button.
  - They can move to a protected store once the per-install key-safety RFC set aside in RFC 0008 decides where an encryption key lives, outside the database that holds the ciphertext.

### 3.10 The Mobile App admin page

Admin only. Sections:

1. **Profile:** on or off, live JSON preview, theme color.
2. **Slideshow:** upload, order, alt text.
3. **Service times.**
4. **Calendars:** tick which public calendars appear.
5. **Share:** QR code (PNG/SVG), poster, the `/app` link, the `.well-known` file and the `<link>` tag.
6. **Announcements:** send a church-wide notice, with a history list.
7. **Own app (optional):** download the branded build kit (config file and icon set), push credentials, store links.

### 3.11 Where the code lives

The iOS and Android app gets its own repository (working name `ChurchCRM/member-app`; see §7). The server side stays in `ChurchCRM/CRM`.

| In `ChurchCRM/CRM` | In the app repository |
|---|---|
| Public profile endpoint and its JSON schema (in the OpenAPI docs) | iOS and Android app (one codebase) |
| Mobile App admin page, `/app` landing page | Store listings, screenshots, privacy labels |
| Sign-in handoff (`/portal/app/*`) | Branded build kit: config file, icon set, CI workflow |
| Device registry, notification model, push sending | App CI: macOS runners, signing, store upload |
| Relay client (the server's half of §3.6) | Tests against the schema and a CRM Docker stack |

The push relay (§3.6) is a third piece. If the project runs it, it gets a small repository of its own.

**Why separate.**
- **Different release cycles.** CRM ships a zip that churches install on their servers. The app ships through store review on its own schedule.
  - Old app versions stay on phones for years, and churches stay on old servers for years, so the two must work across versions anyway.
  - The endpoint's `schema` number and `app.minVersion` handle that.
  - One repository would let a server change and an app change share a commit, but they still couldn't reach users together.
- **Different toolchains and secrets.**
  - The app needs macOS runners, Xcode, Gradle, and signing keys and push credentials as CI secrets.
  - Keeping store signing secrets out of the main repository limits which workflows and contributors can reach them.
- **Release packaging.** CRM's release zip and build scripts stay free of a mobile project.
- **Branded builds.** A church builds its own app from the app repository and its config file, without cloning ChurchCRM.
- **Precedent.** The documentation site already has its own repository. #9953 refers to a separate `ChurchCRM/mobile-app` repository for earlier mobile work.

**The contract between them.**
- CRM owns the JSON schema of `/api/public/app/config` and the `/portal/app/*` flow.
- A schema change that would break apps raises `schema`. The server keeps serving the old shape until `app.minVersion` has moved past it.
- The app repository's CI runs against the schema and against a CRM Docker stack at the oldest and newest supported releases.

## 4. Store and platform constraints

### 4.1 Accounts

- **Generic build.** The project publishes it, which needs an Apple Developer organization account and a Google Play organization account (Question 2).
- **Branded build.** Each church publishes under its own accounts. Apple charges $99 a year and offers a fee waiver to nonprofits; an organization account needs a D-U-N-S number. Google Play charges a one-time fee and verifies organizations. Google Play also requires every app to raise its target API level each year, or the app is hidden from new devices, so a branded app needs a rebuild every year.
- **Effort.** The build kit should make a branded build one CI run from a config file. It should not assume the church has a Mac with Xcode.

### 4.2 App review

- An app that only wraps a website is at risk under Apple's minimum-functionality rule (4.2). The native Start, Visit, Calendar and Contact screens, QR scanning and push are what make this an app. They should be bundled in the app, not loaded from the server.
- Many branded copies of one codebase can also run into Apple's spam rule (4.3). Each church submitting under its own account with its own content is the usual answer. This needs confirming with App Review before the build kit ships.

### 4.3 Donations

- **Apple.** Under guideline 3.2.2, apps raising money for charities "may only collect funds outside of the app, such as via Safari or SMS". Approved nonprofits may fundraise inside apps with Apple Pay. A platform serving many nonprofits must make sure every listed nonprofit has gone through Apple's approval. Hence D11: Safari on iOS.
- **Google.** The Play Payments policy says Play billing "must not be used" where payments include "tax exempt donations". That also covers payment pages in a WebView. The policy page doesn't define the term or ask for proof. A Play enforcement notice quoted on a developer forum did ask for tax-exempt documentation through an Advance Notice Form (Question 5).

## 5. Security and privacy

- **No project directory, no telemetry.** The app sends nothing to the project except push tokens through the relay. It has no analytics SDK, and its store privacy labels say so.
- **Trusting an address.** The confirm screen shows the ChurchCRM host. The verified mark needs the church's website and its ChurchCRM to point at each other. There's no JavaScript bridge to abuse.
- **Sign-in.** Codes are PKCE-bound, single-use and expire after 60 seconds. They go only to a verified HTTPS return link that the OS hands to the real app, and only after the member confirms (§3.5). Passwords and passkeys are never typed into the app's WebView.
- **Device registry.**
  - Registrations need a per-device secret to change. A repeat registration without it is refused and changes nothing; a device that lost its secret registers again with a new push token (§3.6).
  - A registration counts only after a push round trip proves its token. Registering is rate-limited per IP and globally. A full table evicts the oldest church-wide row rather than refusing a device (§3.6).
  - A person link exists only while that person is signed in, and lapses with the portal session's idle time. Revoking the person's sessions clears it, and every personal send and text fetch rechecks it (§3.6).
  - Notification text is served only to the device it was sent to, authorized by that device's secret (§3.6).
  - Invalid tokens reported by APNs or FCM are deleted.
- **Relay.** It carries no message text (§3.6). An install key can only reach its own tokens. Rate limits cap the damage of a stolen install key.
- **Public endpoint.** It is off by default and has no version number. It returns only what the admin previewed.

## 6. Proposed breakdown

Each phase is useful without the next.

| Phase | Scope | Depends on |
|---|---|---|
| P1 | Public profile endpoint, Mobile App admin page (profile, slideshow, service times, calendars, share), `/app` landing page, QR code and poster | — |
| P2 | Sign-in handoff (`/portal/app/authorize`, `/portal/app/session`, `/portal/app/signed-out`) | member sign-in |
| P3 | Church Member app: discovery, Start and the tabs, church switcher, portal view, sign-in sheet | P1, P2 |
| P4 | Device registry, notification model, Announcements, personal notice templates, member preferences in the portal | P3 |
| P5 | Push relay and content-free delivery | P4, Questions 1–2 |
| P6 | Give tab (iOS Safari view, Android WebView with Google Pay) | RFC 0005 public page |
| P7 | Branded build kit and direct push | P3–P5 |

## 7. Open questions

1. **Push relay:** is the project willing to run it, and where is it hosted? (Question 1)
2. **Publishing identity and account ownership.** (Question 2)
3. **Who may send announcements?** Admin only, or a new permission?
4. **Minimum OS versions.** iOS and Android floors, so the Android Google Pay requirements hold on most devices.
5. **App name.** Is "Church Member" clear and free to use in both stores?
6. **Localization.** Do the app's strings go through the same translation pipeline as core?
7. **Endpoint and #9953.** Merge into one identity endpoint? (Question 4)
8. **Android giving documentation.** (Question 5)
9. **Repository name.** `ChurchCRM/mobile-app` may already belong to the mobile work in #9953. Is `ChurchCRM/member-app` acceptable, and does the relay get its own repository? (§3.11)

## 8. Alternatives considered

- **Branded apps only.** Rejected as the default. Developer accounts, signing, push credentials and yearly target-API updates are too much for most church volunteers. Kept as an option (P7).
- **Searchable church directory.** Rejected. Today ChurchCRM's telemetry sends only a church's country. A directory would collect church names and URLs and need a project-run service. A QR code or web address needs neither.
- **Home-screen quick actions for switching churches.** Rejected. Few people find long-press menus, and a misplaced tap could clear saved churches. Switching happens only on Start (D8).
- **Signed-in tabs or an "About our church" page in the portal.** Rejected. Signed-in members already know the church's details (D6).
- **Staying signed in to several churches.** Rejected. Signing in to one church at a time keeps personal push and sessions simple (D7, D10).
- **A PWA with Web Push instead of an app.** It needs no store account and no relay, and Web Push works on iOS 16.4+ for home-screen web apps. Kept as a possible complement rather than a replacement: it has no QR onboarding, no app store presence, and installing to the home screen on iOS is hard for members to find.

## Sources

- [Google Play Payments policy](https://support.google.com/googleplay/android-developer/answer/9858738?hl=en)
- [Google Developers Blog: Adding support for Google Pay within Android WebView](https://developers.googleblog.com/en/adding-support-for-google-pay-within-android-webview/)
- [Chrome for Developers: Payments in WebViews](https://developer.chrome.com/docs/android/payments-in-webviews)
- [Google Pay API: Using Android WebView](https://developers.google.com/pay/api/android/guides/recipes/using-android-webview)
- [AnkiDroid forum thread quoting a Play policy notice on donations](https://groups.google.com/g/anki-android/c/eP4nJMMuzvc/m/_c319Z_wBwAJ)
- [Apple App Review Guidelines](https://developer.apple.com/app-store/review/guidelines/)
- [Apple Developer Forums: donations in the App Review Guidelines](https://developer.apple.com/forums/thread/75940)
- [Apple Developer Forums: accepting donations for multiple nonprofits](https://developer.apple.com/forums/thread/688607)
- [Apple Developer Forums: Guideline 3.2.2 and SFSafariViewController](https://developer.apple.com/forums/thread/799549)
- [Apple: Supporting passkeys](https://developer.apple.com/documentation/authenticationservices/supporting-passkeys)
- [Apple Developer Forums: WebAuthn in web views and Safari View Controller](https://developer.apple.com/forums/thread/714785)

## Linked issues

- [#9953](https://github.com/ChurchCRM/CRM/issues/9953) — API: expose church identity and current-user identity
- [#10660](https://github.com/ChurchCRM/CRM/issues/10660) — Member sign-in epic
- [#10550](https://github.com/ChurchCRM/CRM/issues/10550) — RFC portfolio
