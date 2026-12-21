# grocycompanion — checks and packaging for the Nextcloud app
#
# The app lives at the root of this repository (app id grocycompanion).
# `make package` produces the official Nextcloud app-store layout: a
# .tar.gz with exactly one top-level directory named after the app id
# (grocycompanion/), containing runtime files only — no dev tooling, no
# node_modules.

APP_ID   := grocycompanion
VERSION  := $(shell sed -n 's/^\s*<version>\(\S*\)<\/version>$$/\1/p' appinfo/info.xml)
DIST_DIR := build
PKG      := $(DIST_DIR)/$(APP_ID)-$(VERSION).tar.gz

# Everything that is not a runtime file must not ship inside the package.
# Runtime files are: appinfo/, img/, js/, css/, lib/, templates/ — they
# are staged into a temp dir so the tarball keeps the app-store layout
# (single top-level directory named after the app id).
RUNTIME_DIRS := appinfo img js css lib templates

.PHONY: all build test lint package verify check install clean help
.PHONY: nc-up nc-down nc-down-hard nc-deploy grocy-zip grocy-image grocy-image-force grocy-up nc-test-integration nc-test-functional

all: package

## build: (re)build the Vue front end into js/ and css/
build:
	npm ci && npm run build

## test: run the standalone decimal/JSON/pipeline test suite
test:
	php tests/run.php

## lint: php -l every PHP file in the app
lint:
	@find . -name '*.php' -not -path './node_modules/*' -print \
		| xargs -n1 php -l >/dev/null && echo "php -l: all files clean"

## package: app-store-compatible, reproducible tarball at $(PKG)
# --sort/name/owner/group/mtime + gzip -n make the bytes deterministic for
# a given source tree (reproducible-builds style).
package: build
	rm -rf $(DIST_DIR)
	mkdir -p $(DIST_DIR)/pkg/$(APP_ID)
	cp -r $(RUNTIME_DIRS) $(DIST_DIR)/pkg/$(APP_ID)/
	tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='@0' \
		-C $(DIST_DIR)/pkg -cf $(DIST_DIR)/$(APP_ID).tar $(APP_ID)
	gzip -9n $(DIST_DIR)/$(APP_ID).tar
	rm -rf $(DIST_DIR)/pkg
	@mv $(DIST_DIR)/$(APP_ID).tar.gz $(PKG)
	@echo "wrote $(PKG) ($$(du -h $(PKG) | cut -f1), $$(tar -tzf $(PKG) | grep -c .) entries)"

## verify: check the package has the layout the app store expects
# The listing is dumped to a file once and the checks read the file:
# piping tar into head/grep -q — which exit at the first line they
# need — closes the pipe under tar, which prints "tar: stdout: write
# error" (harmless, but noise in the release logs; a timing race — a
# listing that fits the pipe buffer never shows it).
LISTING := $(DIST_DIR)/listing
verify: package
	@tar -tzf $(PKG) > $(LISTING)
	@echo "--- first entries ---"
	@head -8 $(LISTING)
	@grep -q '^$(APP_ID)/appinfo/info.xml$$' $(LISTING) \
		&& echo "OK: $(APP_ID)/appinfo/info.xml present" \
		|| { echo "FAIL: appstore layout broken"; exit 1; }
	@grep -qv '^$(APP_ID)/' $(LISTING) \
		&& { echo "FAIL: entries outside $(APP_ID)/"; exit 1; } \
		|| echo "OK: every entry is inside $(APP_ID)/"
	@grep -qE 'node_modules|/src/|/tests/|/vendor/|test-results|\.gitignore|package(-lock)?\.json|composer(-lock)?\.json|vite\.|phpunit|playwright' $(LISTING) \
		&& { echo "FAIL: dev files leaked into the package"; exit 1; } \
		|| echo "OK: no dev files in the package"

## check: full evidence pass (tests + lint + package layout)
check: test lint verify

