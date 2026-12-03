# Timologise for Drupal

Issues Greek myDATA invoices for Drupal Commerce orders through
[timologise.online](https://timologise.online).

## Getting started

Everything runs in ddev, including the API this talks to.

```bash
ddev start
ddev poser              # Drupal core, Commerce and dev tooling
ddev symlink-project    # link this module into web/modules/custom
```

`ddev poser` installs Drupal Commerce because the module integrates with it and
the tests need it — see `require-dev` in composer.json.

## Tests

```bash
ddev phpunit tests/src
ddev phpcs
ddev phpstan
```

No instance, no provisioning, nothing to raise. `timologise_mock_server`
answers the API from within Drupal on the site's own routes, so the client gets
a real HTTP round trip against something that behaves as the API does.

**The mock is the library's fake, held to the API's spec.** Its routes hand
every request to `TimologiseOnline\Testing\FakeApi` from timologise/php-client
(a dev dependency), whose own contract test checks every answer the fake gives
against timologise.online's `openapi.json`. When the API changes, the fake
changes in the library, and these tests meet the change on the next
`composer update`. The fake validates as the instance does, so a payload the
real API would refuse is refused here too. Tests drive it through the
`timologise_mock_server.server` service (`start()`, `failNextCall()`,
`drafts()`, and `api()` for every scenario the fake has); a browser test can
use `/timologise-mock/_fake/...` (see the library's README).

## Configuring it

`/admin/commerce/config/timologise` — add a business, which is one ΑΦΜ on
timologise.online and the Commerce stores that issue through it. A site with two
ΑΦΜ has two businesses; two stores under one ΑΦΜ share a single one.

The token is held by the [key](https://www.drupal.org/project/key) module, so it
never lands in a config export. Issue one with `php artisan api:token` on the
instance; it is shown once and stored hashed.

The series map is built from the instance itself — the module never names a
document type when issuing, it names a series and the series carries the type.

Then tell each product variation type whether it sells goods or services, at
`/admin/commerce/config/product-variation-types`. It is a tax distinction rather
than a physical one: a downloadable file is a service, a printed book is goods.
Individual variations can override their type.

`/admin/commerce/timologise/documents` lists what was issued and what could not
be, worst first.

## How issuing works

Two calls, and either may be repeated:

1. `createDraft()` — no number is taken and nothing reaches AADE, so a lost
   response costs at worst a spare draft.
2. `issue($id)` — names a document that already exists, so a repeat is answered
   from that document's state rather than by transmitting again.

That matters more here than in most integrations: Greek numbering is gapless by
law, so a double transmission is not untidiness, it is a document number that
cannot be recovered. The client deliberately offers no method that does both.

The two calls are two queue steps, and the draft id is written to the order's
record between them. A worker that dies mid-issue resumes against the same
draft and is answered with the ΜΑΡΚ already assigned.

Which document an order requires is decided by three things: whether the buyer
gave a ΑΦΜ, where they are billed, and whether anything in the order is goods.
One document per order whatever it contains — the sales types admit service
lines and only the service types are restrictive, so a mixed order takes the
goods family. See PLAN.md for the table.
