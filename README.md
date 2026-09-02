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

## The bundled API instance

The module talks to an HTTP API, and an HTTP API is the one thing a mock cannot
tell you the truth about. So the tests get a real one: `.ddev/docker-compose.timologise.yaml`
builds timologise.online from its own Dockerfile and runs it beside Drupal,
reachable as `http://timologise-api:8000`.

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

## How issuing works

Two calls, and either may be repeated:

1. `createDraft()` — no number is taken and nothing reaches AADE, so a lost
   response costs at worst a spare draft.
2. `issue($id)` — names a document that already exists, so a repeat is answered
   from that document's state rather than by transmitting again.

That matters more here than in most integrations: Greek numbering is gapless by
law, so a double transmission is not untidiness, it is a document number that
cannot be recovered. The client deliberately offers no method that does both.
