# What reaches `/treatments/sync`, for a straight sale and a subscription

`EmrCheckoutEventReporter::treatmentsSynced()` (`core/Checkout/EmrCheckoutEventReporter.php`)
is the one place that imports a settled order into the EMR, via the SDK's
`Treatments::sync()` (`vendor/astermd/sdk/src/Resource/Treatments.php`). It
runs at checkout, at the receipt page for any order an upsell added after the
first, and from the reconciliation sweep (`bin/console emr:reconcile`) for
anything those two missed. All three call sites build the same body.

---

## `order_ids` depends on the provider

`TreatmentOrder::entry()` (`core/Checkout/TreatmentOrder.php`) builds each
entry from the local order row, so all three call sites send the same details.

**Stripe and NMI** orders are plain references. The EMR reads what was bought
from the payment itself:

```json
"order_ids": ["pi_3Qk0example"]
```

**Vrio and CheckoutChamp** orders are objects that say what was bought. The
EMR answers `422 treatments.purchase.missing` for one sent as a plain
reference:

```json
{
  "session_id": "4f1b6f2a-8c3d-4e6a-9b7f-2d5e8a1c6f30",
  "order_ids": [
    {
      "order_id": "34660",
      "order_type": "straight_sale",
      "items": [
        {
          "product_id": "6a1c28f05f315cee0e41c360",
          "variant_id": "6a1c28f05f315cee0e41c361",
          "quantity": 2,
          "unit_amount": 4500,
          "name": "Product A"
        }
      ],
      "coupon": "FLAT20"
    }
  ],
  "utm_source": "google",
  "payment": {
    "type": "credit_card",
    "pre_auth": false,
    "card": { "type": "visa", "last_4": "4242", "exp": "08/28" }
  },
  "verification": { "email": true, "address": false }
}
```

| Field | Carries |
|---|---|
| `order_type` | `cycle` when any line is sold on a subscription plan, otherwise `straight_sale` |
| `items[].plan_id` | the plan, for a line sold on one; such a line names no product |
| `items[].product_id`, `variant_id` | the EMR's ids, for any other line; `variant_id` is left out for a product without variants |
| `items[].unit_amount` | one unit's price in **integer cents, before any discount** |
| `coupon` | the code the buyer applied; absent without one |
| `upsell` | `true` on a post-purchase upsell; absent otherwise |

The EMR works the discount out as the sum of `unit_amount × quantity` less
what was charged, so a discounted `unit_amount` would hide it. Lines the
provider was never told about (`order_lines.sent_to_provider = 0`) are left
out. `next_renewal_at` is optional and never sent: the synced plan carries no
cadence to work one out from.

The EMR refuses an order synced again with different details
(`treatments.purchase.mismatch`). That is why the ids are stored on
`order_lines` at checkout instead of being looked up again.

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

**In `order_type` and the item ids for a CRM order, above, and in
`payment.pre_auth` for every provider.**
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
  "order_ids": ["pi_3Qk0example"],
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
  "order_ids": [
    {
      "order_id": "34787",
      "order_type": "cycle",
      "items": [
        { "plan_id": "6b10aa20c4d5e6f708192a3b", "quantity": 1, "unit_amount": 12000, "name": "Product A" }
      ]
    }
  ],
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
- **This payload carries money in two units.** `items[].unit_amount` is integer
  cents, the storefront's own unit, sent as it is. `payment.pre_auth_amount` is
  decimal dollars and goes through `Totals::dollars()`. The EMR accepts either
  number in either field without complaining, so a mix-up is a hundredfold
  error that nothing downstream reports.
- **One refused order refuses the whole request.** The EMR saves none of the
  orders in it. `emr:reconcile` therefore sends one order per call.
- **A failed sync never blocks or un-settles the order.** This is a
  swallow-and-log boundary (`checkout.treatment_sync_failed`, at error
  level, with the EMR's error code); an order
  already charged at the aggregator stays charged whether or not the EMR
  heard about it, and `bin/console emr:reconcile` is what catches it up later.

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
| `field_2` | `cycle` or `straight_sale` | always — see below |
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

**`field_2` is `cycle` when any line is sold on a subscription plan**, and
`straight_sale` otherwise. A plan line is named `plan:{plan_id}` in
`order_details.line_items` (`NmiPayload::lineItemsFor()`), any other line
`{product_id}:{variant_id}`.
