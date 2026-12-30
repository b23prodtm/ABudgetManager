# Mon Budget

[![CI](https://github.com/b23prodtm/ABudgetManager/actions/workflows/ci.yml/badge.svg)](https://github.com/b23prodtm/ABudgetManager/actions/workflows/ci.yml)
[![balena deploy button](https://www.balena.io/deploy.svg)](https://dashboard.balena-cloud.com/deploy?repoUrl=https://github.com/b23prodtm/ABudgetManager)

Personal budget manager and salary-trend tracker (CakePHP 5 + Python extraction API), designed for Balena Cloud / Raspberry Pi.
UI in French, code and docs in English, amounts in EUR (stored as integer cents).

## User journey

`Welcome` → `Sign up / Log in` → `New month` (upload **bank statement** + **payslip**) → `Review & edit extracted data` → `Validate` → `My budget` (dashboard) → `Log out`

* Bank statement: CSV / TXT (BNP style `dd/mm/yyyy;label;debit;credit`, decimal comma, or a single signed amount), pasted text, or PDF.
* Payslip: PDF (text-based). Fields that cannot be extracted can be typed in the review screen.
* Files are processed in memory / a temp file and **never stored**; only the validated data goes to the database (no social-security number, IBAN or PDF is kept).
* Duplicate protection (`dedupe_key`), optional control totals with an exact-difference banner, balance banner (green / orange / red).
* Rule engine (case/accent-insensitive substring, `*` and `?` wildcards, highest position wins, manual overrides are locked), seeded with the spec's categories and 46 rules.
* Salary trend (`/salary`): running and moving averages, least-squares slope/intercept (same as Excel `SLOPE`/`INTERCEPT`), forecast, R², RMSE, payslip consistency warnings, CSV export.

## Layout

| Path | Role |
|---|---|
| `web/` | CakePHP 5 application (SQLite) |
| `api/` | Flask API: `POST /extract/statement`, `POST /extract/payslip` (multipart `file`, PDF), `GET /health` |
| `db/` | Owner of the SQLite volume: nightly `VACUUM INTO` backups, 14 kept (`/data/backups`) |
| `cloudflared/` | Optional Cloudflare Tunnel connector (pinned official binary, checksum-verified; per-architecture Dockerfiles for balena, plain `Dockerfile` for local/CI) |
| `docker-compose.yml` | Root compose read as-is by balena: `init-web` (migrations, salt), `db`, `web`, `api`, `cloudflared` (optional, idle without a tunnel token) |
| `docker-compose.local.yml` | Local-only override layering shell/`.env` substitution on the root compose (ignored by balena) |

## Deployment (Balena Cloud)

Click the **balena deploy** button above and pick a fleet (e.g. `raspberry-pi2`),
then set the variables below in the balenaCloud dashboard **before relying on
the deployment**. The web UI is served on port 80 of the device; the `api`
service publishes no port and is reachable only on the internal network.
Optionally, the `cloudflared` service can expose the web UI on a public
hostname through a Cloudflare Tunnel, with no inbound port opened (see
*Cloudflare Tunnel* below); without a tunnel token it simply waits idle.

### How balena variables work here

balena reads the root `docker-compose.yml` as-is: it does **not** perform
Compose `${...}` substitution and does not support `env_file` or `secrets:`
in that file, so a `${...}` value there would reach the container literally.
The root compose therefore contains only literal defaults (empty token/salt,
`http://localhost`), and real values are injected from dashboard variables,
which override those defaults. Never commit a real token or salt to git, the
compose file or `balena.yml`.

A dashboard variable can be set at fleet or device level, for **all services**
or scoped to one service. When the same name exists in several scopes, the
highest priority wins:

1. device + service
2. device, all services
3. fleet + service
4. fleet, all services
5. literal default in `docker-compose.yml`

Beware asymmetric overrides: a higher-priority variable set on only one of
`web`/`api` silently breaks the token match below (extraction then fails
with 401), and one set on only one of `web`/`init-web` breaks the salt match.

### Variables to set

| Variable | Required | Scope | Notes |
|---|---|---|---|
| `API_TOKEN` | **Yes, secret** | One all-services fleet/device variable (recommended: a single value cannot mismatch), or identical service-scoped values on `web` and `api` | Generate e.g. with `openssl rand -hex 32`. `web` sends it as a Bearer token and `api` checks it, so both services must receive the **same** value. If it is empty/unset the extraction API accepts **unauthenticated** requests on the internal network — do not run a real deployment that way. |
| `APP_FULL_BASE_URL` | Yes for real use | `web` service, or all services | Public URL of the device/app, e.g. `https://budget.example.com`. The `http://localhost` compose/`balena.yml` default is for local use only. |
| `SECURITY_SALT` | No, secret if set | All services, or identical values on `web` and `init-web` | See below. |
| `TUNNEL_TOKEN` | No, **secret** if set | **`cloudflared` service only** (fleet or device) | Cloudflare Tunnel token; empty/unset = tunnel disabled, service waits idle. See *Cloudflare Tunnel* below. |

`SECURITY_SALT`: if the variable is set (non-empty) it takes priority and is used
as-is; it is **not** written to disk. If it is unset/empty, the entrypoint
generates a salt once and persists it in `/data/.salt` (mode `600`) on the
data volume, reused by `init-web` and `web` across restarts. Pick one method
and keep the value stable: changing the salt invalidates existing sessions
and security tokens, and removing a previously set `SECURITY_SALT` variable falls
back to the (different) file salt.

Changing a dashboard variable restarts the affected service(s): an
all-services change restarts every service, a service-scoped change only
that service — when rotating `API_TOKEN` with service scopes, update `web` and
`api` to the same new value.

## Cloudflare Tunnel (optional public hostname)

The `cloudflared` service runs the official Cloudflare Tunnel connector
(pinned binary, SHA256-verified at build time; the official
`cloudflare/cloudflared` image has no ARMv7 variant, so this repository
builds its own Alpine image around the official `cloudflared-linux-armhf`
binary for Raspberry Pi 2/3 armv7hf devices, with `arm64`/`amd64` binaries
for aarch64/x86_64). It only dials out to Cloudflare: no inbound port is
opened on the device or the router, and the service publishes no port.

1. In Cloudflare Zero Trust, create a tunnel (connector type: Cloudflared)
   for a domain managed by Cloudflare.
2. Copy its tunnel token into the balenaCloud dashboard as the
   `TUNNEL_TOKEN` variable, **scoped to the `cloudflared` service only**
   (fleet or device variables — not all services, so no other container
   receives it).
3. Deploy (deploy button above) and check the `cloudflared` service logs:
   with no token it logs that the tunnel is disabled and waits idle, so
   local runs, CI and the homepage are unaffected; with a token it
   connects to Cloudflare and the connector shows healthy in Zero Trust.
4. Only once the connector is healthy, add the public hostname route in
   Cloudflare **last**, for example `budget.example.com` ->
   `http://web:80` (the `web` service name and its container port 80 on
   the compose network; `web` is the CakePHP/Apache service, which also
   publishes device port 80).
5. Set `APP_FULL_BASE_URL` to `https://budget.example.com` (your real
   hostname). This must match the tunnel hostname exactly: in production
   the app rejects requests whose `Host` header differs from
   `APP_FULL_BASE_URL` (host-header-injection protection).

Security:

* The tunnel token is a secret: anyone holding it can run the tunnel.
  Never commit it to this repository, put it in `balena.yml` or the
  compose files, pass it on a command line, or print it in logs. The
  entrypoint lets `cloudflared` read it from the `TUNNEL_TOKEN`
  environment variable itself.
* If the token may have leaked, rotate/revoke it in Cloudflare Zero Trust
  and update the dashboard variable; changing the variable restarts only
  the `cloudflared` service.
* To disable the tunnel, remove the `TUNNEL_TOKEN` dashboard variable
  (the service goes back to waiting idle) and delete the public hostname
  route in Cloudflare.
* The tunnel makes the login page reachable from the internet. Keep a
  strong account password, and consider putting a Cloudflare Access
  policy in front of the hostname for an extra authentication layer.
* HTTPS is terminated by Cloudflare; traffic between Cloudflare and the
  device travels inside the encrypted tunnel to `web:80`.

## Run (local Docker Compose)

Locally, layer `docker-compose.local.yml` (ignored by balena) over the root
compose so shell/`.env` substitution applies. `API_TOKEN` is mandatory there —
Compose refuses to start without it:

```sh
export API_TOKEN=$(openssl rand -hex 32)   # or put it in a local .env (git-ignored)
# optional: export APP_FULL_BASE_URL=http://localhost
# optional: export SECURITY_SALT=$(openssl rand -hex 32)   # else /data/.salt is generated
# optional: export TUNNEL_TOKEN=...   # else cloudflared waits idle (tunnel disabled)
docker compose -f docker-compose.yml -f docker-compose.local.yml up --build
# http://localhost
```

Plain `docker compose up --build` uses only the root compose literal
defaults (empty `API_TOKEN`, i.e. unauthenticated extraction API, and a generated
`/data/.salt`): acceptable for a throwaway local smoke test — that is what
CI runs — but not for real data. Keep the same `API_TOKEN`/`SECURITY_SALT` values across
restarts of a given local stack.

Development without Docker:

```sh
cd web && composer install
export SECURITY_SALT=$(openssl rand -hex 32)
php bin/cake.php migrations migrate
php bin/cake.php server
```

## Cookies and consent

Consent is managed by [CookieConsent](https://cookieconsent.orestbida.com/)
(vanilla-cookieconsent) **3.3.1**, MIT-licensed and **self-hosted** under
`web/webroot/vendor/cookieconsent-3.3.1/` (JS, CSS and `LICENSE`; no CDN for
the library itself), configured in `web/webroot/js/cookieconsent-config.js`
with `web/webroot/css/cookieconsent-site.css` for button order.

Audit basis: no analytics, advertising, social widgets, third-party iframes
or browser storage (`localStorage`/`sessionStorage`); CSS and fonts are
local. Only strictly necessary cookies are set without consent: the PHP
session (login), the CSRF token (`httpOnly`) and the consent cookie itself
(`cc_cookie`, choice kept **182 days**). The `necessary` category is locked
(`readOnly`).

The only third-party content is **Chart.js from jsDelivr** on the Salary
page, in the opt-in `external` category: its `<script>` tags carry
`type="text/plain" data-category="external"`, so nothing is requested from
jsDelivr before consent and the salary table works without it. First display
offers **Tout refuser / Personnaliser / Tout accepter** at the same level;
the permanent **Gérer mes cookies** footer link reopens preferences at any
time, and changing the `external` category reloads the page so withdrawal
takes effect immediately.

To upgrade the library, replace the vendored files with the new release's
`dist/cookieconsent.umd.js`, `dist/cookieconsent.css` and `LICENSE`, rename
the directory to the new version, and update the references in
`web/templates/layout/default.php`, the config header, this section and
`web/tests/TestCase/View/CookieConsentTest.php`.

## Cache and sensitive data

* **No user/budget data is cached.** The CakePHP `Cache` adapters
  (`web/config/app.php`) hold only framework data (translations, model
  metadata). Dashboard, salary, statement and export responses are sent
  with `Cache-Control: no-store, private`, and the app uses no
  `localStorage`/`sessionStorage`/IndexedDB, so budget data is not kept
  in the browser cache or storage (shared-device safety). The security
  notice in the page footer and on the upload page states this to the user.
* **Bank credentials are never asked for.** The only bank input is the
  statement file (CSV/TXT/PDF) or pasted text the user provides herself;
  it is processed in memory / a temp file and never stored (see above).
  Tests and simulations must use synthetic data only — never commit a
  real statement, account number or credential.

## Tests

```sh
cd web && vendor/bin/phpunit
cd api && pip install -r requirements-dev.txt && python -m pytest
```

## Not implemented yet (see the functional specification)

Fixed costs, income (gross → net) and transport models and the budget/statement reconciliation, history charts,
XLSX export, `legacy:import`, settings screen, drag-and-drop rule ordering (up/down buttons are provided).
