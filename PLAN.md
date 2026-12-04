# Plan

How the module works, where it hooks into Commerce, and how it decides what
document to issue.

## The shape

Commerce owns the order. This module owns one question — *what document does
Greek law require for this order, and has it been issued?* — and answers it by
calling timologise.online, which owns everything about AADE.

Nothing about myDATA leaks into Commerce's own entities. The module reads an
order and writes back a record of what was issued for it.

## Settings live on the store

Not on the site. A Commerce store is potentially a different ΑΦΜ, and on the API
a business is a tenant reached with its own token — so a second store is a
second tenant, not a second configuration of the first.

Per store: the instance URL, the token, the series map, the VAT map and the
classification defaults. A site with one store, which is nearly all of them,
fills this in once and never thinks about it again.

**The token is held by [`key`](https://www.drupal.org/project/key)**, a hard
dependency. Stored in configuration it would be in every config export, every
database dump and every screenshot of the settings form. The module stores the
name of a key, and the key module stores the secret wherever that site has
decided secrets belong.

## When a document is issued

**On checkout completion, from a queued job — unless the money has not arrived
yet.**

Which of those applies is a property of how the customer paid, so it is set on
the **payment gateway**, with the business's setting as the default a new
gateway inherits.

- **Bank transfer, cash on delivery.** The order is real the moment checkout
  completes: the supply happens and the document is owed then, whatever the
  bank does later.
- **Card, PayPal, any wallet.** There is no order until the money clears.
  Invoicing one that then fails puts a document at AADE for a sale that never
  happened, and it can only be credited, never withdrawn.

Anything unrecognised issues at checkout rather than never — a setting nobody
understands must not mean "issue nothing", which is how a shop finds out a
month later that it invoiced none of its sales.

Greek law requires the document at the time of supply, which for a shop is the
moment the order is placed. That is the default, and the settings form says so
rather than presenting it as a preference: a shop that moves it to a payment
transition should know it is making a decision about compliance, not about
convenience.

The work is queued because AADE is somebody else's server, occasionally slow and
occasionally down. A customer who has paid must not be watching a spinner while
we find that out, and an order must never fail to complete because a tax
authority was unreachable.

## Two calls, two queue steps

The API splits issuing deliberately, and the module leans on it:

1. **Create the draft.** No number is taken and nothing reaches AADE. The
   returned id is written against the order immediately.
2. **Issue that draft.** Names a document that already exists.

A worker that dies between the steps resumes at step two. A worker that dies
*during* step two retries it — and because the draft id is stable, the API
answers with the ΜΑΡΚ it already assigned rather than issuing a second document.
Greek numbering is gapless by law, so that is the difference between a retry and
a document number that can never be recovered.

The module therefore never wraps both calls in one unit of work.

## One document per order

Whatever the order contains. This is not a simplification, it is what AADE's own
rules allow — the sales types admit service lines, and only the service types are
restrictive:

| Type | Line classification categories it permits |
| --- | --- |
| 1.1 / 1.2 / 1.3 | `1_1`, `1_2`, **`1_3` services**, `1_4`, `1_5`, `1_7`, `1_8`, `1_9` |
| 2.1 / 2.2 / 2.3 | **`1_3` services** only, plus `1_5`, `1_8`, `1_9` |
| 11.1 | `1_1`, `1_2`, **`1_3` services**, `1_4`, `1_5`, `1_6`, … |
| 11.2 | **`1_3` services** only, plus `1_5`, `1_6`, `1_8`, `1_9` |

So a mixed order takes the **goods-family** type, because that is the one that
admits both. The service types would reject the goods lines.

The goods-versus-services distinction still reaches the books, per line, through
the classification category — `1_1`/`1_2` for goods and `1_3` for services — and
the VAT treatment through each line's VAT category and exemption. Nothing is
lost by keeping one document; the detail lives where AADE puts it.

## Which document

| Buyer | Established | Any goods line? | Document |
| --- | --- | --- | --- |
| Has a ΑΦΜ | Greece | yes | **1.1** Τιμολόγιο Πώλησης |
| Has a ΑΦΜ | Greece | no | **2.1** Τιμολόγιο Παροχής Υπηρεσιών |
| Has a ΑΦΜ | EU | yes | **1.2** intra-community supply |
| Has a ΑΦΜ | EU | no | **2.2** intra-community services |
| Has a ΑΦΜ | Third country | yes | **1.3** supply to a third country |
| Has a ΑΦΜ | Third country | no | **2.3** services to a third country |
| No ΑΦΜ | anywhere | yes | **11.1** ΑΛΠ retail receipt |
| No ΑΦΜ | anywhere | no | **11.2** ΑΠΥ retail service receipt |

- **Has a ΑΦΜ** — a field on the billing profile, empty by default. Its presence
  *is* the switch between an invoice and a retail receipt.
- **Established where** — the billing profile's country against the EU member
  list. Not the shipping address: VAT follows who is billed.
- **Any goods line** — from the per-variation designation below.

### Retail carries no counterparty, and no placeholder for one

A customer with ΑΦΜ `000000000` is the wrong answer here. Retail types are
*defined* by identifying no counterparty, and the API refuses one outright:
`DocumentValidator` — "A retail document must not name a counterparty VAT
number." It is also the worse answer on data protection: AADE does not want
consumer identities on retail receipts, and sending them anyway puts a copy of
the shop's customers in a tax authority's records for no benefit.

The complete answer is the escalation Greek shops already make at the till. No
ΑΦΜ, retail receipt. The customer wants it for their expenses, they give a ΑΦΜ,
and it becomes 1.1 or 2.1. Their name and address stay in Commerce for the
shop's own records and for the PDF; they simply do not go to AADE.

## Goods or services

Not derivable. Nothing in a Commerce product says which, and it is a tax
distinction rather than a physical one — a downloadable file is a service, a
printed book is goods.

The order item references a **product variation**, so that is where it must be
resolvable from:

- a **setting on the variation type**, since most shops have variation types
  that are cleanly one or the other, and
- an **optional override on the variation**, for the odd product that is not.

Zero per-product data entry in the common case, with an escape hatch. The same
shape Commerce already uses for tax.

## Lines

- **Money** comes from Commerce's own totals, already rounded. The module does
  not recompute: two systems arriving at cents independently is how a document
  gets refused over one cent.
- **VAT category** maps from each item's Commerce tax rate to a myDATA category.
  Held as a map so a shop with unusual rates can correct it. An unmapped rate
  stops the order rather than guessing — a wrong VAT category is a wrong return.
- **Classification** follows the line's goods/services designation, defaulting
  to `1_1`/`1_3`, overridable per variation type for shops selling their own
  production (`1_2`) or fixed assets (`1_4`).

## Refunds

A Commerce refund issues a **credit note against the original**, never a
correction: a transmitted document is immutable at AADE.

- Against a 1.x/2.x invoice → **5.1**, correlated to the original.
- Against a 11.x receipt → **11.4** retail credit note.

The API's draft payload accepts `correlated_invoice_id`, so the module holds the
original's id and passes it. Partial refunds issue a credit note for the amount
refunded; a second partial refund issues a second credit note, and they are not
merged.

## What is stored

A `timologise_invoice` entity per document, referencing the order:

- the draft id, written before issuing, which is what makes a retry safe
- the ΜΑΡΚ, UID, authentication code and QR URL once accepted
- the resolved type and series
- the last failure, in AADE's own words

Its own entity rather than fields on the order, because an order accumulates
documents over its life — an invoice and then two credit notes — and a set of
fields holds one.

The customer sees the ΜΑΡΚ and a link on their order. The shop sees the same,
plus the reason when there is one.

## When it fails

- **Retryable** — `issue_in_progress`, or the instance unreachable. Backs off and
  retries; the draft id makes that safe.
- **Not retryable** — `not_issuable` or `validation_failed`. Something about the
  order is wrong and retrying will not fix it. Recorded against the order in
  AADE's own words.

Never silent. A shop that has failed to invoice for a week must learn on day one,
so the admin view of orders awaiting a document is a warning when it is not empty.

## What the API still needs

Nothing blocking. `GET /api/v1/series` is built: it lists a business's series
with the document type each one issues, in Greek and English, narrowable by type
and excluding archived series unless asked. `TimologiseClient::listSeries()`
consumes it, and the settings form is built from it.

## Build order

1. ~~`GET /api/v1/series` on the API.~~ Done.
2. ~~Per-store settings: instance URL, key reference, series map, VAT map, defaults.~~ Done.
3. ~~Type resolution as a testable service, with the table above as its test.~~ Done.
4. ~~The variation-type setting and per-variation override.~~ Done.
5. ~~The two queue jobs and the checkout-completion subscriber.~~ Done.
6. ~~The `timologise_invoice` entity and the admin view.~~ Done.
7. ~~Refunds and credit notes.~~ Done.
8. ~~Customer-facing ΜΑΡΚ.~~ Done. A link to the document itself still needs the API to expose one.

## Still open

- **Nothing has been transmitted to AADE.** Every path here is tested against a
  mock that answers as the API does. The API itself has never sent a document to
  a tax authority, which no amount of work in this repository settles.
- **The mock is the library's fake (COSMOS-1826).** `timologise_mock_server`
  delegates to timologise/php-client's `FakeApi`, which is held to the API's
  spec, so it no longer drifts on its own.
- **0% lines carry no exemption reason.** `OrderPayloadBuilder` maps an
  untaxed line to category 7 and sends no `vat_exemption_category`; the
  instance refuses such a document (`not_issuable`). The kernel tests mock the
  client, so nothing here catches it. Which reason applies per document type
  is the VAT table of COSMOS-1828.

## Open questions

- **VIES.** The recapitulative statement reports intra-community goods and
  services in separate boxes. Keeping one document means that split is derived
  from line classifications rather than from the document type. The data is
  there; worth confirming the accountant's software reads it that way.
- **One store, one business** is assumed. Several stores on one ΑΦΜ would mean
  sharing a token, which the per-store settings allow but nothing enforces.
