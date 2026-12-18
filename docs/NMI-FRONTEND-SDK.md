# NMI's frontend SDK: why Collect.js, not the Payment Component

NMI offers two ways to collect and tokenize a card in the browser: Collect.js (a
`<script src>` tag) and the Payment Component (`@nmipayments/nmi-pay` /
`@nmipayments/nmi-pay-react`, NMI's own newer, recommended-for-new-integrations
SDK). This storefront uses Collect.js. This document is the gap that decided
it, and what moving off it later would take.

---

## Why Collect.js

**NMI documents exactly one install path for the Payment Component: `npm i`.**
Every example in NMI's own docs — the overview page, the frontend integration
guide, the quick-start recipe — installs `@nmipayments/nmi-pay(-react)` and
consumes it as `import { mountNmiPayments } from '@nmipayments/nmi-pay'`. There
is no documented `<script src>` or CDN form for it, unlike Collect.js, which
NMI documents natively as a plain script tag (`data-tokenization-key` on the
tag itself, no import, no build step).

**This theme's build has no bundler.** `build/build-assets.mjs` copies
`theme/js/*.js` verbatim and content-hashes the result; it resolves no bare
module specifier. A bare `import 'from @nmipayments/nmi-pay'` has nothing to
resolve against here — the Payment Component's one documented integration path
does not fit this build as it stands.

**The package does ship a browser bundle, but NMI doesn't document or support
it as an integration path.** `@nmipayments/nmi-pay`'s `dist/` directory
contains a prebuilt `nmi-payments-cdn.iife.js` (~146 KB) that, loaded via a
plain `<script>` tag, defines `window.mountNmiPayments` /
`window.mountNmiThreeDSecure` globally and bundles its own gateway script, so
no second tag is needed. That would route around the bundler gap. It is not
mentioned anywhere in NMI's docs, has not been exercised in a real browser by
anyone on this integration, and using it means vendoring a third-party
compiled bundle (including its own Svelte runtime) into this repository by
hand, with nothing in `package.json` or the build pipeline tracking which
version it came from or flagging that it has gone stale.

**Collect.js is already proven here.** It is NMI's own long-documented,
NMI-hosted script, it fits this build with no changes to the pipeline, and a
full order through it — tokenize, submit, vault, a genuine sandbox
approval — has been run end to end against the live NMI sandbox.

NMI's own guidance to prefer the Payment Component for *new* integrations is
real, but it does not resolve the delivery-mechanism gap above: the
self-hosted bundle is the only path that fits this build at all, and it is
unverified.

---

## Moving to the Payment Component later

If the vendored bundle is ever adopted, in order:

1. **Verify the bundle in a real browser first, outside this checkout.** Serve
   `dist/nmi-payments-cdn.iife.js` from a throwaway page, mount it with
   `mountNmiPayments`, confirm it tokenizes a card and that `onPay`/`onChange`
   fire as documented for the npm version. Nothing below is worth doing until
   this holds.
2. **Decide how the vendored file is sourced and tracked.** `npm pack
   @nmipayments/nmi-pay` (or install it in a scratch project) to get
   `dist/nmi-payments-cdn.iife.js`, copy it into `theme/js/vendor/`, and record
   the package version it came from somewhere checked in (a comment at the top
   of the file, or a small `VERSION` note next to it) — there is nothing
   automated to notice a stale copy otherwise.
3. **Replace the static card-field markup in `checkout.twig`.** The Payment
   Component renders its own fields into a mount point; it does not attach to
   pre-existing `#ccnumber`/`#ccexp`/`#cvv` divs the way Collect.js does. Those
   placeholders and the NMI-specific script-tag attributes come out, replaced
   by a single empty container (`<div id="payment-container">`) and a plain
   `<script src>` pointing at the vendored file.
4. **Rewrite `theme/js/payment-nmi.js`.** `CollectJS.configure({...})` becomes
   `mountNmiPayments('#payment-container', {...})` with an `onPay` or
   `onChange` handler in place of Collect.js's `callback`; the release/error
   wiring that drives the Pay Now button's busy state carries over in shape,
   not in API.
5. **Update `NmiAdapter::capabilities()`'s `clientConfig`.** Drop
   `'script' => self::COLLECT_JS` — the gateway script is bundled into the
   vendored file, so nothing fetches it separately — and keep `public_key`.
6. **Re-run the full live-sandbox check Collect.js already passed:** tokenize
   a real card, submit, confirm a vaulted approval, the same way this document
   records Collect.js having done it.
7. **Decide 3D Secure scope.** The Payment Component has a paired
   `NmiThreeDSecure` component; Collect.js's integration here does not use
   3DS. Treat that as a separate, explicit decision rather than something the
   migration implies.
8. **Update this document and `docs/INTEGRATION-NOTES.md`** once the above is
   confirmed, the same way every other provider divergence here is recorded.
