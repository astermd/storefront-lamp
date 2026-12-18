/**
 * NMI's Payment Component on the checkout page, trialled self-hosted
 * (docs/NMI-FRONTEND-SDK.md). Loaded only when the channel's payment provider
 * is NMI (pages/checkout.twig), after the vendored widget script and after
 * checkout.js.
 *
 * One job, and it never touches a card number: the widget mounts its own
 * fields into `#payment-provider-surface` and hands back a one-time
 * `payment_token` through `onChange` as the buyer types, which goes into the
 * form's `payment_token` field. Every other check -- contact details,
 * consents, the state the order ships to -- is still the server's.
 *
 * Unlike Collect.js's file, this one does listen for the form's `submit`
 * event, the way Stripe's does: the widget is mounted with `onChange`
 * instead of `onPay` so it renders no pay button of its own, leaving this
 * theme's single Pay Now button in charge of every provider. Because the
 * token is already current by the time Pay Now is clicked -- `onChange` fires
 * on every keystroke, not once at submission -- there is no async step to
 * wait for here: the only thing this listener does is refuse a submit with
 * no token yet and hand busy state back, same as an incomplete native card
 * field would.
 *
 * No amount or currency is told to the widget: a plain card token is
 * amount-agnostic here (unlike Stripe's deferred-intent Elements, which must
 * know the amount to build the PaymentIntent in-browser) -- the charge
 * itself happens server-side against whatever total the order actually
 * prices. `data-amount`/`data-currency`/`data-settlement` on the surface are
 * for Stripe's benefit and unused here; `data-challenge` is never rendered
 * for this provider, since NMI's adapter declares no client action support.
 */
(function () {
  'use strict';

  var surface = document.getElementById('payment-provider-surface');
  if (!surface || surface.getAttribute('data-provider') !== 'nmi') return;

  var form = document.querySelector('form[data-checkout-form]');
  var tokenField = form && form.querySelector('[data-payment-token]');
  var errorBox = form && form.querySelector('[data-payment-error]');
  var pay = form && form.querySelector('[data-checkout-submit]');
  if (!form || !tokenField) return;

  function showError(message) {
    if (!errorBox) return;
    errorBox.textContent = message || 'We could not read your card details. Please check them and try again.';
    errorBox.classList.remove('hidden');
  }

  function clearError() {
    if (!errorBox) return;
    errorBox.textContent = '';
    errorBox.classList.add('hidden');
  }

  // Hands Pay Now back to the buyer (checkout.js owns the busy state).
  function release() {
    form.dispatchEvent(new CustomEvent('checkout:release'));
  }

  if (typeof window.mountNmiPayments !== 'function') {
    showError('The secure card form could not load. Please refresh the page and try again.');
    return;
  }

  var config = {};
  try {
    config = JSON.parse(surface.getAttribute('data-client-config') || '{}');
  } catch (e) {
    config = {};
  }

  var complete = false;

  window.mountNmiPayments(surface, {
    tokenizationKey: config.public_key || '',
    paymentMethods: ['card'],
    onChange: function (data) {
      complete = !!(data && data.complete);
      tokenField.value = complete ? data.token : '';
      if (complete) clearError();
    },
  });

  form.addEventListener('submit', function (event) {
    // Only Pay Now places the order; a sub-action posts untouched.
    if (!pay || event.submitter !== pay) return;

    if (!complete || !tokenField.value) {
      event.preventDefault();
      showError('Please complete your card details.');
      release();
    }
  });

  // A page restored from the back/forward cache must not post a token that
  // was already used.
  window.addEventListener('pageshow', function () {
    tokenField.value = '';
  });
})();
