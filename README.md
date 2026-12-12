# PaymentHood — VirtueMart Payment Plugin

A VirtueMart payment plugin that integrates **PaymentHood** checkout with
**VirtueMart on Joomla 4 / 5**. Shoppers can pay with any provider you connect in your
PaymentHood console, and you switch providers without changing your store.

| Item | Value |
| --- | --- |
| Joomla | 4.x / 5.x |
| VirtueMart | 4.x |
| PHP | 8.0+ |
| Plugin | `plg_vmpayment_paymenthood` (group `vmpayment`) |
| Namespace | `PaymentHood\Plugin\Payment\Paymenthood` |
| Version | 2.3.0 |
| License | GNU General Public License v3 or later |

## Features

- Built on PaymentHood's [merchant API version 1](https://www.paymenthood.com/developer/v1/).
- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider checkout — offer every provider you connect, in one place.
- One-click connect to a PaymentHood project — no manual API keys.
- Sandbox + Live credentials stored side by side; switch with one toggle.
- Payment events, server to server, checked by their `Bearer` token and their Standard Webhooks signature.
- A return page that acts on an order only for its buyer.
- Authoritative order-status sync: the shop's payment events, and a re-check on the buyer's return.
- Per-method mapping of VirtueMart order states (pending / success / failed / refunded / cancelled).
- Accepted-currency restriction per payment method.
- Automatic update server for in-place upgrades.
- Supported-providers grid and the log file's location in the plugin settings.

## Installation

