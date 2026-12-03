# Plan

How the module works, where it hooks into Commerce, and how it decides what
document to issue.

## The shape

Commerce owns the order. timologise.online owns everything about AADE: it
numbers, validates, transmits and archives the document. The protocol between
them is the shared library **timologise/php-client** (COSMOS-1826): the
client, the error codes, the issuing state machine (`DocumentIssuer`,
`DocumentDriver`), document types and VAT categories. The WordPress plugin and
journal9 use the same library, and all three test against its `FakeApi`.

This module is the Drupal half (COSMOS-1819): the business's configuration, the
key, the record of what was issued for each order (`timologise_invoice`, the
library's `DocumentStore`), the queue and cron, the admin screens, and the
service a site calls.

## Settings live on a business

A `timologise_instance` config entity is one ΑΦΜ on timologise.online — a
tenant with its own token and series — and the Commerce stores that issue
through it. One central configuration; no per-journal clients.

**The token is held by [`key`](https://www.drupal.org/project/key)**, a hard
dependency. Stored in configuration it would be in every config export,
database dump and screenshot of the settings form.

## When a document is issued

**The site decides.** journal9 issues at the transaction — checkout
completion for bank transfer, which the tax service requires (2026-12-03), and
payment for the card gateway — and calls `issueFor()` itself, with the
business's *Issue automatically* off.

With it on, the module does it: at checkout completion, or when a payment
completes for a gateway set to wait for the money (the gateway's own
setting). A full refund queues the credit note.

Nothing is sent in the request that asks. AADE is somebody else's server: an
order must never fail to complete because a tax authority was unreachable.

## The protocol, from the library

1. **Draft** under an external reference (`drupal:<business>:order-<id>`). No
   number is taken. A create whose answer was lost is answered with the same
   draft next time, because the reference is its identity.
2. **Save the draft id** on the record before anything else.
3. **Issue.** Then the document's state decides the next call, never the
   message: held → collect, never resend; transmission failed → retransmit,
   never issue again; series busy, 429, 5xx, unreachable → wait.
4. **Read the details**: QR URL, UID, authentication code, and the link
   (`link()`, the same address every time) and PDF URL.

## Retries

Kept on the record, not in the queue: `next_attempt`, `attempts`, `queued`.
Cron queues what is due; the worker runs one step and schedules the next.

- 1, 5, 15, 30 minutes, then hourly; the instance's Retry-After when it gave one.
- 50 attempts (about two days), then it stops and needs attention.
- A refusal on the business's side (no licence, provider not authorised,
  issuer profile incomplete, bad key) consumed nothing, so it is retried — but
  only three in a row (the library's `blockedLimit`), then Failed.
- A refused document (handed back), a correctable one, a missing series, a
  setting the instance would refuse: Failed at once, needs attention.
- Retry (admin list, or `retry()`) once somebody fixed it: the same draft is
  issued again, which picks up a correction made on timologise.online.

## Which document: the minimum cutover

The default rule (`ServiceDocumentTypeRule`) is journal9's before the cutover:

| Buyer asked for | Billed in | Document |
| --- | --- | --- |
| a receipt | anywhere | **11.2** |
| an invoice | Greece | **2.1** |
| an invoice | another EU state | **2.2** |
| an invoice | elsewhere | **2.3** |

"Asked for an invoice" is a ΑΦΜ on the billing profile here; journal9 reads
its own `field_profile_order_option` by replacing the service
(`DocumentTypeRuleInterface`). The full VAT table (COSMOS-1828) replaces the
rule later. The type is decided once, when the record is created.

`GoodsAwareDocumentTypeRule` is the library's full resolver, for a shop that
sells goods: ΑΦΜ, billing country and whether any line is goods (1.x/2.x,
11.1/11.2; a mixed order takes the goods family, which admits service lines).
Goods or services is set on the product variation type, with a per-variation
override.

## Lines

- **Money** comes from Commerce's totals, already rounded: a line is what the
  customer paid for the item (after promotions) less the tax Commerce charged
  on it. Order-level charges (shipping, a fee) are lines of their own; an
  order-level discount is refused (it cannot be a line).
- **VAT** per document type: category and exemption category. Defaults are
  today's documents: category 1 (24%), no exemption, everywhere. If the
  accountant moves 2.2/2.3 to 0% + exemption, that is configuration; the line
  then carries what the customer paid, since none of it is VAT on that
  document. A category charging nothing needs an exemption, one charging VAT
  cannot have one — refused on the form and again before drafting, as the
  instance refuses them.
- A type configured without a VAT category takes the **tax rate map** (Commerce
  rate → category); an unmapped rate stops the order rather than guessing.
- **Income classification** per document type: 11.2 E3_561_003, 2.1
  E3_561_001, 2.2 E3_561_005, 2.3 E3_561_006, category1_3.
- **Payment method** by gateway: card (e-POS) 7, bank transfer 1 — suggested
  from the gateway's plugin, mappable per gateway.

## Series

The module names a series, never a number. The series is chosen when the
draft is made, by document type, the **series group** the site passed to
`issueFor()` (journal9: the journal or conference) and the gateway — the most
specific configured row wins — or by the site's own
`SeriesResolverInterface`.

## Credit notes

`creditFor()` cancels the **whole** document through
`POST /invoices/{id}/credit`: the instance drafts it from the original (lines,
classification, payment method), and it is issued with the same protocol. 5.1
against an invoice, 11.4 against a receipt. The classification is the
original's (decided 2026-12-03, COSMOS-2059). Partial credits are not built.

## What is stored

A `timologise_invoice` per document, referencing the order: `record_key`
(`invoice` or `credit`), the type, series group, gateway, payment method,
series id, draft id, external reference, then the number, ΜΑΡΚ, UID,
authentication code, QR URL, link, PDF URL and the time it was issued; the
last failure in the instance's own words, its error code and whether it needs
attention; and the retry bookkeeping.

The customer sees the ΜΑΡΚ and a link on their order.

## Build order

1. ~~Per-business settings, key, series from the API.~~ Done.
2. ~~Type resolution as a service.~~ Done; the default is the cutover rule.
3. ~~The library underneath: client, protocol, FakeApi (COSMOS-1826/1819).~~ Done.
4. ~~Queue and cron, with the schedule and the business-side limit.~~ Done.
5. ~~Payment method by gateway, VAT and classification per type.~~ Done.
6. ~~Credit notes through `/credit`.~~ Done.
7. ~~The service API, events, admin list with retry.~~ Done.
8. journal9 (COSMOS-1820/1821): its type rule, its series per journal and
   gateway, calling `issueFor()`/`creditFor()`, PDFs and mails on ISSUED.

## Still open

- **Nothing has been transmitted to AADE.** Every path here is tested against
  the library's fake.
- **Credit note series.** The instance numbers every credit note from its
  first 5.1 series, a retail receipt's included (as the fake does), so the
  series a site maps for 5.1/11.4 per journal is not used by `/credit`, and an
  11.2 is credited as a 5.1. To settle with the API (TIM).
- **2.3 with no VAT number.** The instance requires the counterparty of a 2.x
  document to have a VAT number; a buyer outside the EU without one is refused
  (`not_issuable`) and needs attention.
- **2.2/2.3 VAT** is with the accountant; a change is configuration.
- **Schema.** New fields on `timologise_invoice` have no update hook: the
  module is alpha and installed nowhere. Reinstall a development site.

## Open questions

- **VIES.** The recapitulative statement reports intra-community goods and
  services in separate boxes, derived from line classifications rather than
  the document type. Worth confirming the accountant's software reads it so.
- **One store, one business** is assumed; several stores on one ΑΦΜ share a
  business, which the settings allow.