## install: unpack the package into a Nextcloud instance's apps/ directory
install: package
	@test -n '$(NC_APPS_DIR)' \
		|| { echo 'usage: make install NC_APPS_DIR=/path/to/nextcloud/apps'; exit 1; }
	mkdir -p $(NC_APPS_DIR)
	rm -rf $(NC_APPS_DIR)/$(APP_ID)
	tar -xzf $(PKG) -C $(NC_APPS_DIR)
	@echo "installed to $(NC_APPS_DIR)/$(APP_ID) — enable with: occ app:enable $(APP_ID) (or in the UI)"

## clean: remove all generated files (package, built front end, node_modules)
clean:
	rm -rf $(DIST_DIR) js css node_modules

# --- Local dev stack (podman) --------------------------------------------------
#
# Throwaway Nextcloud 35 (sqlite, no external DB) plus a real Grocy
# container — both on a shared podman network, so the NC container
# reaches Grocy by container name (http://grocy):
#
#   make nc-up        start Nextcloud on grocy-net
#   make grocy-image  build the local grocy-deb image (Debian base; see ci/grocy-deb/)
#   make grocy-up     start real Grocy (grocy-deb) on grocy-net
#   make nc-deploy    ship the current package into the container, re-enable
#   make nc-down      stop the stack (data kept in the grocy-nc-data / grocy-data volumes)
#   make nc-down-hard stop + remove containers, volumes and the network
#
# Grocy boots fresh: log in with admin / admin at
# http://localhost:8090 and create an API key under Settings → "Manage API
# keys" — that key (plus http://grocy as the base URL) goes into the app's
# per-user settings.
#
# Gotcha: the nextcloud image's entrypoint only auto-installs a fresh
# instance when SQLITE_DATABASE (or MYSQL_*/POSTGRES_*) is set —
# NEXTCLOUD_ADMIN_USER/PASSWORD alone do NOT trigger the install; without
# the var you get the setup wizard instead of a ready login.
#
# Gotcha: containers on podman's default pasta networking cannot be attached
# to a network later ("pasta is not supported"), so both containers must be
# created with --network grocy-net; a container started without it has to be
# recreated (its data volume keeps all state).

NC_IMAGE  ?= docker.io/nextcloud:35
NC_NAME   ?= grocy-nc
NC_PORT   ?= 8080
NC_ADMIN  ?= admin
NC_PASS   ?= grocy-test-2026
NC_DATA   ?= grocy-nc-data

# Local image: unmodified Grocy on a Debian base (see ci/grocy-deb/ and the
# rationale in Development.md — the Alpine images' SQLite 3.53.4 makes the
# recipe CTE queries ~30 s slow). Its app code is the official release
# archive for GROCY_VERSION (self-contained; linuxserver publishes no 4.8.1
# image), downloaded into ci/grocy-deb/dist/ — sha256-checked, git-ignored —
# by `make grocy-zip` before the image build.
GROCY_VERSION   ?= 4.8.1
GROCY_IMAGE     ?= grocy-deb:$(GROCY_VERSION)
GROCY_ZIP_SHA256 ?= 5fa8724ae2441f327c319c9b21ff2e583f09d9458f77f44cc78ff980d6e938e0
GROCY_DEB_DIR   ?= ci/grocy-deb
GROCY_NAME     ?= grocy
GROCY_PORT     ?= 8090
GROCY_DATA     ?= grocy-data

# Shared network so the NC container can reach Grocy by container name.
NC_NET ?= grocy-net

## nc-up: start the local Nextcloud (podman)
nc-up:
	@if ! podman network exists $(NC_NET); then \
		podman network create $(NC_NET); \
	fi
	@if podman container exists $(NC_NAME) >/dev/null; then \
		if [ "$$(podman inspect -f '{{.State.Running}}' $(NC_NAME))" = "true" ]; then \
			echo "$(NC_NAME) already running"; \
		else \
			echo "$(NC_NAME) exists — starting"; podman start $(NC_NAME); \
		fi; \
	else \
		podman run -d --name $(NC_NAME) \
			--network $(NC_NET) \
			-p $(NC_PORT):80 \
			-v $(NC_DATA):/var/www/html \
			-e NEXTCLOUD_ADMIN_USER=$(NC_ADMIN) \
			-e NEXTCLOUD_ADMIN_PASSWORD=$(NC_PASS) \
			-e SQLITE_DATABASE=owncloud.db \
			$(NC_IMAGE); \
	fi
	@echo "waiting for Nextcloud to come up (first boot can take a while) …"
	@i=0; while [ $${i} -lt 90 ]; do \
		if curl -sf -o /dev/null -u $(NC_ADMIN):$(NC_PASS) http://localhost:$(NC_PORT)/status.php; then break; fi; \
		i=$$((i+1)); sleep 2; \
	done
	@curl -sf -o /dev/null -u $(NC_ADMIN):$(NC_PASS) http://localhost:$(NC_PORT)/status.php \
		|| { echo "FAIL: Nextcloud did not come up (see: podman logs $(NC_NAME))"; exit 1; }
	@echo "Nextcloud is up: http://localhost:$(NC_PORT) — login $(NC_ADMIN) / $(NC_PASS)"

