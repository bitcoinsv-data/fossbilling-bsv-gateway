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

1. Use a wallet that you use only for this store. Do not use its Receive tab and do not give its addresses to anyone. The gateway hands them out to invoices, and money sent to them for other reasons can be counted as an invoice payment.
2. Copy the account xpub of the wallet. In Test Mode, copy a tpub. Never paste a seed phrase or a private key.
3. Raise the gap limit of the wallet. Wallets watch only a limited number of unused addresses ahead, often 20. Set the limit above the number of invoices that may stay unpaid. A customer who picks BSV and then pays another way still uses up an address. The gateway writes a warning to FOSSBilling's log when it gives out an address that is more than 20 past the last paid one.

## Install and connect FOSSBilling

1. In the admin area, open Extensions, find Bitcoin SV (BSV) and click Install. You can also copy the files of the release ZIP by hand to `library/Payment/Adapter/Bitcoinsv/` in your FOSSBilling folder.
2. In the admin area, open System, Payment Gateways, New Payment Gateway, and install Bitcoinsv.
3. Open the gateway, paste your xpub, tick Enabled and click Update Gateway.
4. Press Test setup. Setup is complete when no line has a cross. The line "Addresses" shows the first address of your wallet (m/0/0) and the address the next invoice gets. Compare them with your wallet. To check the xpub, you can also paste the first receiving address of your wallet into the field above the button.

The gateway copies its small companion module to `modules/Bitcoinsv` when you open the gateway page. Test setup activates the module if it is not active yet. The first BSV payment page does this once. If you deactivate the module later, customers see a waiting message until you activate it again. The module checks pending payments each time FOSSBilling's cron job runs, so you add no cron line of your own. It also answers the status requests of the payment page. If the copy fails, the gateway page shows the reason. Then copy the folder `module/` of this gateway to `modules/Bitcoinsv` by hand and reload the page.

## Settings

| Field | Meaning |
| --- | --- |
| Account extended public key (xpub) | From your store-only wallet. In Test Mode, a tpub. |
| Start index | First address index to use. Default 0. If the wallet already gave out addresses, enter a number above the highest one. |
| Required confirmations | 1 (default, recommended) or 0. Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged. Test setup shows this warning while the value is 0. With 0, a transaction that signals a lock time still waits for 1 confirmation. |
| Payment tolerance (%) | 0 to 5. Default 1. A payment short by up to this share counts as full payment. |
| Chain data provider | The service asked first: WhatsOnChain (default) or BananaBlocks. Test Mode always uses WhatsOnChain. |
| Ask the other providers when the first one fails | Yes (default) or No. This is the fallback. With No, only the chosen provider receives your invoice addresses. |
| Primary rate source | The service that sets the BSV price in the invoice currency: CoinGecko (default, any currency), BananaBlocks (USD, EUR, GBP, CAD, AUD, JPY, CNY) or WhatsOnChain (USD only). |
| Fallback rate source | None (default), or one of the same three. It is used only when the primary source gives no price. |
| WhatsOnChain API key | Optional. Sent only to WhatsOnChain. A key that starts with `testnet_` is used only in Test Mode. |
| BananaBlocks API key | Optional. Sent only to BananaBlocks. |
| Bitails API key | Optional. Sent only to Bitails. |

FOSSBilling keeps a saved key when its field is left blank. To remove a key, enter `none`.

With the fallback on, the providers are asked in this order: the one you chose, the other of WhatsOnChain and BananaBlocks, then Bitails. Bitails reports only confirmed payments. When only Bitails answers, a confirmed payment can still settle the invoice, and the payment page says that checking is delayed.

The rate sources follow the Rates page of BTCPay Server: a primary source, and a fallback that is used only when the primary source gives no price. A source that does not have the currency of the invoice is skipped. When no source gives a price, the payment page waits and shows no address. Installs that saved no rate settings use CoinGecko and no fallback.

## Update

Replace the files in `library/Payment/Adapter/Bitcoinsv/` with the files of the new release. Settings and payment records are kept. The gateway updates its module and its tables by itself, at the latest when the next payment page opens.

## Uninstall

1. Disable the gateway and wait until no BSV transaction has the status Received.
2. Delete the gateway on the Payment Gateways page.
3. Delete the folder `library/Payment/Adapter/Bitcoinsv/`.

Removing the gateway does not remove the companion module. To remove it too, deactivate it under Extensions, then uninstall it. Do not delete the gateway folder while the gateway still exists. Otherwise FOSSBilling cannot show payment methods in the admin area or on invoices. The tables `bsv_gateway_invoice` and `bsv_gateway_output` are kept, because they hold payment records. Drop them by hand if you do not need the records.

