# Plan

How the module works, where it hooks into Commerce, and how it decides what
kind of document to issue.

## The shape

Commerce owns the order. This module owns one question — *what document does
Greek law require for this order, and has it been issued?* — and answers it by
calling timologise.online, which owns everything about AADE.

Nothing about myDATA leaks into Commerce's own entities. The module reads an
order and writes back a record of what was issued for it.

## When an invoice is issued

**On the order's `place` transition, from a queued job.**

Not during checkout. AADE is somebody else's server and it is occasionally
slow, occasionally down, and occasionally rate-limiting a busy afternoon. A
customer who has paid must not be watching a spinner while we find that out,
and an order that is otherwise complete must never fail because a tax authority
was unreachable.

So the transition enqueues, and the queue does the work. Which transition is
configurable, because a shop that invoices on payment rather than on placement
is not doing anything unusual.

## The two calls, as two queue steps

This is why the API's issue flow is split, and the module leans on it:

1. **Create the draft.** No number is taken and nothing reaches AADE. The
   returned id is written to the order immediately.
2. **Issue that draft.** Names a document that already exists.

A worker that dies between the two resumes from step two. A worker that dies
*during* step two retries it — and because the draft id is stable, the API
answers with the ΜΑΡΚ it already assigned rather than issuing a second document.
Greek numbering is gapless by law, so this is the difference between a retry and
a number that can never be recovered.

The module therefore never wraps both calls in one unit of work.

## How the invoice type is decided

Three things decide it, and the order already knows two of them.

| Buyer | Established | Selling | Document |
| --- | --- | --- | --- |
| Has a ΑΦΜ | Greece | goods | **1.1** Τιμολόγιο Πώλησης |
| Has a ΑΦΜ | Greece | services | **2.1** Τιμολόγιο Παροχής Υπηρεσιών |
| Has a ΑΦΜ | EU | goods | **1.2** intra-community supply |
| Has a ΑΦΜ | EU | services | **2.2** intra-community services |
| Has a ΑΦΜ | Third country | goods | **1.3** supply to a third country |
| Has a ΑΦΜ | Third country | services | **2.3** services to a third country |
| No ΑΦΜ | anywhere | goods | **11.1** ΑΛΠ retail receipt |
| No ΑΦΜ | anywhere | services | **11.2** ΑΠΥ retail service receipt |

- **Has a ΑΦΜ** comes from the billing profile. A field is added to the customer
  profile type for it; an order without one is a retail sale, which is the
  common case for a shop and needs no data the customer would not give.
- **Established where** comes from the billing profile's country, against the EU
  member list. Not the shipping address: VAT follows who is billed.
- **Selling what** cannot be derived. Nothing in a Commerce product says whether
  it is goods or a service, and the distinction is a tax one rather than a
  physical one — a downloadable file is a service, a printed book is goods. So
  it is **configured per product variation type**, defaulting to goods.

**A mixed order** — goods and services together — is the case a table cannot
settle. The default is to treat the order as goods (1.1/11.1), because that is
what most Greek shops do and what an accountant expects; a setting allows
"refuse and flag for a person" for shops where the distinction carries real
money.

## Series, and the gap this depends on

The API takes a `series_id`, and a series carries the invoice type — so
**choosing a series is choosing the type**. The module therefore holds a map:
resolved type → series id, set once by the merchant.

**The API cannot yet be asked what series exist.** There is no
`GET /api/v1/series`, so the settings form has nothing to populate itself from
and the merchant would be typing integers copied out of another system. That
endpoint is a prerequisite for the settings form, and it is the first thing to
add on the API side.

## Lines

- **Money** comes from Commerce's own totals, already rounded. The module does
  not recompute; two systems arriving at cents independently is how a document
  gets refused for a one-cent disagreement.
- **VAT category** maps from the Commerce tax rate on each item to a myDATA
  category (24%, 13%, 6%, 0%, exempt). Held as a map so a shop with unusual
  rates can correct it, and an unmapped rate stops the order rather than
  guessing — a wrong VAT category is a wrong return.
- **Income classification** (E3 codes) is an accounting decision, not a
  technical one. Configured per product variation type, with the shop's default
  applied to anything unset.

## Refunds

A Commerce refund issues a **credit note against the original**, not a
correction of it: a transmitted document is immutable at AADE.

- Refunding a 1.x/2.x document issues **5.1**, correlated to the original.
- Refunding a 11.x receipt issues **11.4** retail credit note.

The API's draft payload already accepts `correlated_invoice_id`, so the module
holds the original's id against the order and passes it.

Partial refunds issue a credit note for the refunded amount. A second partial
refund issues a second credit note; they are not merged.

## What is stored

A `timologise_invoice` entity per issued document, referencing the order:

- the draft id (written before issuing, which is what makes retry safe)
- the ΜΑΡΚ, UID, authentication code and QR URL once accepted
- the resolved document type and series
- the last failure, in AADE's own words

Kept as its own entity rather than fields on the order because an order can
have several documents over its life — an invoice and then two credit notes —
and a set of fields can hold one.

The customer sees the ΜΑΡΚ and a link on their order; the shop sees the same
plus the failure reason when there is one.

## When it fails

- **Retryable** — the API says `issue_in_progress`, or the instance is
  unreachable. Backs off and retries; the queue is the right place and the draft
  id makes it safe.
- **Not retryable** — `not_issuable` or `validation_failed`. Something about the
  order is wrong and no amount of retrying fixes it. Recorded against the order
  with AADE's own sentence and surfaced in an admin view of orders awaiting a
  document.

Never silent. A shop that has been failing to invoice for a week must find out
on day one, so the admin view is a warning when it is not empty.

## Build order

1. **`GET /api/v1/series` on the API.** Everything configurable depends on it.
2. Settings form: instance URL, token, series map, VAT map, classification defaults.
3. Type resolution as a testable service, with the table above as its test.
4. The two queue jobs and the order-place subscriber.
5. The `timologise_invoice` entity and the admin view.
6. Refunds and credit notes.
7. Customer-facing ΜΑΡΚ and document link.

## Open questions

- **Which Commerce transition** should issue by default — `place`, or a payment
  transition? Shops differ, and the answer decides what "the invoice date" means.
- **One store, one business?** A Drupal site with several Commerce stores may be
  several ΑΦΜ or one. The module assumes one business per site for now; several
  would mean a token per store.
- **Retail receipts (11.1/11.2) carry no counterparty.** Confirm that is what the
  shop wants for consumer sales, rather than issuing 11.3 simplified invoices
  with the customer's details.
