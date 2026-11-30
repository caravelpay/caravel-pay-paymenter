# Caravel Pay for Paymenter

- Docs: <https://caravelpay.app/docs/integrations#paymenter>
- Download and checksums: <https://caravelpay.app/plugins/#paymenter>
- Status: beta. It passes our tests against a stand-in of the platform and has not yet run on a production install. Tell us if anything looks off.
- Questions: [hello@caravelpay.app](mailto:hello@caravelpay.app)

A gateway extension for **Paymenter 1.x**. Clients pay invoices by card, Apple Pay, Google Pay or USDC on the hosted checkout. Each payment goes to your own Polygon wallet, minus the 2% Caravel fee, in the token the buyer paid with (card payments arrive as USDC). The Caravel Pay PHP SDK is bundled.

## Install

1. Download `caravel-pay-paymenter.zip`. It contains one folder, `CaravelPay/`.
2. Put that folder in `extensions/Gateways/` of your Paymenter installation, giving `extensions/Gateways/CaravelPay/CaravelPay.php`. If your Paymenter version can upload extensions from the admin area, you can upload the zip there instead.
3. In the admin area, add a gateway and choose **Caravel Pay**. Paste your **Payout wallet (Polygon)**, optionally a contact email, and save.

Saving connects Paymenter to Caravel Pay (`POST /v1/connect` with your app URL and wallet). If that fails, the reason is in the Laravel log (`storage/logs`), and the extension tries again on the first payment. Credentials are stored encrypted with Laravel's `encrypt()` in `caravelpay_*` tables.

### Requirements

- Invoices in **US dollars** are charged as they are. Invoices in EUR, GBP, CAD, AUD, SEK, NOK, DKK, CHF, PLN, CZK, JPY and other supported currencies are converted to US dollars when the client pays; the hosted checkout shows both prices. Caravel Pay is not offered for other currencies.
- `APP_URL` set to your public **HTTPS** address. The webhook route `POST /extensions/caravelpay/webhook` must be reachable from the internet.

## How invoices update

The client picks Caravel Pay on an invoice and is redirected to the hosted checkout; a second click reuses the open one. Webhooks are verified, the checkout is **re-fetched** from the API, and then:

| Checkout | Paymenter |
|---|---|
| `paid` | `ExtensionHelper::addPayment()` with the remaining amount, the 2% Caravel fee and the payout tx hash as the transaction id. A repeat with the same tx hash updates the same transaction instead of adding one |
| `underpaid` / `review` | Not paid. Logged as a warning with how much arrived |
| `expired` | Logged. The client can pay again for a new checkout |

Failed deliveries answer `401` or `503`, and Caravel Pay retries them for up to 24 hours. Recurring invoices are paid one by one; there are no automatic charges.

## Test mode

From version 1.2.3: turn on **Test mode** to create test checkouts with no real payment. The payment page shows a test panel instead of payment options (pay in full, pay part, pay after expiry, let it expire), and the same signed webhooks arrive, marked as test. A test checkout never marks an order or invoice paid: it is noted "TEST — not paid". While test mode is on, only staff accounts (users with a role) see Caravel Pay. Turn it off before taking real payments. See https://caravelpay.app/docs/test-mode

## Switching from PayGate

PayGate's Paymenter gateway can stay installed while you switch. Add the Caravel Pay gateway with the same Polygon wallet, then disable PayGate once its open invoices are settled. There is no tolerance setting: a short payment is `underpaid` and never marks the invoice paid.

## Notes

- **Changing your wallet:** edit the gateway and save. New keys are created. Checkouts already started finish on the old wallet, and their webhooks still verify for 7 days.
- **Who pays the fees:** the gateway's **Who pays the fees** setting. *Seller pays everything* (default): your client pays the invoice total and both fees come off what you receive. *Split: buyer pays the card fee*: the card provider adds its fee to your client's total and you pay the 2% Caravel fee. *Buyer pays everything*: the 2% Caravel fee is added to your client's total as well, so you receive the full invoice total. Clients see a line about it before they pay. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules first.
- **Staging:** set `services.caravelpay.api_base` in `config/services.php` to use another API host.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-paymenter/releases/latest): `caravel-pay-paymenter.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#paymenter>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/integrations#paymenter>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

MIT. See `LICENSE`.
