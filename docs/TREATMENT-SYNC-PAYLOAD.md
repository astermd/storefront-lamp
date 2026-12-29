# What reaches `/treatments/sync`, for a straight sale and a subscription

`EmrCheckoutEventReporter::treatmentsSynced()` (`core/Checkout/EmrCheckoutEventReporter.php`)
is the one place that imports a settled order into the EMR, via the SDK's
`Treatments::sync()` (`vendor/astermd/sdk/src/Resource/Treatments.php`). It
runs at checkout, at the receipt page for any order an upsell added after the
first, and from the reconciliation sweep (`bin/console reconcile`) for
anything those two missed. All three call sites build the same body.

---

## The body is one shape, not two

There is no `order_type` field, no subscription flag, and no product or plan
data anywhere in this request. The EMR resolves what kind of order each id
names — straight sale or subscription — from the order itself, at the
aggregator, once it has the id; this payload only has to name the session and
the orders, and say how they were paid for:

```json
{
  "session_id": "4f1b6f2a-8c3d-4e6a-9b7f-2d5e8a1c6f30",
  "order_ids": ["34660"],
  "utm_source": "google",
  "payment": {
    "type": "credit_card",
    "pre_auth": false,
    "card": { "type": "visa", "last_4": "4242", "exp": "08/28" }
  },
  "verification": { "email": true, "address": false }
}
```

Sent as `POST /treatments/sync` with a `User-Agent` header (the buyer's own,
or the order row's stored one on a session-less sweep, or `AsterMD-Storefront`
as the last resort — never sent empty, since the SDK refuses that).

Every key but `session_id` and `order_ids` is optional and simply absent, not
sent `null` or empty, when there is nothing to say:

- `utm_source` — omitted with no first-touch source on the journey.
- `payment` — omitted on a sweep or a receipt-page batch with no credential in
  hand (`PaymentDescriptor::toArray()`, `core/Payment/PaymentDescriptor.php`).
- `verification` — omitted unless an EMR-backed email check actually ran and
  came back `true` (`VerificationGateway::emailIsDeliverable()`); `null`
  (could not check) and `false` both omit the key rather than asserting a
  negative.
- `payment.card` — omitted if no brand, last four, or expiry could be
  established at all; `card.type` alone is dropped if the number's prefix
  named no known scheme.

## Where a straight sale and a subscription actually differ

**Not in which fields appear — in `payment.pre_auth` and what rides with it.**
`pre_auth` is `true` exactly when the order settled in authorize mode rather
than capture (`SettlementPolicy::forLines()`,
`core/Checkout/SettlementPolicy.php`): the money was held, not taken. A
one-time product defaults to capture; a subscription line settles as its own
plan says, and a plan synced from the EMR as "hold until approved" is where
`pre_auth: true` actually comes from in practice. This is a plan setting, not
a hard rule — a subscription plan can just as well charge immediately, and a
one-time product can be configured to hold (`config/products.overrides.php`'s
`settlement` key) — so treat the two samples below as the common case, not a
guarantee tied to "is this a subscription."

**Straight sale, captured immediately** — `pre_auth: false`, no
`pre_auth_qa`, no `pre_auth_amount` (nothing was reserved, so there is nothing
to report about a reservation):

```json
{
  "session_id": "4f1b6f2a-8c3d-4e6a-9b7f-2d5e8a1c6f30",
  "order_ids": ["34660"],
  "utm_source": "google",
  "payment": {
    "type": "credit_card",
    "pre_auth": false,
    "card": { "type": "visa", "last_4": "4242", "exp": "08/28" }
  },
  "verification": { "email": true, "address": false }
}
```

**Subscription, first cycle held until a clinician approves it** —
`pre_auth: true`, `pre_auth_qa` present when the hold went through the
provider's own QA mechanism, `pre_auth_amount` the held total in decimal
dollars (never cents — see below):

```json
{
  "session_id": "5a0c8b24-2bad-408b-87c2-e6e6c089fcdd",
  "order_ids": ["34787"],
  "utm_source": "facebook",
  "payment": {
    "type": "credit_card",
    "pre_auth": true,
    "pre_auth_qa": true,
    "pre_auth_amount": 120.00,
    "card": { "type": "mastercard", "last_4": "4444", "exp": "11/29" }
  },
  "verification": { "email": true, "address": false }
}
```