1. Install the plugin zip via **System → Install → Extensions** in Joomla.
2. Enable it at **System → Plugins → "VM Payment - PaymentHood"** (group `vmpayment`).
3. In **System → Plugins → VM Payment - PaymentHood**, click **Connect to PaymentHood**, sign in to the PaymentHood console and choose the project this shop belongs to — the sandbox and live keys (and the events' secrets) are stored, and PaymentHood is told where to send the shop's payment events. See [Connecting the shop](#connecting-the-shop).
4. In **VirtueMart → Shop → Payment Methods**, create a payment method that uses PaymentHood and, optionally, map order states and the accepted currency.

📖 Full step-by-step guide:
<https://www.paymenthood.com/integrations/virtuemart/>

## Connecting the shop

A PaymentHood **project** is one live app and one sandbox app. A shop is connected to exactly
one project: the one you choose on the PaymentHood console.

1. In **System → Plugins → VM Payment - PaymentHood**, click **Connect to PaymentHood**.
2. On the PaymentHood console, sign in, check that the shop's address is yours, choose one of
   your projects (or create your first one) and confirm.
3. The browser returns to the plugin settings, which now show **Connected to project** and the
   project's name, with the project ID, the live app ID and the sandbox app ID, and a card for
   each app with its state, as the app's own key finds it: inactive while the project is unpaid
   or closed, key refused, state unavailable while PaymentHood cannot be reached, else ready once
   the app has a gateway that PaymentHood's checkout page offers, no way to pay at checkout while
   none it has is offered there, or incomplete while it has none. The card opens the app's
   gateways (or its billing) on the console.

What a connect does: the console is asked for a connect of protocol 3
(`/connect?…&apiVersion=3`); the one-minute code it returns (its `authorizationCode`) and the
secret the shop kept are traded at the merchant API for a key of each app's shop
(`POST https://merchant-api.paymenthood.com/v1/projects/{projectId}/connections` with
`{"authorizationCode": "…", "codeVerifier": "…", "apiVersion": 3}`, and no `Authorization`
header: the code is the request's own proof). Each app's key (its `apiKey`) is stored together
with its shop's ID, the secret its events are signed with, and the site's address as the
administrator's request that pressed **Connect** had it. The buyer's return address and the
events address are made of Joomla's **Live Site** where it is an `https://` address, else of that
address where it is one; never of the host a visitor's request names, nor of the one the
console's callback names. Where neither is an `https://` address, no payment starts and no shop
is subscribed, and the log says why. An answer that names one app ID for both apps is refused, as
is one whose project is closed (told so). Where PaymentHood's answer is lost (no answer, a
connection broken once the code was sent, or a fault of PaymentHood's), the connect's outcome is
not known, as PaymentHood may have connected the shop and retired an older key: you are told so,
and asked to connect again, never that nothing was changed. Then each shop is subscribed to its
payment events, with the shop's own key, which names its shop:
`PUT https://merchant-api.paymenthood.com/v1/apps/{appId}/event-subscription` with the
[events address](#events) and a new `Bearer` token for that app. A shop has one subscription,
and the latest connect takes it, of whichever installation of the store (a staging copy connected
with a key of its own, say). A subscription PaymentHood refuses is told as an error, with no
success message beside it, and is a step to redo: until a connect sets it, the checkout does not
offer PaymentHood with that app, and the settings say so for it.

Once connected, the settings also offer:

- **Connect to another project** — runs the same steps again and replaces the connection.
  Choose the same project to get fresh keys for it. Once the new connection is stored, and
  before its shops are subscribed, each key of the connection it replaced (as read just before
  the store) is dealt with as **Disconnect** deals with it (below), its subscription read first,
  except that a shop the new connection subscribes again keeps its subscription (an old shop
  whose ID the stored connection lost keeps it too where the new connection has its app, as it
  may be that shop, and you are told to check it), and a key the new connection holds is never
  sent. A connect that fails before then, its store included, leaves the old connection as it
  was, working, and touches nothing; whatever it left, or PaymentHood did not confirm, you are
  told beside its own result.
- **Disconnect** — reads the connection once, then, for each shop's key it holds (in whichever
  slot), first reads that shop's event subscription with the key, which names its shop
  (`GET https://merchant-api.paymenthood.com/v1/apps/{appId}/event-subscription`), as this site
  may be a copy of the store (a staging site made of its database, which holds the store's own
  keys), whose key is the store's too:
  - Its events come to this site's own events address (of Joomla's Live Site, or of this site's
    address as your request has it; never of the stored connection, which a copy holds too; the
    scheme and host in any case, a port written as the scheme's default the same as none, the path
    and query exactly as written, http never https): it ends the subscription (`PUT` of the same
    address, an address of none), then retires the key at PaymentHood
    (`DELETE https://merchant-api.paymenthood.com/v1/apps/{appId}/key`, the key itself as the
    `Bearer` token), so the keys the shop forgets are no longer valid there.
  - The shop has no subscription: it retires the key.
  - They go to another site's address: it touches neither, as that site takes the shop's events
    (this site is a copy of it, or another store took the shop), and tells you so in one
    sentence: "PaymentHood sends this shop's Live events to shop.example, so its key and events
    were left as they were; only this site's connection was cleared."
  - The subscription can't be read (no answer, a fault of PaymentHood's, an answer not understood,
    or no app ID to ask at): it touches neither, and tells you so in one sentence.
  - The read is refused (`401`): the key works no more, so there is nothing to retire.

  These calls go through Joomla's curl or stream transport alone, following no redirect, and wait
  10 seconds at most each. Then it removes the stored project, app IDs, keys, shop IDs and the
  events' secrets, whatever PaymentHood answered: one it cannot reach does not stop it. The shop
  takes no PaymentHood payments until it is connected again. Where PaymentHood did not confirm the
  end of events it was asked to end, or the retirement of a key (no `200` or `204`), the
  disconnect tells you so, for each, with a link to the shop's page on the console (the console's
  apps where the IDs are not known): stop the events there, or revoke the key if it is still
  active. A token a version before 2.2.0 stored, or anything that is no key of a known mode, is
  sent nowhere. Where the shop was connected again while it was being disconnected, that newer
  connection is kept, and you are told so.

Good to know:

- The shop's administrator must be opened over `https://` (`http://` works on `localhost` and
  `127.0.0.1` only). Behind a reverse proxy or a tunnel, turn on Joomla's **Force HTTPS** so the
  site knows its `https://` address.
- Only a logged-in administrator who may edit plugins can connect or disconnect, and a connect
  must be finished within 15 minutes of pressing the button, in the same browser session.
- Connecting does not change the **Sandbox Mode** switch.
- The keys and the events' secrets stay on the server. They are not part of the settings form,
  so they are never printed into the page, and saving the plugin's other settings leaves them
  as they are.
- The tokens of the API the plugin used before 2.2.0, which this version does not use, are no
  connection: one a version before 2.2.0 stored, or the one a version up to 2.0.13 left among the
  plugin's settings. Until the shop is connected again it takes no PaymentHood payment and its
  checkout does not offer PaymentHood; the settings show **Reconnect to PaymentHood** where the
  connection is shown. Press it and choose the project: a connect, and a disconnect, remove the
  old values. A shop a 2.2 version connected stays connected: its keys are the merchant API's.

## Configuration

