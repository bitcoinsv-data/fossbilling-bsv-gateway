# Bitcoin SV (BSV) payment gateway for FOSSBilling

This gateway lets customers pay FOSSBilling invoices with Bitcoin SV (BSV). The money goes to addresses of your own wallet. The gateway never holds funds and needs no private key.

Each invoice gets its own address. The address comes from the account extended public key (xpub) of your wallet. Your server checks each invoice address through public blockchain data services and marks the invoice paid when enough BSV has arrived, with the confirmations you set.

## Requirements

- FOSSBilling 0.8.9 or a later 0.8.x release, with its cron job running as FOSSBilling's install guide sets up
- PHP 8.3 or newer with the `gmp` extension
- A wallet that shows its account xpub and lets you raise its gap limit
- A web server user that can write to the `modules/` folder of FOSSBilling

Tested on FOSSBilling 0.8.9 with PHP 8.3 and MySQL 8.4.

## Prepare your wallet

1. Enter the xPub of your wallet. Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.
2. Raise the gap limit of your wallet. Most wallets track only about 20 unused addresses. The gateway gives every invoice a new address, so after 20 unpaid invoices in a row your wallet stops showing new payments. Raising the gap limit in your wallet fixes this.

## Install and connect FOSSBilling

1. In the admin area, open Extensions, find Bitcoin SV (BSV) and click Install. You can also copy the files of the release ZIP by hand to `library/Payment/Adapter/Bitcoinsv/` in your FOSSBilling folder.
2. In the admin area, open System, Payment Gateways, New Payment Gateway, and install Bitcoinsv.
3. Open the gateway, paste your xpub, tick Enabled and click Update Gateway.
4. Press Test setup. Setup is complete when no line has a cross. To check the xpub, you can paste the first receiving address of your wallet, a sample receiving address from the same wallet, into the field above the button.

The gateway installs and activates its companion module in modules/Bitcoinsv by itself. The module checks pending payments each time FOSSBilling's cron job runs, so you add no cron line of your own. If the copy fails, the gateway page shows the reason: copy the folder module/ of this gateway to modules/Bitcoinsv by hand and reload the page.

## Settings

| Field | Meaning |
| --- | --- |
| Account extended public key (xpub) | From your wallet. Required when the gateway is enabled and Test Mode is off. |
| Test account extended public key (tpub) | Required when the gateway is enabled and Test Mode is on. |
| Policy Speed | How many confirmations a payment needs before the invoice is marked paid. High Speed: none, the invoice is marked paid as soon as the payment is seen. Medium Speed (default): 1 confirmation. Low Medium Speed: 2 confirmations. Low Speed: 6 confirmations. Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged. Test setup shows this warning while High Speed is saved. |
| Underpayment Tolerance (%) | Percentage of invoice total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount. 0 to 100. Default 0. |

## Update

Replace the files in `library/Payment/Adapter/Bitcoinsv/` with the files of the new release. Settings and payment records are kept. The gateway updates its module and its tables by itself, at the latest when the next payment page opens.

## Uninstall

1. Disable the gateway and wait until no BSV transaction has the status Received.
2. Delete the gateway on the Payment Gateways page.
3. Delete the folder `library/Payment/Adapter/Bitcoinsv/`.

Removing the gateway does not remove the companion module. To remove it too, deactivate it under Extensions, then uninstall it separately. Do not delete the gateway folder while the gateway still exists. Otherwise FOSSBilling cannot show payment methods in the admin area or on invoices. The tables `bsv_gateway_invoice` and `bsv_gateway_output` are kept, because they hold payment records. Drop them by hand if you do not need the records.

## Optional testing

Turn on Enable Test Mode only with a tpub in the test field, and leave it off with your live xpub. Invoices then get testnet addresses.

## How payments are recorded