A later cycle of the same subscription — the renewal charge, not the first
one — is a separate order with its own reference, synced the same way through
whichever path records it; it is not a different shape of this payload.

## Other things worth knowing about this payload

- **`order_ids` can carry more than one reference.** The EMR accumulates a
  session's orders into a single treatment record, so a straight sale that
  later takes an upsell at the receipt page batches both references into one
  call — this is a batching behaviour of the session, unrelated to whether
  either order is a subscription.
- **Money is always decimal dollars, never cents**, and only in
  `pre_auth_amount` — this is the one money field this particular payload
  carries. `Totals::dollars()` is the one-way exit; the EMR accepts a cents
  integer verbatim where it documents a float, so a skipped conversion reports
  a hold at a hundred times its size and nothing downstream complains.
- **A failed sync never blocks or un-settles the order.** This is a
  swallow-and-log boundary (`checkout.treatment_sync_failed`); an order
  already charged at the aggregator stays charged whether or not the EMR
  heard about it, and `bin/console reconcile` is what catches it up later.

---

## NMI's own charge-call metadata (a separate, earlier call)

Before any of the above, the order has to be charged, and for NMI that charge
call carries its own metadata, independent of everything this document has
described so far. `NmiPayload::forOrder()` (`core/Payment/Nmi/NmiPayload.php`)
builds the body for `POST /payments/sale` or `POST /payments/auth`; its
`merchant_defined_fields` block is NMI's metadata mechanism — numbered
`field_1`…`field_16` slots that `sales` reads order facts back out of.

A real captured example, a plain straight sale with nothing optional present:

```json
"merchant_defined_fields": {
  "field_1": "checkout",
  "field_2": "straight_sale",
  "field_3": "01a27d33-913b-7f22-844b-a0cbbf63df26"
}
```

Field by field (`NmiPayload::merchantDefinedFields()`):

| Field | Carries | Sent |
|---|---|---|
| `field_1` | the literal `checkout` | always |
| `field_2` | the literal `straight_sale` | always — see below |
| `field_3` | the analytics session uuid | when the journey has one |
| `field_4` | the literal `"1"` | only on a follow-on order — an upsell taken after the main order on the same journey |
| `field_6` | the pricing system's own id for the applied coupon (an EMR ObjectId) | only when a promotion applied and resolved to a valid id — never the raw typed code |
| `field_7` | the literal `pre_auth` | only when this order settled in authorize/hold mode |
| `field_8` | `affiliate_id` | when attribution carries one |
| `field_9`–`field_13` | `c1`–`c5` (generic click-id slots) | when attribution carries them |
| `field_14` | `utm_source` | when attribution carries one |
| `field_15` | `utm_medium` | when attribution carries one |
| `field_16` | `utm_campaign` | when attribution carries one |

`field_5` has no assigned meaning and is never sent. A canonical attribution
key with no `field_*` slot of its own is logged as dropped
(`NmiPayload::droppedAttribution()`) rather than guessed into one of the
above.

A fuller sample showing every optional slot at once — illustrative of the
shape, not a claim that all of these naturally occur on one order together:

```json
"merchant_defined_fields": {
  "field_1": "checkout",
  "field_2": "straight_sale",
  "field_3": "4f1b6f2a-8c3d-4e6a-9b7f-2d5e8a1c6f30",
  "field_4": "1",
  "field_6": "6a8a54e795801fcd85920c37",
  "field_7": "pre_auth",
  "field_8": "aff-2291",
  "field_14": "google",
  "field_15": "cpc",
  "field_16": "spring-launch"
}
```

**`field_2` is hardcoded to `straight_sale` because this provider never
actually charges a subscription order at all.** `sales` answers a `cycle`
order with `422 treatments.nmi.recurring_not_supported` today, and
`NmiPayload` refuses to build the request in the first place when any line
names a subscription plan (`lineItemsFor()` returns `null`, and the adapter
declines the order before the call is made). So there is no second,
subscription-shaped version of this metadata to show: every order this
provider's charge call actually sends carries `field_2: straight_sale`,
because a cart that carries a subscription line never reaches this call to
begin with.