- **Global** (*System → Plugins → VM Payment - PaymentHood*) — the project connection, sandbox/live toggle, supported-providers grid, and the log-file path.
- **Per method** (*VirtueMart → Shop → Payment Methods*) — accepted currency and the VirtueMart order states mapped to success / pending / failed / refunded / cancelled.
  Pending and Success mapped to the same status is not supported: the plugin tells an order
  still waiting for its payment from a paid one by its status.

## PaymentHood's API

The plugin calls PaymentHood's [merchant API version 1](https://www.paymenthood.com/developer/v1/)
alone, at `https://merchant-api.paymenthood.com/v1/apps/{appId}`, with the key of the active app's
shop (`Authorization: Bearer ph_live_…` or `ph_sandbox_…`); an order's payment is read with the
key of the app it is of. Every call waits 10 seconds at most to connect and 30 seconds in all.
Every call that carries a key, or the connect's code, goes through Joomla's curl or stream
transport alone and follows no redirect, so the key reaches PaymentHood's own address alone:
a `3xx` is the call's answer, a failure as any other. Joomla's socket transport, which follows any
redirect with the request's headers, is never used for one; where neither curl nor stream is there,
no such call is made, and the plugin behaves as when PaymentHood can't be reached. A
refusal is a problem (RFC 9457), logged by its status, code, detail and trace id; a key, a
token, a signing secret, a buyer's proof or a checkout link that comes back in it, or in a
transport error, is cut out first.

- **Checkout** — the method is offered only where the active app's shop was subscribed to its
  events at the connect, the plugin's table has every column this version binds and applies
  payments with (an update adds them, `script.php`; where it could not, the settings say so and
  saving a payment method adds them), and a gateway of the app takes the method's payment currency
  (`GET /v1/apps/{appId}/gateways?currency={code}`, asked once per request; gateways that
  cannot be read take none) and is one PaymentHood's checkout page offers, with a way to pay
  through it there (its `waysToPay`): with none, the buyer would land on a page with no way to pay.
  An app that takes no payments (its project unpaid or closed) is refused there (`appInactive`), as
  at a payment's start: the method is not offered, and the log says the app is inactive.
- **Pay** — the order's payment, `POST /v1/apps/{appId}/payments`: the order's ID as its
  reference and as its order, the order's total in the method's payment currency, in that
  currency's own decimals (ISO 4217: `"12.50"` of EUR, `"1234"` of JPY, `"1.500"` of KWD),
  rounded once, half up, as the buyer is shown it (a yen's fraction of a tax, 1358.5, is `"1359"`;
  a total converted from the shop's own currency is rounded so too), automatic capture, the customer (`USER-<VirtueMart user id>`, or `guest-<order ID>` for a guest,
  the same at each try, with the bill-to names, e-mail, and telephone where it is in E.164) and
  the buyer's return address. An order whose ID has more than nine digits gets no payment: its
  events could not name it. Once the payment's reference, status and amount are the order's, it is
  bound to the order under a short lock of the order's row: a row of the plugin's table with its
  ID, its app and what the order is owed, on an order of a PaymentHood payment method that still
  waits for its payment and is bound to no payment yet; in the same lock the order is marked
  pending where its payment is still open. An order bound to another payment keeps it, and none is
  gone on with for it; one bound to a payment of the other app (the mode switched since) or of an
  earlier version gets no payment made at all; one paid, ended or moved to another payment method
  meanwhile gets no write and no session. Then a checkout session of it,
  `POST /v1/apps/{appId}/payments/{paymentId}/checkout-sessions`, whose link the buyer is sent to
  where it is an absolute `https://` address; a binding or a pending status not written sends the
  buyer nowhere. An order confirmed again goes on with its payment: the same request is answered with it,
  and other input under its reference (`409 referenceConflict`) is read by the reference, unless
  the payment found is of another total or reference. A payment captured already, or authorized
  and being captured, sends the buyer to the return page. A currency no gateway of the app takes
  tells the buyer "This store can't take payments in this currency right now."; an outcome that is
  not known (no answer, a fault of PaymentHood's, a `200` or `201` with no payment of the order's
  reference, status and amount in it, a status this version does not know, a session not made)
  tells them "The payment page couldn't be opened. Please try again.", never that it failed.
