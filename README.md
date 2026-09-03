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

## Tests need no instance

`timologise_mock_server` answers the API from within Drupal, on the site's own
routes. The tests point the client at it and get a real HTTP round trip — the
client, its headers and its error handling are all genuinely exercised — with
nothing to raise and nothing to provision.

```bash
ddev phpunit tests/src
```

### The contract test

A mock encodes our understanding of the contract and cannot notice when the
contract moves. `TimologiseClientTest` checks that understanding against a real
instance, and **skips unless one is provisioned**, so it costs nothing until you
want the answer. Worth running before a release and after any API change.

`.ddev/docker-compose.timologise.yaml` builds timologise.online from its own
Dockerfile and runs it beside Drupal, reachable as `http://timologise-api:8000`.

```bash
ddev timologise-provision
```

That migrates the instance, creates a business, mints an API token and writes it
to `.ddev/.timologise-token`, which the tests read. Run it once after `ddev start`.

The application source is expected at `../timologise.online`. Point elsewhere with:

```bash
ddev config --web-environment-add=TIMOLOGISE_PATH=../../wherever
```

The bundled instance holds **no AADE credentials**, so documents can be drafted
but not transmitted. That is deliberate: a suite that transmits to a tax
authority on every run is one nobody can afford to run twice.

## Tests

```bash
ddev phpunit tests/src
ddev phpcs
ddev phpstan
```

Tests that need the API skip themselves when it has not been provisioned, so the
rest still run anywhere.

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
