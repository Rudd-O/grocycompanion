# Development

How to build, package, test, and run this project. The app lives at
the root of this repository (app id `grocycompanion`); the `Makefile`
drives everything.

Related docs: `NCSPEC.md` (the app's full specification), `NCTESTS.md`
(the test suite and CI), `AGENTS.md` (project lore and procedures).

## Host software required

All of it is needed to run the full test suite; the per-suite column says
who uses it.

| Software | Version | Used by |
|---|---|---|
| Node.js | ≥ 22 (npm ships with it) | the front-end build (`npm ci && npm run build`), the L4 Playwright runner |
| PHP | ≥ 8.3 (the Nextcloud 35 floor), with `ext-bcmath` and `ext-curl` | the L1 standalone runner, the L2/L3/L4-host PHPUnit suites (bcmath: exact amounts; curl: the L3 functional suite and the stack scripts) |
| Composer | any recent | **required for development**: it installs `vendor/` — PHPUnit and the `nextcloud/ocp` dev dependency that the L2 unit/PHPUnit suites load (`composer install`) |
| podman | recent | the local end-to-end stack (L2 in-process tests run inside the NC container; L3/L4 talk to it) |
| curl | recent | `Makefile` stack health checks, the Grocy seed script |
| jq | recent | the Grocy seed script (`ci/seed-grocy.sh`) |
| Chromium | system binary or Playwright's download | the L4 browser suite (this host: the system Chromium, see §Tests) |

What the suites install/use during testing:

- `npm ci` → `node_modules/` (Vite, `@nextcloud/vue`, `@playwright/test`);
- `composer install` → `vendor/` (PHPUnit, `nextcloud/ocp`);
- podman pulls `docker.io/nextcloud:35` for the stack; the Grocy image
  `grocy-deb:4.8.1` is **built locally** from `ci/grocy-deb/`
  (`make grocy-image`; `make grocy-zip` downloads the official Grocy
  4.8.1 release archive — sha256-checked — into `ci/grocy-deb/dist/`,
  git-ignored; the archive is self-contained, its dependencies vendored
  under `packages/`). No registry publishes a 4.8.1 image (linuxserver
  stops at 4.8.0). Why Debian: the Alpine-based grocy images ship
  `sqlite-libs 3.53.4`, in which the CTE queries against
  `recipes_pos_resolved` take ~30 s per recipe; on Debian's SQLite 3.46.1
  the same queries run in ~0.06 s (measured on the same database).
- Playwright either downloads its own browser (`npx playwright
  install`) or launches a system Chromium via
  `GI_E2E_CHROMIUM=/path/to/chromium`.

## Building the front end

The built front end (`js/` — entry bundles + `assets/` locale chunks,
and `css/` — one stylesheet per entry) is **generated** and
git-ignored; nothing pre-built is committed. From a fresh checkout,
build it before installing the app as a folder:

```sh
npm ci && npm run build
```

The templates load the bundles via `Util::addScript('grocycompanion',
'grocycompanion-main')` and `Util::addStyle('grocycompanion',
'grocycompanion-main')` — the server appends `js/` / `css/` and the file
extension itself (verified against the nextcloud/server v30.0.17 →
v35.0.3 `CSSResourceLocator`/`JSResourceLocator` sources).

The views import `@nextcloud/vue` components through per-component
subpath imports (`@nextcloud/vue/components/NcButton`, …) rather than
the package's barrel entry, so each entry's bundle contains only the
components its screens render (the app page ships about 356 kB of JS
and 61 kB of CSS; the barrel import pulled the whole library, about
2 MB). Each entry's stylesheet therefore ships under its own name,
and the build's CSS-naming step keeps the two files separate — the
first entry's build may clear `css/`, the second must not.

## Packaging and checks

The root `Makefile` produces an app-store-compatible, **reproducible**
tarball with runtime files only — no `node_modules/`, `vendor/`,
`src/`, `tests/`, or other dev tooling:

```sh
make package   # → build/grocycompanion-<version>.tar.gz (version read from appinfo/info.xml)
make verify    # checks the package layout the app store expects
make check     # tests + lint + package layout
make install NC_APPS_DIR=/path/to/nextcloud/apps   # unpack into an instance
```

Releases are automated: pushing a version tag (`v*`, matching
`<version>` in `appinfo/info.xml` and `package.json`) runs
`.github/workflows/release.yml`, which checks the tag against both
version files, runs the same `make verify` package build, and publishes
a GitHub release carrying the tarball (release notes: the `CHANGES.md`
entry for that version). The workflow also runs manually — Actions →
Release → **Run workflow** with the tag as an input, or
`gh workflow run release.yml -f tag=vX.Y.Z`: the workflow definition
runs from the default branch while the app is checked out from the
input tag, so even tags cut before the workflow existed can be released
(GitHub only dispatches a ref whose own copy of the workflow declares
the trigger). Users install that tarball (README.md →
Installation). The workflow runs no tests — the lint / PHPUnit /
Playwright workflows cover the code — and does not sign or push to the
Nextcloud app store.

## Tests

```sh
composer install            # vendor/ (PHPUnit + nextcloud/ocp) — required for the suites below
make test                   # L1 standalone pipeline/queue/config/overview runner (no server, no composer)
composer run test:unit      # L2 PHPUnit unit suite (OCP stubs)
make nc-test-integration    # L2 in-process integration, in the running Nextcloud container
make nc-test-functional     # L3 host-side functional tests (real HTTP + real Grocy)
GI_E2E_CHROMIUM=/usr/bin/chromium-browser npx playwright test   # L4 E2E, browser
```

On this host the Playwright CDN browser download is unreachable — always
use the system Chromium (`GI_E2E_CHROMIUM=/usr/bin/chromium-browser`);
anywhere else, `npx playwright install` first.

CI runs all of this (lint, PHPUnit and Playwright on Nextcloud 35 +
Grocy 4.8.1) — see `NCTESTS.md` §5 and `.github/workflows/`.

## Local end-to-end stack (podman)

```sh
make nc-up        # Nextcloud 35 (sqlite) on grocy-net, http://localhost:8080 — admin / grocy-test-2026
make grocy-image  # build the local grocy-deb:4.8.1 image (ci/grocy-deb/; no-op if present)
make grocy-up     # Grocy on grocy-net, http://localhost:8090 (fresh DB: first login admin / admin)
ci/seed-grocy.sh  # seed Grocy deterministically (units, locations, products,
                  # conversions, stock lots, chores; the suites' expected data)
make nc-deploy    # ship build/grocycompanion-<version>.tar.gz in and re-enable;
                  #   bump the theming cachebuster so every deploy busts
                  #   the browser cache (same version or not)
```

Both containers share `grocy-net`, so the NC container reaches Grocy by
container name: `http://grocy`. Create an API key in Grocy (or let the
seed script use its default), then set base URL `http://grocy` and the
key under **Settings → Personal settings → Grocy companion** and type
rows into the queue grid on the Bulk import screen.

Pitfalls found the hard way (documented so they are not rediscovered):

- **`SQLITE_DATABASE`**: the nextcloud image's entrypoint only
  auto-installs a fresh instance when `SQLITE_DATABASE` (or the
  `MYSQL_*`/`POSTGRES_*` vars) is set — `NEXTCLOUD_ADMIN_USER` /
  `NEXTCLOUD_ADMIN_PASSWORD` alone do **not** trigger the install (you
  get the setup wizard instead of a ready login). `make nc-up` sets it.
- **Cache buster / version bumps**: the server's `.htaccess` caches every
  `.js`/`.css` for ~182 days (`max-age=15778463`, plus `immutable` when
  the URL carries `?v=`) — debug mode or not. The `?v=` suffix is the
  only cache buster, and it has two parts: `?v=<version hash>-<theming
  cachebuster>`. The version hash is `md5(<version>)[0:8]` for app
  styles and `md5` over all installed apps' versions plus the server
  version (`TemplateLayout::$versionHash`) for app scripts, so a
  `<version>` bump changes both; the theming cachebuster
  (`occ config:app:set theming cachebuster …`) is appended to every app
  asset URL on the instance. `make nc-deploy` sets the cachebuster to a
  fresh timestamp after deploying, so every deploy — same version or
  not — changes every asset URL and the browsers refetch the bundles; a
  deploy by other means at an unchanged version busts nothing (same
  URLs, `immutable`) — hard-reload, bump the version, or bump the
  cachebuster. Release versions are bumped per `AGENTS.md` → Releasing.
  Keep the system `debug` setting **off**: in debug mode the `?v=`
  suffix is omitted entirely (`TemplateLayout::getVersionHashSuffix()`
  returns `''`, for Chrome workspace mapping) while the ~182-day cache
  headers remain — constant URLs cached for months, stale JS with no
  way to bust it. A tab left open across a deploy keeps running the old
  bundle until reloaded; a plain reload picks up the new `?v=` URLs (no
  cache clearing needed).
- **pasta networking**: podman's default networking (pasta) cannot be
  attached to a user-defined network later (`podman network connect`
  fails with "pasta is not supported"). Both containers are therefore
  created with `--network grocy-net`; a container started without it has
  to be recreated — its data volume (`grocy-nc-data`, `grocy-data`)
  keeps all state, so a recreate is cheap.
- **GNU date in the seed script**: `date -d "-14"` fails; the script's
  `date_offset` helper uses `date -d "N days ago"` /
  `date -d "today + N days"` (BSD `date` has none of these forms).
- **Deploying an older `grocy.db` into the stack**: Grocy runs its schema
  migrations from the web UI's system page (`SystemController::Root`),
  which sits behind the login — a database from before migration 256 fails
  web login with `table sessions has no column named token_type` (the
  session insert wants the new schema) while the API keeps working (it
  never touches `sessions`). The `grocy-deb` image's entrypoint escapes
  this: it runs `DatabaseMigrationService::MigrateDatabase()` at container
  boot, before the first web login, so an older DB is migrated in place
  (hit 2026-12-12 with a pre-256 production dump, before the boot
  migration existed). On an image without a boot migration, apply the
  pending migrations by hand before the first login — run each missing
  `migrations/0NNN.sql` as one statement batch and then
  `INSERT INTO migrations (migration) VALUES (NNN)`, the bookkeeping
  `DatabaseMigrationService` uses.
- **Grocy image / slow recipe queries**: the Alpine-based grocy images
  (linuxserver, bbx0) ship `sqlite-libs 3.53.4`, in which the CTE queries
  against `recipes_pos_resolved` take ~30 s per recipe. Debian's SQLite
  3.46.1 runs the same query in ~0.06 s on the same database. The stack
  therefore uses a local `grocy-deb` image (`ci/grocy-deb/`, Debian
  trixie / official `php:8.5-fpm`) that wraps the **unmodified** Grocy
  code — the official release archive (`make grocy-zip`; no registry
  publishes a 4.8.1 image). If the upstream fix changes, rebuild with
  `make grocy-image-force`.

`make nc-down` stops both containers (data kept in the volumes);
`make nc-down-hard` removes the containers, both volumes and the
`grocy-net` network.

## Compatibility notes (Nextcloud 35)

- `lib/AppInfo/Application.php` follows the current
  `IBootstrap` contract (like the official Contacts app): the server
  instantiates the class with **no arguments** and then calls
  `register()` / `boot()` — a constructor with required arguments makes
  the app fail to boot (`ArgumentCountError` in
  `ServerContainer::getAppContainer`) and the app never appears.
- Navigation is declared in `appinfo/info.xml`
  (`<navigations>`); only the personal settings section is registered
  from PHP via `OCP\Settings\IManager`. The app's own sidebar is the
  internal `NcAppNavigation` (Overview / Bulk import), not a
  navigation entry.
- Initial state is provided with
  `OCP\AppFramework\Services\IInitialState` (present since NC 20 and
  still current); the long-removed `OCP\Util::initialState()` is not
  used. The DI container binds the service to the app id
  `grocycompanion`, so both screens read
  `loadState('grocycompanion', …)`.
- The personal settings section and form implement
  `OCP\Settings\IIconSection` / `OCP\Settings\ISettings` — the abstract
  `OCP\Settings\Section` / `Settings` base classes were removed from
  the server, and the classic `ISettings::getForm()` mechanism is still
  rendered by the bundled `settings` app on 35.
- Per-user configuration and the queue are stored via
  `OCP\Config\IUserConfig` (NC 32+): the `IConfig` user-value methods
  (`setUserValue` / `getUserValue` / `deleteUserValue`) are deprecated
  since NC 33 and are not used.
- `npm install` prints one `EBADENGINE` warning
  (`@nextcloud/files@4.1.1` wants node ≥ 24; it is pulled in only as a
  peer of the `@nextcloud/vue` chain and never imported) plus two
  upstream deprecation warnings. All three are expected; `npm audit`
  reports 0 vulnerabilities.