- **Read** — the order's bound payment by its ID, `GET /v1/apps/{appId}/payments/{paymentId}`
  (the return page, an event; 5 seconds at most to connect and 10 in all, as the order waits on
  it), and by its reference, `GET /v1/apps/{appId}/payments?referenceId={orderId}&pageSize=1` (an
  order confirmed again, and the order's card in the administrator where none is recorded).
- **The app's state** — `GET /v1/apps/{appId}`, for the settings' cards; an answer that does not
  say whether the app is active is shown as unavailable, never as ready.
- **Gateways and icons** — whether an app has a gateway (the settings' cards: one that takes the
  shop's currency, or any where the currency can't be read) and the checkout list's icons come
  from the app's gateways, `GET /v1/apps/{appId}/gateways?currency={code}`, read with its key: one
  card where a gateway that takes the order's currency takes the checkout page's card form
  (`card` among its `waysToPay`), one "Bank account" where one takes a bank account typed on the
  page (`bankAccount`), and one icon for each provider whose gateway takes the provider's own page
  (`providerPage`), its logo for a light background (`logo`, else `darkLogo`), or its name where it
  has none (the sandbox's Test provider). The settings' grid of providers comes from
  `GET /v1/providers`, which anyone may read (no key is sent), kept an hour; a read that failed is
  kept a minute, so the events of the shop's payments do not ask again each time.

A payment's state sets its order's status, as the order's own payment method maps them:

| The payment | The order |
| --- | --- |
| `captured` and `readyForFulfillment` | success (Confirmed), for an order still waiting for its payment, where the `capturedAmount` covers what the order is owed now in its currency; with none, or one short or in another currency, nothing; and once: an order the plugin confirmed for the payment is never confirmed again, one set back to pending by hand too |
| `captured` and refunded in full (the `refundedAmount` weighed against the `capturedAmount`, both in the order's currency) | refunded, for an order paid (one set back to pending or cancelled by hand since too); cancelled, for an order never paid that still waits for its payment (the payment did not go through: never the success or refunded status, nor their mails); its comment names what was captured and refunded. Any other order stays as it is, the refund noted once |
| `captured` with a lost `dispute` | failed, for an order paid (one set back to pending by hand too); cancelled, for one never paid that still waits for its payment; its comment names what was captured and the dispute's reason. An order refunded, failed or cancelled already (a paid one cancelled by hand too), or another never paid, stays as it is, the lost dispute noted once |
| `captured` with an open `dispute`, or a part refunded | a note in the order's history naming what was captured, the amount refunded, and the dispute's reason where PaymentHood gives one, once for each dispute (and its reason) and for each amount refunded (a part refunded or a review hold beside an open dispute too); the status as it is, so an order still waiting for its payment stays pending for you to settle |
| `captured` and held for review, with a refund on its way or an outcome a person checks, or refunded in another currency than the order's | a note in the order's history naming what was captured and why the payment is held, once while it is held for that reason with that capture (a dispute beside it does not end the hold; an authorized payment held for review that is captured is noted again); the status as it is |
| `failed`, `expired` | failed, for an order still waiting for its payment |
| `canceled` | cancelled, for an order still waiting for its payment |
| `created`, `pending`, `authorized` | nothing changes yet; an `authorized` payment held for review is a note in the order's history, once, naming what was authorized |
| a `status` this version does not know, or none | nothing |

Money counts only in the merchant API's form: a decimal string of digits with no more decimals than its
currency has (no sign, no exponent, never a number) and a currency. The payment is read with the short timeout,
outside any lock; then, under a short lock of the order's row, its binding, the revision it
applied, what it is owed now (its total as the row has it, in the payment currency, as the pay
step charges it; a shop whose payment currency is not its own converts at the rate of that
moment) and its status are read again, and the change is decided there: an event and the
buyer's return never both make it, and the buyer is told of it once. The payment must be the one
bound to the order, of the order's reference. The order's row of the plugin's table keeps the
state decided on each read it took (paid only where the capture covers the order) and that
read's `revision`: a read older than it is never applied, so a stale capture never confirms an
order whose refund or failure came later, and once one was applied, a read without a revision
changes nothing. A confirmed, shipped or completed order is never set back to pending or
confirmed. Whether an order was paid is the plugin's own mark on that row: not paid when the pay
step binds the payment, paid once the plugin itself confirms the order for it, never the order's
status alone, which you may change by hand (a row written before 2.2.1 has none: its state
decided paid, or a status past waiting and not ended, counts as paid). A note is marked written on the order's row only once VirtueMart's history holds it,
read back by its comment. The order's comment names what the payment captured and refunded, its
dispute with the dispute's reason, its provider by its name (`Provider: Stripe.`, from
PaymentHood's list of providers, `GET /v1/providers`, which the site keeps an hour and reads
before the order's row is locked; the provider's word, `stripe`, where the list can't be read),
the provider's transaction ID and the payment's ID; the
plugin's table keeps the payment's ID, its app, the provider's transaction ID, the state decided
and its revision, the notes written and the paid mark, and the payment (with no buyer's proof in
it).

## Events

At the connect, each app's shop is subscribed to its payment events at the shop's events
address, VirtueMart's notify task marked as this plugin's:

```text
https://your-shop/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1
```

An event is a CloudEvent that names a payment (`payment.updated`), or a `test` event. It carries
the `Bearer` token the connect gave its app's subscription, and is signed as the Standard
Webhooks specification says (`webhook-id`, `webhook-timestamp`, `webhook-signature`) with the
signing secret of its app's shop, which the shop receives when it connects.

The handler finds the app by the token, then checks the signature with that app's signing
secret, and that it was made at most 5 minutes from the shop's clock. Only then does it read the
event: an `id`, a `specversion` of `1.0`, a `type` and a `source`, which must name that app,
`/apps/{appId}` as the merchant API version 1 writes it, or `/v2/apps/{appId}` as an event made
before version 1 names it, which PaymentHood's console may send again; a payment's event must
name its payment before anything is skipped. The live app's events act
whatever the mode; the sandbox app's only while the store is in sandbox mode, so a test payment
never confirms an order of a live store. It reads the payment back from PaymentHood with that
app's key, takes the order its reference names, and applies the payment when it is the one bound
to the order, all of it with the connection the event was authenticated with. PaymentHood sends
any answer but `2xx` again (a live shop's event for 10 days, after which it shows as failed in
PaymentHood's console, whose **Send all now** sends all of the shop's failed events again, and its
waiting ones at once), so it answers:

- `200` when the event was processed, and when the store will never act on it, logged as
  skipped: a test event, a well-formed type the plugin does not act on, a sandbox event while the
  store is live, a payment or an order that is none of this shop's (or an order paid with another
  payment method), a payment that is not the one bound to the order, a payment in a status this
  version does not know, or one read older than the revision the order applied;
- `400` or `401` when it is malformed or not authenticated: a wrong token or signature (`401`), a
  body that is no CloudEvent, names no payment, or whose source is not the token's app (`400`);
- `5xx` when it may be taken later: an event that comes before the order was bound to its payment,
  or a payment that could not be read (`503`); an answer that is no payment of the event's ID with
  a reference, one of another reference than its order's, or one of no revision after the order
  applied one (`502`); a connection, an order, its history or a payment row that could not be read
  or written (`500`).

PaymentHood sends events to an `https://` address alone. Where the connect could not subscribe an
app's shop (for example on localhost, or on an `http://` address), the checkout does not offer
PaymentHood with that app until a connect does: a payment whose events never reach the store
would change its order only if the buyer came back.

- VirtueMart passes every payment plugin's notifications to every payment plugin. One that does
  not carry the events mark, such as an IPN of VirtueMart's PayPal, is left alone: no answer, no
  status code, no log line.
- No event is taken unsigned.
- A signing secret rotated at the PaymentHood console fails every event until the shop is
  connected again (**Connect to another project**, then the same project).
- Keep the server's clock right: an event signed more than 5 minutes off is refused.

## The return page

The return page (the result card) takes the order from its address. The address the plugin
makes for the buyer, of the site's public address, also carries a proof: an HMAC of the order
number and the order's own pass (VirtueMart's `order_pass`), keyed with the site's secret
(`$secret` in Joomla's `configuration.php`). The page checks it before anything else. Without it
the page shows "This payment link is not valid. Please return to the shop." with HTTP 403, and
does nothing with the order: no status synced or changed, no order shown, no cart emptied. A
link made by an earlier version has no proof and is refused; the order's events still settle it.

The page reads the order's bound payment and applies it as the events do, with the statuses of
the order's own payment method. A lookup that tells nothing for sure (a failure, an empty answer,
a status this version does not know, a read older than the one the order applied) is never acted
on, and nothing is cancelled from it: the card shows the order as it is in the shop, paid (only
where its payment was decided paid), ended or pending. Its **Sandbox** badge is the payment's: shown
for a payment of the sandbox app. For a payment not paid yet, of an order still waiting for it,
the card's **Continue Payment** is a new checkout session of it, made only at an app whose shop is
subscribed to its events, and shown only where its link is an absolute `https://` address; where
the payment cannot be read or no session is made, the card asks the buyer to try again. The cart
is emptied once, on the order's first return as paid (the payment's row records it), never on a
later visit, nor for a payment still open or one that could not be read. A site whose secret is
empty starts no PaymentHood payment, as no return address could be proven.