## Optional testing

Test Mode gives invoices testnet addresses and needs a tpub. Use it on a copy of the gateway (the Copy button on the Payment Gateways page) or on a test install, not on the gateway your customers use. Live and test addresses are kept apart, so an invoice that already has a live address keeps it.

## How payments are recorded

- Paid in time: the BSV amount is fixed when the payment page first shows the address, and is valid for 15 minutes. A payment seen in time, with the confirmations you set, marks the invoice paid and credits the invoice total.
- Overpaid: the invoice is paid and the client is credited the invoice total only. The transaction note lists what was received. The row is flagged Paid over, as in BTCPay Server, and the note and the staff alert say how many satoshis (and what value) came in above the amount due, so that you can refund the extra from your wallet.
- Lock time: with 0 confirmations, a payment whose transaction has a lock time and an input sequence below 0xFFFFFFFF is not counted until it has 1 confirmation. This follows BTCPay Server, which waits for 1 confirmation when a payment signals RBF. A provider answer that does not carry the lock time and the input sequences counts as signalling a lock time.
- Six confirmations: after an invoice is marked paid, the gateway keeps reading the payment transactions on each check until every payment has 6 confirmations, as BitPay does, and records when that happened.
- Invalid payment: if a payment that settled an invoice is no longer on the chain, the gateway asks every provider for the transaction by its id, the one that stopped listing it included. The payment is flagged invalid, as BTCPay Server does, only when no provider has it and at least one other provider answered that it does not. If the others cannot answer, nothing happens and the check is repeated. This applies until the payment has 6 confirmations. Payments that did not settle an invoice stop counting after a short time without this lookup. The transaction and the invoice get the note "Payment invalid: transaction <txid> is no longer on the chain. Verify it before delivering, or ask the customer to pay again.", the staff get an email and an admin notification, and an error line is written to FOSSBilling's log. The invoice stays paid and nothing is credited back: you decide what to do. If the transaction is found again, the flag is cleared and the log says so. The staff email uses the template `mod_bitcoinsv_payment_alert` of the companion module, which you can edit under Email templates.
- Part paid: every payment to the address is added up. The page shows how much was received and how much is still due. A total within your tolerance counts as full payment.
- Paid late, up to one day after the price expired: the payment is valued at the current exchange rate.
- Paid late, after more than a day: the money is recorded, the transaction is marked Error, and you check it by hand.
- Part payment left open for 7 days: the transaction is marked Error.
- Paid another way, or invoice closed: money that arrives is recorded and the transaction is marked Error.
- Money after the invoice was paid: for 7 days the address is checked about every 30 minutes. Extra money is recorded, the transaction is marked Error with a note, and a warning is written to the log. You then refund it or credit it by hand.
- Returning from a wallet app does not mark an invoice paid. Only the chain check does.
- An output is counted once. The database has a unique key on transaction id and output number, and settlement runs under a database lock per invoice.
- Recurring payments are not supported.

## External services

All calls come from your server. The customer's browser calls none of these services, and no personal data of the customer is sent. The QR code is made on your server.

- WhatsOnChain (api.whatsonchain.com): the gateway reads payments, transactions and the block height from it. It receives your server's IP address, the invoice addresses and transaction ids, and the WhatsOnChain API key if you set one. It is also a rate source for USD when you choose it.
- BananaBlocks (bananablocks.com): the same chain data as WhatsOnChain, when you choose it first or when the fallback is on. It receives the same data, and its own API key if you set one. It is also a rate source for USD, EUR, GBP, CAD, AUD, JPY and CNY when you choose it. For exchange rates it receives your server's IP address, the currency code of the invoice and its API key if you set one.
- Bitails (api.bitails.io): the gateway reads confirmed payments and transactions from it when the fallback is on. It receives the same data, and its own API key if you set one.
- CoinGecko (api.coingecko.com): the default source for exchange rates, and the only one for currencies other than the seven above. It receives your server's IP address and the currency code of the invoice. When CoinGecko set the price, the payment page shows "Powered by CoinGecko" under the exchange rate, with a link to coingecko.com, as CoinGecko's API terms require.

With the fallback off, only the provider you chose receives invoice addresses. When a settled payment disappears from the answers of that provider, the providers are asked for that one transaction id, never for an invoice address.

If no source has a price in the currency of an invoice, the payment page shows a waiting message and no address, and FOSSBilling's log says so once an hour. The customer can still pay with another payment method.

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
