# VoiceHost Stripe for OpenCart 3

Modernisation candidate (2.0.0). Targets OpenCart 3.0.5.0 and PHP 8.4 with MySQL/MariaDB. **Do not enable live payments until the staging checklist passes.** The original module remains on main until the review branch is merged.

## Build and install

Requirements: PHP 8.4 CLI with curl, mbstring and JSON, Composer 2, zip/unzip. From the repository root:

```sh
bash scripts/build.sh
```

GitHub Actions also builds and uploads the installer as an artifact on branch pushes. The output is `dist/stripe.ocmod.zip`, including the official Stripe PHP SDK pinned to 22.1.0 (SDK supplies its API version). The GitHub source ZIP is NOT an installer. No Composer is needed on the production server. The installer has an upload/ root; no OCMOD XML is needed for this standalone extension.

1. Back up the database, installed extension and OpenCart storage. Reconcile outstanding legacy Stripe orders in the dashboard before upgrade; the old module did not maintain a reliable payment ledger.
2. Disable Stripe in OpenCart and deploy on staging first. Install the new archive through Extensions > Installer. If overwriting is blocked, deploy the archive's upload/ contents using an administrator account, preserving configuration and file ownership. Do not uninstall/reinstall simply to upgrade.
3. Existing installs: edit and save Stripe settings once to create the prefixed stripe_payment table. New installs: install from Extensions > Extensions > Payments first. The DB account needs CREATE permission for migration. Do not drop this table; it contains payment reconciliation records.
4. Refresh Modifications and theme caches. Ensure no old modification overrides catalog/controller/extension/payment/stripe.php or the payment Twig. Remove any custom theme Stripe template override or update it. Leave other extensions untouched. The legacy SDK may remain on disk but is not loaded by this module.
5. Configure test publishable/secret keys and test webhook signing secret. In Stripe test mode register an HTTPS webhook destination:
   `https://store.voicehost.io/index.php?route=extension/payment/stripe/webhook`
   Subscribe to payment_intent.succeeded (snapshot event). Use the endpoint's whsec_ secret, not the API secret. Use a separate live endpoint/secret in live mode (same route is supported). For other store domains use the actual HTTPS store URL.
6. Select the successful order status appropriate to stock/fulfilment, enable Stripe in test mode, save. Preserve live/test keys and legacy settings; the failed order status is retained for compatibility but is no longer applied for a retryable decline.
7. Complete the staging checklist below. Configure and test live endpoint independently before enabling live mode.

The browser uses Stripe Payment Element, automatic card confirmation with SCA, and server-owned order mapping. Only card payment methods are explicitly enabled, so redirect-only methods cannot cause the original missing-return-url error. Stripe.js uses a return route which verifies server-side status. Apple Pay and Google Pay can appear as card wallets subject to account settings, registered payment-method domains, HTTPS, country/currency and browser/device eligibility. Register each actual checkout hostname with Stripe; test both direct and proxied storefronts. Link and additional payment types are not explicitly enabled in this release; evaluate separately after confirming card processing. No raw card data is handled by OpenCart.

## Integrity and recovery

One intent per OpenCart order; a persisted random idempotency key is used for creation and retries. Payment amount, currency, order/store metadata, intent ID, environment and received amount are validated against the ledger and current order. Browser does not supply the intent ID. MySQL advisory locks serialize webhook and browser reconciliation; the order history records a unique payment comment. A crash during OpenCart order-history/stock/email processing fails closed: if the history comment exists, mark paid; otherwise the row requires manual review. This is not an exactly-once guarantee across all OpenCart side effects. Do not delete rows, reset status, switch modes or re-create orders to retry an ambiguous charge. The ledger remains on uninstall. A new OpenCart order has a new intent; abandon/cancel old checkouts carefully.

Check Stripe Dashboard and order history for any captured payment that is not fulfilled. Search OpenCart error log for VoiceHost Stripe and inspect ledger rows in state applying/review, or creating with no intent. Compare the Stripe transaction with the order and repair manually after confirming stock/history effects. Signed webhooks retry HTTP 503 responses. Unknown events for unrelated apps are acknowledged; matching unresolved creation is retried. Never log webhook payloads or client secrets. Stripe's return URL may contain a client secret: redact query strings for that route in access logs and avoid external analytics on the return route.

## Staging checklist (not yet executed against a real store)

- PHP 8.4 lint, Composer audit, amount unit checks, installer contents.
- Fresh install and upgrade with existing keys; check the stripe_payment table and theme fallback.
- GBP 54.00 order creates a 5400 GBP intent; test normal card 4242 4242 4242 4242, SCA card 4000 0025 0000 3155 and declined card 4000 0000 0000 0002, future expiry and dummy CVC in test mode only.
- Decline then retry the same order: one intent, no duplicate payment. Double click and concurrent prepare requests: one intent. Browser reload while checkout still references same order: same intent. New checkout order: distinct intent, check original before retry.
- Close browser after payment; webhook records order history exactly once. Resend signed event; no duplicate history/stock/email. Invalid signature and mismatched environment rejected. Unrelated intent ignored. Wrong amount, changed order, or preexisting order status must not fulfil.
- Simulate webhook/network failure and verify delivery retries; simulate a crash during fulfilment and reconcile manually.
- Inspect payment panel and errors on Modaz desktop/mobile Safari/Chrome/Edge, check accessibility and proxy origins, wallet domains and CSP. Confirm no client secret in logs.
- Verify order email, stock decrement, success URL, fraud status handling and both guest and authenticated customers.
- Review refunds, chargebacks, reconciliation and abandoned payments operationally in Stripe Dashboard (automated refund/dispute sync is not included).

## Rollback

Disable the payment method first, reconcile any pending/paid new intents, then restore the old files only if safe. Preserve the ledger and endpoint until outstanding payments are resolved; never replace it with an older DB snapshot after accepting new payments. The original legacy extension has known payment-validation deficiencies and should not be re-enabled for live payments.
