# Development

How to build, package, test, and run this project. The app lives at
the root of this repository (app id `grocyimporter`); the `Makefile`
drives everything.

Related docs: `NCSPEC.md` (the app's full specification), `NCTESTS.md`
(the test suite and CI), `AGENTS.md` (project lore and procedures).

## Building the front end

The built front end (`js/` — entry bundles + `assets/` locale chunks,
and `css/` — one shared stylesheet under both stable entry names) is
**generated** and git-ignored; nothing pre-built is committed. From a
fresh checkout, build it before installing the app as a folder:

```sh
npm ci && npm run build
```

The templates load the bundles via `Util::addScript('grocyimporter',
'grocyimporter-main')` and `Util::addStyle('grocyimporter',
'grocyimporter-main')` — the server appends `js/` / `css/` and the file
extension itself (verified against the nextcloud/server v30.0.17 →
v35.0.3 `CSSResourceLocator`/`JSResourceLocator` sources).

## Packaging and checks

The root `Makefile` produces an app-store-compatible, **reproducible**
tarball with runtime files only — no `node_modules/`, `vendor/`,
`src/`, `tests/`, or other dev tooling:

```sh
make package   # → build/grocyimporter-<version>.tar.gz (version read from appinfo/info.xml)
make verify    # checks the package layout the app store expects
make check     # tests + lint + package layout
make install NC_APPS_DIR=/path/to/nextcloud/apps   # unpack into an instance
```

## Tests

```sh
make test                      # standalone pipeline/queue/config runner (no server, no composer)
composer run test:unit         # PHPUnit unit suite (OCP stubs)
make nc-test-integration       # in-process integration, in the running Nextcloud container
make nc-test-functional        # host-side functional tests (real HTTP + real Grocy)
npx playwright test            # E2E, browser (add GI_E2E_CHROMIUM=/path/to/chromium
                               # where Playwright's browser download is unreachable)
```

CI runs all of this (lint, PHPUnit across the NC 30–35 matrix,
Playwright) — see `NCTESTS.md` §5 and `.github/workflows/`.

## Local end-to-end stack (podman)

```sh
make nc-up        # Nextcloud 34 (sqlite) on grocy-net, http://localhost:8080 — admin / grocy-test-2026
make grocy-up     # Grocy on grocy-net, http://localhost:8090 (fresh DB: first login admin / admin)
make nc-deploy    # ship build/grocyimporter-<version>.tar.gz in and re-enable
```

Both containers share `grocy-net`, so the NC container reaches Grocy by
container name: `http://grocy`. Create an API key in Grocy, add some
products/locations, then set base URL `http://grocy` and the key under
**Settings → Personal settings → Grocy Importer** and type rows into the
queue grid on the app page.

Pitfalls found the hard way (documented so they are not rediscovered):

- **`SQLITE_DATABASE`**: the nextcloud image's entrypoint only
  auto-installs a fresh instance when `SQLITE_DATABASE` (or the
  `MYSQL_*`/`POSTGRES_*` vars) is set — `NEXTCLOUD_ADMIN_USER` /
  `NEXTCLOUD_ADMIN_PASSWORD` alone do **not** trigger the install (you
  get the setup wizard instead of a ready login). `make nc-up` sets it.
- **Cache buster / version bumps**: Nextcloud appends `?v=<hash of the
  app version>` to app assets and caches them for ~182 days — but only
  while the system `debug` setting is **off** (in debug mode the suffix
  is omitted entirely). Bump `<version>` in
  `appinfo/info.xml` (and keep `package.json` in sync —
  `AGENTS.md` → Releasing) on every `make nc-deploy`, and keep `debug`
  off, or the browser keeps using stale JS.
- **pasta networking**: podman's default networking (pasta) cannot be
  attached to a user-defined network later (`podman network connect`
  fails with "pasta is not supported"). Both containers are therefore
  created with `--network grocy-net`; a container started without it has
  to be recreated — its data volume (`grocy-nc-data`, `grocy-data`)
  keeps all state, so a recreate is cheap.

`make nc-down` stops both containers (data kept in the volumes);
`make nc-down-hard` removes the containers, both volumes and the
`grocy-net` network.

## Compatibility notes (Nextcloud 30–35)

- `lib/AppInfo/Application.php` follows the current
  `IBootstrap` contract (like the official Contacts app): the server
  instantiates the class with **no arguments** and then calls
  `register()` / `boot()` — a constructor with required arguments makes
  the app fail to boot (`ArgumentCountError` in
  `ServerContainer::getAppContainer`) and the app never appears.
- Navigation is declared in `appinfo/info.xml`
  (`<navigations>`); only the personal settings section is registered
  from PHP via `OCP\Settings\IManager`.
- Initial state is provided with
  `OCP\AppFramework\Services\IInitialState` (present since NC 20 and
  still current); the long-removed `OCP\Util::initialState()` is not
  used. The DI container binds the service to the app id
  `grocyimporter`, so both front ends read
  `loadState('grocyimporter', …)`.
- The personal settings section and form implement
  `OCP\Settings\IIconSection` / `OCP\Settings\ISettings` — the abstract
  `OCP\Settings\Section` / `Settings` base classes were removed from
  the server, and the classic `ISettings::getForm()` mechanism is still
  rendered by the bundled `settings` app on 30–35.
- `npm install` prints one `EBADENGINE` warning
  (`@nextcloud/files@4.1.1` wants node ≥ 24; it is pulled in only as a
  peer of the `@nextcloud/vue` chain and never imported) plus two
  upstream deprecation warnings. All three are expected; `npm audit`
  reports 0 vulnerabilities.
