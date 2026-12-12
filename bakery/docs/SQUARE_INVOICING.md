# Square invoicing (Billing Center)

Non-COD Ready deliveries can be billed in Square from Billing Center. COD cash stays on Route Manager.

## Env vars

Set these in Staging `.env` (sandbox) and Live `.env` (production). Never commit tokens.

| Variable | Staging | Live |
| --- | --- | --- |
| `SQUARE_ENV` or `SQUARE_ENVIRONMENT` | `sandbox` (default on Staging unless you force production) | `production` |
| `SQUARE_ACCESS_TOKEN` | Sandbox seller token | Production seller token |
| `SQUARE_LOCATION_ID` | Sandbox location | Live: Sour Flour `AWVYVDS9957DC` |
| `SQUARE_APPLICATION_ID` | optional | optional |
| `SQUARE_WEBHOOK_SIGNATURE_KEY` | from Square Developer Dashboard | same, production app |
| `SQUARE_WEBHOOK_NOTIFICATION_URL` | optional override of the public webhook URL used for signature checks | `https://bakery.sourflour.org/bake/square_webhook.php` |

Check: `php scripts/probe_square_locations.php`. It reads `.env.staging.dreamhost`, calls Square once to list locations, marks the configured `SQUARE_LOCATION_ID`, and never prints a token.

Apply schema: `php scripts/run_migrations.php` (adds `055_square_invoices`; `056_square_webhook_invoice_index` repairs tables created by the earlier runtime path; `122_square_portal_tips` records portal tips). Reversible by dropping `daily_orders.square_*`, `customers.square_customer_id`, `square_webhook_events`, and `square_portal_tips`.

## Webhook

1. Square Developer Dashboard, production or sandbox app, Webhooks.
2. URL: Staging `https://staging.sourflour.org/square_webhook.php` (confirm BASE_URL). Live `https://bakery.sourflour.org/bake/square_webhook.php`.
3. Events. Subscribe to all eight; one webhook URL serves them all.
   - Invoices: `invoice.published`, `invoice.updated`, `invoice.payment_made`, `invoice.canceled`.
   - Payments and refunds: `payment.created`, `payment.updated`, `refund.created`, `refund.updated`. These mark SF Baker offerings, starter jars, and portal tips paid, failed, or refunded. Without them a paid class never unlocks and a tip stays pending.
4. Paste the signature key into `SQUARE_WEBHOOK_SIGNATURE_KEY`.
5. New root PHP files can 404 on Staging if the deploy manifest missed them. This PR adds `square_webhook.php` and `billing_api.php` to `scripts/deploy_manifest.ps1`. Confirm the file is on the host after sync.

If the webhook is delayed, use **Refresh Square status** on the invoice detail (poll fallback).

Routing in `square_webhook.php`: `invoice.*` events go to the invoice handler. Every other event goes first to portal tips (`bakery_portal_tip_handle_webhook`), which claims only an event whose order or payment id matches a recorded tip. Anything it does not claim goes to education purchases (`bakery_sfb_handle_education_webhook`). There is no poll fallback for tips or education purchases.

## Portal tips

The customer portal's $1 tip opens a Square quick-pay link. `square_portal_tips` keeps one row per link: pending when the link is made, then paid, failed, canceled, or refunded from the webhook. Status only moves forward. Billing Center's customer account shows **Portal tips paid** for the period when there are any. Tips never touch an invoice, a statement, or COD.

## Billing Center use

1. Filter Collection = Invoice (non-COD).
2. Open a Ready / already invoiced confirmed delivery.
3. Optional: Test recipient for this send only (example `danny@sourflour.org`). Leave empty to use the customer billing email.
4. Optional: Create draft only.
5. Send Square invoice. Pay page should offer card, Cash App Pay, and bank ACH.
6. OS stores Square invoice id, order id, public URL, and status.
7. Second click reuses the stored Square invoice. It does not create another one.
8. Missing customer email blocks publish with a visible error unless a test recipient is set.
9. COD rows show a note and no Square send button. The API also rejects COD.

Portal **Send invoice** (MAIL_DRIVER=log) is unchanged. Square email is sent by Square, not OS SMTP.

## Zazie / Aug 12 Ready invoice (pilot)

- OS `customer_id=24` (Zazie, 941 Cole St). Observed snapshot prices: Dinner Roll $0.50, Pan de Mie $4.50.
- Ready example: `INV-20260812-02183` Wednesday $96 (192 rolls).
- OS has no email on Zazie. Real contacts from ops: `mario@zaziesf.com`, `jen@zaziesf.com`. For a format test, use the test recipient field (`danny@sourflour.org`) rather than writing a fake email onto the customer.
- Prefer Staging sandbox first. Production Square was already proven manually (invoice #000384). Do not auto-email every Ready invoice.

## Payment methods

Create payload turns on `card`, `cash_app_pay`, and `bank_account`. Gift card and BNPL stay off.