- Paid: the BSV amount is fixed when the payment page first shows the address, rounded up to the next satoshi, and is valid for 15 minutes. The price never moves, not even after a part payment. A payment that arrives in time, with the confirmations you set, marks the invoice paid and credits the invoice total.
- Paid over: the invoice is paid and the client is credited the invoice total only. An invoice note lists what was received.
- Paid partial: every payment to the address is added up. The page shows how much was received and how much is still due, and the customer sends the rest to the same address at the same price. A total within your tolerance counts as full payment. If the price runs out while the payment is still short, the invoice stays unpaid and nothing is credited. The transaction is marked Error, the invoice gets a note and the page tells the customer to contact you.
- Paid late: a full payment that arrives after the price ran out is recorded but never pays the invoice. The transaction is marked Error and the invoice gets a note. You use Mark as Paid in FOSSBilling, or refund from your wallet.
- New price: when the price has run out and no payment has been found on the address, the page offers a new price. Pressing the button checks the address first. Once a payment is seen the price stays locked.
- Watched for 24 hours: an invoice address is checked until 24 hours after its price ran out. The address of a paid invoice is also checked until its payments have 6 confirmations, whichever comes later. Money sent after that stays in your wallet.
- Money after the invoice was paid: it is added to the client's balance with a note, and its own transaction is recorded. Money that arrives for an invoice that was canceled or closed is recorded as an Error transaction that names the invoice status. Nothing is credited.
- Dropped: a payment that is missing from two complete answers of the data services 120 seconds apart stops counting before the invoice is paid. Its transaction is marked Error, the invoice gets a note and the page tells the customer.
- Lock time: with High Speed, a payment whose transaction has a lock time and an input sequence below 0xFFFFFFFF is not counted until it has 1 confirmation. A data service answer that does not carry the lock time and the input sequences counts as signalling a lock time.
- Six confirmations: after an invoice is marked paid, the gateway keeps reading the payment transactions on each check until every payment has 6 confirmations, and records when that happened.
- Invalid: if a payment that settled an invoice is no longer on the chain, the gateway asks every data service for the transaction by its id. The payment is flagged invalid only when none has it and at least one other answered that it does not. This applies until the payment has 6 confirmations. The transaction and the invoice get the note "Payment invalid: transaction <txid> is no longer on the chain. Do not deliver until it is back on the chain.", a separate Error transaction with the amount 0 is recorded, and an error line is written to FOSSBilling's log. The invoice stays paid and nothing is credited back: you decide what to do. If the transaction is found again, the flag and the extra transaction are cleared and the log says so.
- Returning from a wallet app does not mark an invoice paid. Only the chain check does.
- Refunds are made from your own wallet. FOSSBilling's Refund button changes the records only.
- Recurring payments are not supported.

The client gets FOSSBilling's own Payment Received email when the invoice is paid. The gateway sends no email to your staff.

## External services

Payments are read from public BSV data services: WhatsOnChain, BananaBlocks and Bitails. If one does not answer, the next one in the list is asked. Prices come from CoinGecko. BananaBlocks is asked only when CoinGecko gives no price. All calls come from your server, which needs outbound HTTPS to these hosts.

When CoinGecko set the price, the payment page shows "Powered by CoinGecko" under the exchange rate, with a link to coingecko.com, as CoinGecko's API terms require.

If no source has a price in the currency of an invoice, the payment page shows no address and FOSSBilling's log says so. The customer can still pay with another payment method.

## Development

- `php tests/run.php` runs the offline tests. They need no network and no database.
- `php bin/build-zip.php` builds the release ZIP in `dist/`. It refuses text files with Windows line endings. The repository sets LF line endings in `.gitattributes`.
- The key `bsv_gateway.api_base_url` in FOSSBilling's `config.php` sends all API calls to another base URL, for example a local test server. The host of the real URL becomes the first path part.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Support

Open an issue on the GitHub page of this repository.

## License

Apache License 2.0. See [LICENSE](LICENSE).

The QR code drawing in Bitcoinsv.php follows the QR Code generator library by Project Nayuki, MIT License. Its notice is in that file.
