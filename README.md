# Blokbay – Decentralized Crypto Payment Gateway for WHMCS (USDT, USDC)

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

**Page, setup guide and FAQ:** [https://blokbay.com/crypto-payment-gateway/whmcs](https://blokbay.com/crypto-payment-gateway/whmcs) · **Download:** [latest release](https://github.com/blokbay/whmcs-crypto-payments/releases/latest)

**Blokbay Crypto Payment Gateway for WHMCS** is a payment gateway module that lets hosting, VPS, VPN and domain businesses accept crypto payments on WHMCS invoices. Clients pay in USDT, USDC, Bitcoin (BTC), Ethereum (ETH) or Solana (SOL) from their own wallet, and the money lands directly in your wallet: Blokbay never holds it. The fee is a fixed 1% per payment, and opening an account takes an email and a wallet, with no documents to upload.

![Blokbay](modules/gateways/blokbay/logo.png)

## Why hosting businesses use it

- **Immediate settlement in your wallet.** Each payment is split on-chain by a smart contract at the moment the client pays: you receive 99%, with no payout schedule and no balance waiting to be withdrawn.
- **Non-custodial.** Funds never pass through a Blokbay account, so there is nothing to freeze or hold back.
- **No documents to open an account.** Sign up with an email and the wallet that receives the money. You remain responsible for your own obligations towards your clients.
- **1% fixed per payment.** No monthly fee, no setup fee.
- **Invoices in your currency.** USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD or AED; the client pays the equivalent in crypto at the current rate.

## Test mode

In the Blokbay dashboard ([Payments on your site](https://blokbay.com/dashboard/gateway)) turn on Test mode. It is off by default and turns off on its own after 24 hours. While it is on, the payments your site creates are test payments: the payment page says TEST, shows no address or QR code and has a "Simulate payment" button, which sends your site the usual payment.paid webhook with "test": true. No money moves and no fee is charged.

Warning: while test mode is on, real orders on your site can also be marked as paid without any payment. Turn it off before you go back to real sales.

A real payment of 1 USD with USDC on Polygon or Base also stays available, for a few cents of network fee.

## Facts

| | |
|---|---|
| Module type | WHMCS third party gateway (redirect to the Blokbay payment page) |
| Files | `modules/gateways/blokbay.php`, `modules/gateways/callback/blokbay.php`, `modules/gateways/blokbay/` |
| Coins | USDT, USDC, ETH, BTC, SOL (the client picks one on the payment page) |
| Invoice currencies | USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD, AED |
| Fee | 1% per payment, taken by the contract; you receive 99% |
| Custody | None: funds go from the client's wallet to yours |
| Payment confirmation | Signed webhook (HMAC-SHA256), payment read again from the Blokbay API, `addInvoicePayment` with the Blokbay payment id as transaction id |
| Client languages | English, Italian, French, German, Spanish, Portuguese, Russian, Chinese, Japanese, Hindi, Korean, Turkish, Indonesian, Arabic, Vietnamese, Polish |
| Tested with | A simulated WHMCS environment (local harness of the WHMCS functions used); a test on a live installation is in progress |
| Requirements | WHMCS 8.x, PHP 8.1 or later with cURL, a Blokbay account |
| License | MIT |
| Version | 1.0.0 (December 2026) |

## Installation

1. Download `blokbay-whmcs-<version>.zip` and extract it.
2. Upload the `modules` folder to the root of your WHMCS installation. It adds `modules/gateways/blokbay.php`, `modules/gateways/callback/blokbay.php` and `modules/gateways/blokbay/`.
3. In WHMCS open **Configuration > System Settings > Payment Gateways**, choose **All Payment Gateways** and activate **Blokbay Crypto Payments (USDC, USDT, BTC, ETH, SOL)**.

## Configuration

In your Blokbay dashboard, section **Payments from your site**:

1. Copy the **secret key** (`sk_live_...`) and paste it in the module settings.
2. Set the **webhook URL** to `https://<your WHMCS address>/modules/gateways/callback/blokbay.php`.
3. Copy the **webhook signing secret** (`whsec_...`) and paste it in the module settings.
4. Optional: paste the **public key** (`pk_live_...`); webhooks from any other Blokbay account are then refused.

Leave **API address** empty. To try it, create the 1 $ test payment from the same dashboard section: it is a real payment that costs a few cents of network fee on Polygon or Base.

If your clients are billed in a currency that Blokbay does not accept, set **Convert To For Processing** to USD (or another accepted currency): the payment is created in that currency and recorded on the invoice in the client's currency with your WHMCS exchange rates.

## How it works

1. The invoice shows a **Pay with crypto** button. Opening an invoice does not call the Blokbay API: the button carries a token signed with your secret key (invoice, amount, currency, day).
2. When the client presses it, the callback file creates the payment with `POST /api/v1/payments` (amount and currency of the invoice, reference `whmcs:<site>:<invoice id>`, `Idempotency-Key`) and redirects the client to the Blokbay payment page. A double click reuses the same payment.
3. The client pays from their wallet. Blokbay sends a signed `payment.paid` webhook. The callback checks the `Blokbay-Signature` header (`t=<unix>,v1=<HMAC-SHA256 of "<t>.<body>">`, 5 minutes tolerance), reads the payment again with `GET /api/v1/payments/<id>`, checks reference, currency and amount, writes the Gateway Log (`logTransaction`) and calls `addInvoicePayment`. `checkCbTransID` makes sure the same payment is never recorded twice.
4. The client comes back to the callback with `?blokbay_payment=<id>`: the same checks run (so the invoice is paid even if the webhook is late), then the client lands on the invoice.

Wrong signatures answer 401 and an unreachable API answers 503, so Blokbay delivers the webhook again later (after 1 min, 5 min, 30 min, then 2, 6, 12, 24 and 24 hours).

## Frequently asked questions

**How do I accept USDT on WHMCS?**
Install this module, paste your Blokbay keys and webhook secret, and activate it. Your clients see "Pay with crypto" on every unpaid invoice and can pay in USDT, USDC, BTC, ETH or SOL.

**Does Blokbay hold my money?**
No. The payment goes from the client's wallet to yours through the Blokbay contract, which keeps 1% and sends you 99% in the same transaction.

**Do I need to send documents to open an account?**
No. You open the account with an email and the wallet that receives the payments.

**What happens if the client pays after the invoice changed?**
The module records the amount actually paid in the invoice currency. If the invoice was already paid in another way, the payment is not applied again and the Gateway Log tells you to add it as credit.

**Can I use it for recurring hosting invoices?**
Yes, every invoice WHMCS generates can be paid with this module. Payments are one-time: clients pay each invoice from their wallet; there is no automatic charge.

**Are refunds supported from WHMCS?**
No. Crypto payments are final; a refund is a new transfer from your wallet to the client.

## Limits

- One-time payments only (no stored payment method, no automatic recurring charge, no refunds from WHMCS).
- Invoices in currencies other than the ten above need **Convert To For Processing**.
- Tested with a simulated WHMCS environment: a local harness that reproduces the WHMCS functions used by the module (`getGatewayVariables`, `checkCbInvoiceID`, `checkCbTransID`, `logTransaction`, `addInvoicePayment`, `localAPI` GetInvoice, GetClientsDetails, GetCurrencies). A test on a live WHMCS installation is in progress.

## Links

- WHMCS module page: https://blokbay.com/crypto-payment-gateway/whmcs
- Blokbay crypto payment gateway: https://blokbay.com/crypto-payment-gateway
- API reference: https://blokbay.com/docs/api
- Support: mail@blokbay.com

## License

MIT. See [LICENSE](LICENSE).