## nc-deploy: install the current package into the local instance
# After deploying, it bumps the theming cachebuster, which is appended
# to every asset's ?v= (?v=<version hash>-<buster>): the URLs change on
# every deploy, so browsers refetch the bundles even when the app
# version is unchanged. Release versions are still bumped per
# AGENTS.md → Releasing; the dev stack no longer needs a bump per
# deploy for cache-busting.
nc-deploy: package
	podman cp $(PKG) $(NC_NAME):/tmp/g.tar.gz
	podman exec $(NC_NAME) sh -c "rm -rf /var/www/html/apps/$(APP_ID) && tar -xzf /tmp/g.tar.gz -C /var/www/html/apps/ && rm /tmp/g.tar.gz"
	# The reproducible package stamps file mtimes to 1970; without real
	# mtimes Apache serves a constant ETag and browsers holding a
	# same-version cache (?v= is unchanged) never revalidate — and
	# OPcache (validate_timestamps on, revalidate_freq 60) keeps a
	# same-mtime stale routes.php/GrocyController.php compiled, so
	# changed PHP files (new routes, new controller methods) never take
	# effect until the container restarts. Real mtimes fix both: the
	# browsers revalidate, and OPcache revalidates within the window.
	podman exec $(NC_NAME) sh -c "find /var/www/html/apps/$(APP_ID) -type f -exec touch {} +"
	-podman exec $(NC_NAME) php occ app:disable $(APP_ID)
	podman exec $(NC_NAME) php occ app:enable $(APP_ID)
	# Fresh cachebuster value = every asset URL on the stack changes =
	# the browsers refetch, same version or not (the version-hash part
	# of ?v= is unchanged by a same-version redeploy, and the cache is
	# immutable).
	podman exec $(NC_NAME) php occ config:app:set theming cachebuster --value=$(shell date +%s)
	@echo "deployed $(APP_ID) $(VERSION) — open http://localhost:$(NC_PORT)/apps/$(APP_ID)/"

## grocy-zip: the official Grocy release archive the grocy-deb image is built
# from — downloaded once into $(GROCY_DEB_DIR)/dist/ (git-ignored) and
# sha256-checked on every use (a mismatch deletes the archive).
GROCY_ZIP := $(GROCY_DEB_DIR)/dist/grocy_$(GROCY_VERSION).zip

grocy-zip:
	@mkdir -p $(GROCY_DEB_DIR)/dist
	@if [ ! -f $(GROCY_ZIP) ]; then \
		echo "downloading Grocy $(GROCY_VERSION) …"; \
		curl -fsSL -o $(GROCY_ZIP).part 'https://github.com/grocy/grocy/releases/download/v$(GROCY_VERSION)/grocy_$(GROCY_VERSION).zip' \
		&& mv $(GROCY_ZIP).part $(GROCY_ZIP); \
	else \
		echo "$(GROCY_ZIP) present"; \
	fi
	@echo "$(GROCY_ZIP_SHA256)  $(GROCY_ZIP)" | sha256sum -c --quiet \
		|| { echo "FAIL: $(GROCY_ZIP) does not match the expected sha256" >&2; rm -f $(GROCY_ZIP); exit 1; }
	@echo "$(GROCY_ZIP): sha256 ok"

