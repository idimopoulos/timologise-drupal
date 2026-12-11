# Timologise for Drupal

Issues Greek myDATA documents for Drupal Commerce orders through
[timologise.online](https://timologise.online).

The protocol (API client, error codes, the draft → issue → collect/retransmit
state machine, document types, VAT categories) is the shared library
[timologise/php-client](https://github.com/idimopoulos/timologise-php), which
the WordPress plugin uses too. This module is the Drupal half: configuration,
the key, storage of what was issued, the queue, and the admin screens.

## Getting started

Everything runs in ddev.

```bash
ddev start
ddev poser              # Drupal core, Commerce, the library and dev tooling
ddev symlink-project    # link this module into web/modules/custom
```

timologise/php-client is a private repository (a `vcs` repository in
composer.json). Composer in the container needs a token that can read it, for
example for one run:

```bash
ddev exec --raw env COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(gh auth token)\"}}" \
  bash /mnt/ddev_config/commands/web/poser
```

CI reads it from the `TIMOLOGISE_PHP_CLIENT_TOKEN` secret.

## Tests

```bash
ddev phpunit tests/src
ddev phpcs
ddev phpstan
```

No instance is needed. The kernel tests issue through the library's
`TimologiseOnline\Testing\FakeApi` (its PSR-18 face), which the library holds
to timologise.online's `openapi.json`, so they meet the API's answers rather
than a hand-kept mock's: transmitted, held then collected, failed in
transmission then retransmitted, refused, a busy series or 429, refusals on the
business's side (three, then Failed), unreachable. The functional tests make a
real HTTP round trip through Drupal's Guzzle to `timologise_mock_server`, which
answers through the same fake on the site's own routes
(`timologise_mock_server.server`: `start()`, `failNextCall()`, `drafts()`,
`api()` for every scenario).

## Configuring it

`/admin/commerce/config/timologise` — add a business: one ΑΦΜ on
timologise.online, the Commerce stores that issue through it, and:

| Setting | Default |
|---|---|
| Instance URL, API key (held by the [key](https://www.drupal.org/project/key) module, never in config) | — |
| Issue automatically (checkout or payment, per gateway) | on; off for a site that calls the module itself (journal9) |
| External reference prefix | `drupal:<business id>:` |
| Payment method per gateway | suggested from the plugin: `manual` (bank transfer) **1**, any other (card) **7** |
| Payment method of an order with no gateway | none sent (the API records cash) |
| VAT and income classification per document type | **11.2** E3_561_003, **2.1** E3_561_001, **2.2** E3_561_005, **2.3** E3_561_006, all VAT category 1 (24%), no exemption, category1_3 |
| Series per document type | built from the instance's own series |
| Tax rate → VAT category | only for a type configured without a VAT category |

A VAT category that charges nothing (7) must have an exemption category, and
one that charges VAT cannot: the form refuses either, as the instance would.

Series can also be mapped per **series group** (whatever the site passes to
`issueFor()`, e.g. a journal) and per gateway: rows with `group`/`gateway` in
the business's `series` config, the most specific row winning. Or replace the
`timologise.series_resolver` service.

`/admin/commerce/timologise/documents` lists every document, those needing
attention first, with a Retry for any that stopped.

## For the site: the service API

`timologise.order_documents` (`Drupal\timologise\Service\OrderDocuments`):

```php
// Queue the order's document. Decides the type (timologise.document_type) and
// the payment method (gateway) now; nothing is sent in this request.
issueFor(OrderInterface $order, ?string $seriesGroup = NULL, ?string $gatewayId = NULL): ?TimologiseInvoice

// Queue the credit note cancelling the whole document (POST /invoices/{id}/credit):
// 5.1 against an invoice, 11.4 against a receipt, numbered from the series the
// series resolver gives for that type (original's group and gateway), or the
// business's first one when none is mapped. NULL while nothing is issued.
creditFor(OrderInterface $order): ?TimologiseInvoice

invoiceOf(OrderInterface $order): ?TimologiseInvoice     // the order's document, any state
creditNoteOf(OrderInterface $order): ?TimologiseInvoice  // its credit note, any state
process(TimologiseInvoice $record): ?Outcome             // one run now (the queue worker's)
retry(TimologiseInvoice $record): void                   // after a person fixed the cause
```

All are safe to call again. A `TimologiseInvoice` record reads back
`getState()`, `isIssued()`, `getNumber()`, `getMark()`, `getQrUrl()`,
`getShareUrl()`, `getPdfUrl()`, `getDocumentType()`, `getPaymentMethod()`,
`getIssuedTime()`, `needsAttention()`, `getFailure()`.

The module never allocates a fiscal number: it exists once timologise.online
has issued the document. Whatever shows or mails it subscribes to
`DocumentEvent::ISSUED` (`timologise.document_issued`);
`DocumentEvent::NEEDS_ATTENTION` fires when a person has to act.

Whether the buyer asked for an invoice: a site that asks at checkout sets
`$order->setData(DocumentTypeRuleInterface::INVOICE_REQUESTED, TRUE|FALSE)`;
both rules read it before the ΑΦΜ. An invoice requested without a ΑΦΜ outside
Greece and the EU is a 1.3/2.3 naming the buyer by name and country (TIM-122);
in Greece or the EU the instance refuses it, so require the ΑΦΜ at checkout.

Swappable services: `timologise.document_type`
(`DocumentTypeRuleInterface`; default `ServiceDocumentTypeRule`, journal9's
rule; `timologise.document_type.goods_aware` is the library's full resolver),
`timologise.series_resolver` (`SeriesResolverInterface`) and
`timologise.payloads` (`OrderPayloadBuilder`: lines and counterparty).

## How issuing works

`issueFor()` creates a record and queues it. The queue worker runs the
library's `DocumentIssuer`: draft under an external reference, save the draft
id, issue — then the document's state decides the next call (collect a held
one, retransmit an unsent one, never issue twice). Greek numbering is gapless
by law, so a second transmission is a number that cannot be recovered.

A record that is not finished is tried again on a schedule kept on the record
(cron queues it when due): 1, 5, 15, 30 minutes, then hourly, about two days
in all, or as long as the instance asked (Retry-After). A refusal on the
business's side (no licence, provider not authorised, issuer profile
incomplete) stops after the library's limit of three in a row: Failed, needs
attention. See PLAN.md.

## License

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).