## Log

The plugin writes to `plg_vmpayment_paymenthood.php` in Joomla's log folder
(*System → Global Configuration → Logging → Path to Log Folder*); the plugin settings show the
full path. Joomla starts the file with a line that stops PHP, so a web server never serves its
content. No key, secret, connect code or checkout link is written to it. The call stack of an
error is added only while Joomla's **Debug System** is on. The plain-text log that earlier
versions wrote (`administrator/logs/plg_payment_paymenthood.log`) is deleted the first time the
plugin logs.

## Development

The plugin's own checks run with plain PHP, with no Joomla:

```sh
php tests/webhook-order-check.php
php tests/connect-check.php
php tests/asset-version-check.php
php tests/manifest-check.php
php tests/admin-theme-check.php
```

Every stylesheet, script and image the plugin serves gets its address from `AssetVersion::url()`, which adds the file's version (`?v=`, its time, which an install or an update writes anew), so a shop's caches and its visitors' browsers take the new files with the update. `tests/asset-version-check.php` fails when an address is written by hand.

The admin cards (the connection, the providers and the order's PaymentHood card) are dark exactly where the Joomla admin is: under `[data-bs-theme="dark"]`, which Joomla 5.1 and later put on `<html>`, and under `[data-ph-dark]`, which `AdminTheme`'s script puts there on Joomla 5.0, whose dark admin follows the system and says nothing on the page. Joomla 4 has no dark admin. `tests/admin-theme-check.php` fails when a card follows the system's dark mode itself, misses Joomla 5.0, or loads the styles without the script.

## Releasing

A release raises `<version>` in `paymenthood.xml` and the table above, adds its entry at the head of the version history below, tags the commit `v<version>` and attaches the plugin's zip, `paymenthood-virtuemart.zip`, to its GitHub release; the zip is the tagged files without `tests/`:

```sh
git archive --format=zip -o paymenthood-virtuemart.zip v<version> -- . ':(exclude).git*' ':(exclude)tests'
```

Joomla learns of the release from the update server the manifest names, <https://www.paymenthood.com/updates/joomla/plg_vmpayment_paymenthood.xml>. The website builds it from `_data/integrations/virtuemart.yml`: the release raises `software.version` there and puts the zip's SHA-256 in `joomla_update.sha256`, which Joomla checks before it installs the update. `php tests/manifest-check.php` fails when the manifest names another update server, or when the README's table or the head of its version history and the manifest differ.

## Version history

### 2.3.0 (2026-12-11)

- The plugin calls PaymentHood's merchant API version 1 alone, at
  `https://merchant-api.paymenthood.com/v1/apps/{appId}`, where 2.2.3 called version 2 at `/v2/`
  and the console API for the connect, the shops' events, a key's retirement, the checkout's icons
  and the providers. A shop a 2.2 version connected stays connected: its keys are the merchant
  API's, and the events its shops were subscribed to go on.
- The connect speaks protocol 3: the console's connect page is asked with `apiVersion=3`, and the
  code it sends the shop back with is traded at the merchant API,
  `POST /v1/projects/{projectId}/connections`, the code in the body (`authorizationCode`) beside
  the verifier, with no `Authorization` header, where 2.2.3 sent it to the console API as the
  `Bearer` token; that call follows no redirect either. Each app's key is read from the answer's
  `apiKey`. A closed project is told as such. Where the answer is lost (a timeout, a connection
  broken once the code was sent, a fault of PaymentHood's) or not understood, the admin is told the
  outcome is not known, as PaymentHood may have connected the shop and retired an older key, and
  asked to connect again, where 2.2.3 said nothing was changed.
- Each shop's events are set and ended at `PUT /v1/apps/{appId}/event-subscription`, and a key is
  retired at `DELETE /v1/apps/{appId}/key`, with the shop's own key, which names its shop: a
  disconnect ends the events of a shop whose ID the stored connection lost too.
- A disconnect, or a connect that replaces a connection, on a copy of the store never stops the
  store: a staging site made of the store's database holds the store's own keys, which 2.2.3's
  disconnect retired. Each old key's subscription is read first
  (`GET /v1/apps/{appId}/event-subscription`): only where its events come to this site's own
  address (of Joomla's Live Site or of the admin's request, never of the stored connection) is it
  ended and the key retired; with no subscription the key is retired; where they go to another
  site's address, or the subscription can't be read, neither is touched, and the admin is told in
  one sentence; where the read is refused (`401`), the key works no more. The connection here is
  cleared in every case. A shop has one subscription, and the latest connect takes its events.
- The checkout list's icons and the settings' gateway cards come from the app's gateways,
  `GET /v1/apps/{appId}/gateways?currency={code}`, read with the app's key: the card where a
  gateway takes the checkout page's card form, "Bank account" where one takes a bank account typed
  on the page, and each provider whose gateway takes its own page, with its logo (or its name where
  it has none). An app that takes no payments, refused there as inactive, is not offered, as at a
  payment's start, and its settings' card says it is inactive. The settings' grid of providers
  comes from `GET /v1/providers`, kept an hour, as PaymentHood says a store may keep it (a read that
  failed a minute).
- The checkout offers PaymentHood only where a gateway that takes the currency is one PaymentHood's
  checkout page offers (a way to pay through it there), so no buyer lands on a page with no way to
  pay; the settings' card says "No way to pay at checkout" where none is.
- An event's `source` is `/apps/{appId}`, as version 1 writes it; one of `/v2/apps/{appId}`, an
  event made before that PaymentHood's console sends again, is taken too.
- A payment's provider is read from its `provider` (`gateway` before), and the order's comment
  names it by its name, as `Provider: Stripe.`, from the list of providers kept an hour (its word
  where the list can't be read).

### 2.2.3 (2026-12-09)

- Amounts in their currency's own decimals: an order in a currency whose amounts have other than two decimals, such as Japanese yen (JPY, none) or Kuwaiti dinar (KWD, three), pays: its amount is sent in the currency's own decimals (`1500` yen, not `1500.00`, which PaymentHood refuses), and every amount PaymentHood answers, captured or refunded, is read in them, in the order's notes and on the buyer's result page too. A total with a fraction its currency cannot hold (a fraction of a yen a tax left) is rounded once, half up, as the store shows it to the buyer. Two-decimal currencies, USD and EUR among them, are as before.

### 2.2.2 (2026-12-06)

- Disconnect retires the store's keys at PaymentHood: after ending each shop's event subscription,
  it sends that shop's key to `DELETE /api/shop-keys/current` of the console API, so a key the store
  forgets is no longer valid there, where 2.2.1 left it valid until the next connect. Where
  PaymentHood can't be reached, or does not confirm a key retired or a shop's events stopped, the
  store is disconnected all the same, and the admin is told, for each, to revoke the key there if
  it is still active, or to stop the events, with a link to its shop's page in the PaymentHood
  console. Every key of version 2 the store holds is retired, in whichever slot, named by its own
  mode. These calls follow no redirect (Joomla's curl or stream transport alone, never its socket
  transport, which follows any) and wait 10 seconds at most; their log lines say the status and the
  plugin's own reason, nothing of PaymentHood's answer. The connection is read once, and a newer
  one stored while the store was being disconnected is kept, the admin told so.
- A connect that replaces a connection (**Connect to another project**, or a reconnect to the same
  project) retires the old connection's keys the same way, once the new connection is stored and
  before its shops are subscribed: an old shop the new connection subscribes again keeps its
  subscription, so no event is dropped in between, and a connect that fails, its store included,
  leaves the old connection working, its keys not retired.
- Every call that carries the shop's key, the merchant API's payment calls included (a payment, its
  checkout session, its reads, the app and its gateways), and the connect's own calls, goes through
  Joomla's curl or stream transport alone and follows no redirect, so a redirect never takes a key
  to another address; a `3xx` is handled as the call's failure. Where neither transport is there,
  no such call is made, as when PaymentHood can't be reached.

### 2.2.1 (2026-12-03)

- An order whose payment PaymentHood already shows as captured and then refunded, disputed or held
  (as the first news of a payment can) is never confirmed. Refunded in full, or its dispute lost,
  before the order was paid, it is cancelled, where 2.2.0 set it to refunded or failed and told
  the buyer so; the comment names what was captured and refunded, or the dispute and its reason.
- Whether an order was paid is the plugin's own mark, set when the plugin itself confirms the order
  for its payment (and set to not paid when the pay step binds the payment), never the order's
  status alone. An order is confirmed once: one you set back to pending is not confirmed again by a
  later read of the same capture (no second mail or stock change). A refund in full takes a paid
  order to refunded, as in 2.2.0, one you set back to pending or cancelled by hand since too; a lost
  dispute takes it to failed, one you set back to pending too, while one you cancelled by hand stays
  cancelled, the lost dispute noted. An order never paid that you cancelled, or moved on, by hand
  stays as it is, where 2.2.0 set it to refunded, and the refund or the lost dispute is noted once.
- A part refunded, an open dispute (a part refunded or a review hold beside it is noted too), a
  review hold (of an authorized payment too), a refund on its way or an outcome not known yet
  leaves an order still waiting for its payment pending for you to settle, with a note in its
  history once. Each note names what the payment captured (or authorized), and the dispute's
  reason where PaymentHood gives one; it is noted again where that changes (a held payment
  captured, a dispute given its reason), a dispute opening beside a hold does not note the hold
  again once it ends, and an order noted by 2.2.0 gets no second note for the same dispute or
  amount.

### 2.2.0 (2026-12-02)

- The connect names the store's currency, so a new project's sandbox app gets a Test gateway in it and takes a sandbox payment at once. The setup cards say "No gateway takes EUR" where none takes the shop's currency.
- The checkout option names a gateway with no icon (the sandbox's Test provider), and the localhost warning says the checkout does not offer PaymentHood there, with a link to set up a tunnel.
- The plugin calls PaymentHood's merchant API version 2 alone: a payment and its checkout session
  in place of the hosted page, the app's state from `GET /v2/apps/{appId}`. Every call waits 10
  seconds at most to connect and 30 seconds in all.
- The connect asks for keys of version 2 (`apiVersion=2`), keeps each app's shop ID and the site's
  address as the administrator's request that started it had it (Joomla's Live Site is used only
  where it is an `https://` address), and subscribes each shop to its payment events at the shop's
  events address, in place of each payment's webhook address. A subscription refused is told as an
  error, and the checkout does not offer PaymentHood with that app until a connect sets it. A
  disconnect ends both subscriptions first.
- One payment per order: bound to the order under the order row's lock once its reference, status
  and amount are the order's, it is the one payment whose events and returns change the order; an
  order bound to one takes no other.
- Events are CloudEvents, checked by their app's token and Standard Webhooks signature (no event
  is taken unsigned), each read back from PaymentHood with the key of the app it names; the
  sandbox app's act only in sandbox mode. One the store will never act on is answered `200`,
  skipped; a malformed or unauthenticated one `400`/`401`; one that may be taken later `5xx`, so
  PaymentHood sends it again.
- A payment's state sets its order's status as the table above has it, read with a short timeout
  and applied under a short lock of the order's row, forward only: a read older than the revision
  the order applied is never applied, nor one of no revision once one was; a capture confirms only
  an order still waiting for its payment, and only where its captured amount covers what the order
  is owed now, in strict money of the order's currency; an open dispute or a part refunded is a
  note, once for each dispute and each amount, marked written once VirtueMart's history holds it;
  a status this version does not know changes nothing.
- An install or an update adds the plugin table's new columns itself (`script.php`): VirtueMart
  adds them only when a payment method is saved. Until the table has them, the checkout does not
  offer PaymentHood, and the settings say why.
- The return page empties the cart once, on the order's first return as paid; its Sandbox badge
  is the payment's app's; a checkout link is used only where it is an `https://` address.
- The buyer pays the order's total in the method's payment currency, as the plugin's table
  records it; the checkout offers PaymentHood only where a gateway takes that currency.
- The buyer is told when the store takes no payment in the order's currency, and asked to try
  again when the payment page could not be opened; the cart is emptied once the order is paid.
- Tokens of version 1 anywhere (a connection of an earlier version, or one left among the
  settings of a version up to 2.0.13) show **Reconnect to PaymentHood**, and take no payment.
- The cancel page goes: PaymentHood never sent a buyer there. The console's links open its
  current pages: an app's gateways, its billing, and the order's payment by its ID. The payment
  method's unused sandbox setting goes.

## Support

- **Email:** support@paymenthood.com
- **Installation guide:** <https://www.paymenthood.com/integrations/virtuemart/installation/>
- **Developers:** <https://www.paymenthood.com/developer/>

## License

GNU General Public License v3 or later. See `LICENSE.txt`.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with one checkout page for all of them, signed webhooks and server-side confirmation handled for you. Add or switch providers in the console without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Add or switch providers in the console** — no code changes; payers pick among your gateways at checkout
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [VirtueMart integration](https://www.paymenthood.com/integrations/virtuemart/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)