## grocy-image: build the local Grocy image if it is missing
# The unmodified Grocy code is the official release archive (see
# grocy-zip); the image adds a Debian-based runtime (fast SQLite) around
# it. Use grocy-image-force to rebuild it.
grocy-image: grocy-zip
	@if ! podman image exists $(GROCY_IMAGE) >/dev/null 2>&1; then \
		podman build -t $(GROCY_IMAGE) $(GROCY_DEB_DIR); \
	else \
		echo "$(GROCY_IMAGE) present"; \
	fi

## grocy-image-force: rebuild the local Grocy image
grocy-image-force: grocy-zip
	podman build -t $(GROCY_IMAGE) $(GROCY_DEB_DIR)

## grocy-up: start a real Grocy container on the shared dev network
# Fresh DB: first login is admin / admin. After that, create an API key
# (Grocy → Settings → "Manage API keys") — the app needs the key and the
# in-network base URL http://grocy (NOT http://localhost:8090, which only
# resolves on the host).
grocy-up: grocy-image
	@if ! podman network exists $(NC_NET); then \
		podman network create $(NC_NET); \
	fi
	@if podman container exists $(GROCY_NAME) >/dev/null; then \
		if [ "$$(podman inspect -f '{{.State.Running}}' $(GROCY_NAME))" = "true" ]; then \
			echo "$(GROCY_NAME) already running"; \
		else \
			echo "$(GROCY_NAME) exists — starting"; podman start $(GROCY_NAME); \
		fi; \
	else \
		podman run -d --name $(GROCY_NAME) \
			--network $(NC_NET) \
			-p 127.0.0.1:$(GROCY_PORT):80 \
			-v $(GROCY_DATA):/config \
			-e TZ=Etc/UTC \
			$(GROCY_IMAGE); \
	fi
	@echo "waiting for Grocy to come up …"
	@i=0; while [ $${i} -lt 30 ]; do \
		if curl -s -o /dev/null http://localhost:$(GROCY_PORT)/; then break; fi; \
		i=$$((i+1)); sleep 2; \
	done
	@curl -s -o /dev/null http://localhost:$(GROCY_PORT)/ \
		|| { echo "FAIL: grocy did not come up (see: podman logs $(GROCY_NAME))"; exit 1; }
	@echo "Grocy is up: http://localhost:$(GROCY_PORT) — first login admin / admin"
	@echo "the NC container reaches it at http://$(GROCY_NAME) (network $(NC_NET))"

## nc-test-integration: run the L2 integration suite IN the running NC
# container (in-process against the real server). nc-deploy wipes the
# dev tree, so this re-copies tests/ + vendor/ + the integration config
# first (removing stale copies — podman cp into an existing directory
# nests the source inside it).
nc-test-integration:
	podman exec $(NC_NAME) sh -c "rm -rf /var/www/html/apps/$(APP_ID)/tests /var/www/html/apps/$(APP_ID)/vendor"
	podman cp tests $(NC_NAME):/var/www/html/apps/$(APP_ID)/tests
	podman cp vendor $(NC_NAME):/var/www/html/apps/$(APP_ID)/vendor
	podman cp phpunit-integration.xml $(NC_NAME):/var/www/html/apps/$(APP_ID)/phpunit-integration.xml
	podman cp composer.json $(NC_NAME):/var/www/html/apps/$(APP_ID)/composer.json
	podman exec -w /var/www/html/apps/$(APP_ID) $(NC_NAME) php vendor/bin/phpunit -c phpunit-integration.xml

## nc-test-functional: run the L3 functional suite from the HOST against
# the local stack (real HTTP: login → endpoints → import, verified on
# the Grocy side). The stack must be up: make nc-up && make grocy-up.
nc-test-functional:
	php vendor/bin/phpunit -c phpunit-functional.xml

## nc-down: stop the local stack (keeps the data volumes)
nc-down:
	-podman stop $(NC_NAME) $(GROCY_NAME)

## nc-down-hard: stop + remove containers, data volumes and the network
nc-down-hard:
	-podman rm -f $(NC_NAME) $(GROCY_NAME)
	-podman volume rm $(NC_DATA) $(GROCY_DATA)
	-podman network rm $(NC_NET)

## help: list targets
help:
	@grep -E '^## ' $(MAKEFILE_LIST) | sed 's/^## /  /'
