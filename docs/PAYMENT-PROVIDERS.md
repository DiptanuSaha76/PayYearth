# Payment providers and verification assurance

PayYearth never receives or holds money. Customers pay the merchant's own UPI account or the merchant's own payment-gateway account; PayYearth's job is to **detect** that a payment happened and tell the merchant. How trustworthy that detection is depends on the provider, so every paid order now records it.

## Providers at a glance

| Provider key | Checkout | How payment is detected | Assurance | Production use |
|---|---|---|---|---|
| `paytm_pg` | Paytm PG hosted checkout | Official Paytm PG status API; requests signed with the merchant key and response checksums validated | `provider_official` | Recommended |
| `phonepe_pg` | PhonePe PG hosted checkout (Standard Checkout v2) | Official PhonePe status API with OAuth client credentials | `provider_official` | Recommended |
| `paytm_business` | PayYearth UPI QR (Paytm Business VPA) | Polls Paytm's undocumented `merchant-status/getTxnStatus` web endpoint | `provider_unofficial` | **Disabled by default.** Experimental only |
| `manual` | PayYearth UPI QR (any VPA) | Customer submits the 12-digit UTR; merchant confirms against the bank statement | `manual_review` | Supported; merchant is responsible for checking credits |

Admin overrides are recorded as `admin_override` and Sandbox simulations as `sandbox`.

## `verification_assurance` in the API and webhooks

Every order returned by `GET /api/v1/orders/{id}`, `POST /api/v1/orders` and every webhook payload now includes:

```json
"verified_by": "provider",
"verification_assurance": "provider_official"
```

| Value | Meaning |
|---|---|
| `null` | Order is not paid |
| `provider_official` | Confirmed by an official, authenticated payment-gateway API |
| `provider_unofficial` | Detected through the unofficial Paytm for Business endpoint — **not bank-verified** |
| `manual_review` | A merchant user approved a customer-submitted UTR after checking their bank |
| `admin_override` | A platform administrator marked the order paid with an audited reason |
| `sandbox` | TEST simulation; never real money |

Merchants can use this field to hold fulfilment of high-value orders unless the assurance is `provider_official`. The order page in the dashboard shows a warning for `provider_unofficial` payments.

## Paytm for Business — limitations (read before enabling)

The `paytm_business` integration is preserved from the original codebase for operators who need it, but it is **unofficial and experimental**:

1. **Undocumented endpoint.** It calls `https://securegw.paytm.in/merchant-status/getTxnStatus` (configurable via `PAYTM_STATUS_URL`). Paytm does not document it for this use, offers no SLA, and can change or block it without notice. When that happens, orders simply stay pending — they are never wrongly marked paid — but automatic confirmation stops.
2. **No cryptographic verification.** Responses are not signed and no checksum is validated. PayYearth relies on TLS to Paytm plus its own checks: the order ID must match, the amount must match to the paisa, currency must be INR, a bank/transaction reference and a valid timestamp must be present, and the evidence must fall inside the order's window.
3. **No secret credential.** The request is keyed only by the merchant's MID and the PayYearth order number (passed as `tr` in the UPI link). The MID is not a secret.
4. **Not bank-verified.** A `TXN_SUCCESS` from this endpoint is Paytm's view of the QR transaction, not a statement from the merchant's bank. Paid orders are therefore labelled `provider_unofficial`.
5. **Depends on the UPI app passing `tr`.** Detection works only when the customer's UPI app carries the transaction reference through to Paytm.

### What this integration is — and is not

PayYearth's `paytm_business` provider is a **MID + order-status lookup only**: the merchant enters their Paytm Business MID, PayYearth puts its order number in the UPI link's `tr` field, and it later asks the status endpoint “did order X for MID Y succeed, and for how much?”.

It is **not** a Paytm for Business / UMP dashboard login. PayYearth does not:

- scan or display a Paytm QR code to sign in to the merchant's Paytm Business account,
- create, store or refresh Paytm web-session cookies or tokens,
- read the merchant's Paytm transaction list, settlements or bank statement,
- call any private or session-authenticated Paytm API.

Tools that “log in” to Paytm Business by scanning a QR and then reading the merchant panel depend on private, session-based interfaces that Paytm does not offer to third parties. PayYearth deliberately does not implement that mechanism, and no setting in the dashboard activates or simulates such a session.

To enable it anyway, set `GATEWAY_ENABLE_PAYTM_BUSINESS=true` in `.env` and run `php artisan config:cache`. When disabled: new Paytm Business accounts cannot be added, existing accounts and their encrypted credentials are preserved, automatic account rotation skips them, and status checks return pending without marking anything paid.

**For commercial volumes use `paytm_pg` or `phonepe_pg`.** Personal savings-account VPAs may also be subject to bank velocity limits and policy blocks; PayYearth does not verify VPA ownership or account type.

## Credentials required for the official gateways

| Provider | What you need | Where it is stored |
|---|---|---|
| Paytm PG | MID, merchant key, website name; sandbox and production credentials are separate | Encrypted (`APP_KEY`) in `payment_accounts.credentials` |
| PhonePe PG | Client ID, client secret, client version; sandbox and production credentials are separate | Encrypted (`APP_KEY`) in `payment_accounts.credentials` |

These integrations are implemented against the providers' public API specifications and covered by automated tests with mocked responses. They have **not** been exercised against live provider accounts as part of this codebase; before accepting live payments, complete each provider's sandbox certification and test real low-value payments end to end.

## Sandbox mode

Sandbox API keys (`test_key_…` / `test_sec_…`) create TEST orders with an internal simulator. They never contact Paytm, PhonePe or a bank, never count towards live totals, and are signed with a separate Sandbox webhook secret.
