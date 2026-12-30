# The Elpan provisioning module for WHMCS (README.md, "Development").

PHP ?= php
COMPOSER ?= composer
VERSION := $(shell git describe --tags --always --dirty 2>/dev/null || echo unknown)

# Where `make sync` copies the module: a WHMCS's modules/servers/elpan/,
# as an rsync destination. Set it in Makefile.local (not committed).
DESTINATION ?=

-include Makefile.local

.PHONY: all check lint phpstan test logo dist sync clean

all: check

vendor/autoload.php: composer.json composer.lock
	$(COMPOSER) install --quiet
	@touch $@

# Before every commit: syntax, PHPStan at level max for PHP 8.1, the tests.
check: lint phpstan test

lint:
	@find modules tests -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l -d display_errors=1 >/dev/null

phpstan: vendor/autoload.php
	$(PHP) vendor/bin/phpstan analyse --no-progress

test: vendor/autoload.php
	$(PHP) vendor/bin/phpunit

# WHMCS's module logo, from the brand's lockup (elpan-branding
# consumers.conf copies assets/elpan-lockup.svg here): 62 high, as WHMCS's
# sample module's. Needs rsvg-convert (librsvg).
logo: modules/servers/elpan/logo.png

modules/servers/elpan/logo.png: assets/elpan-lockup.svg
	rsvg-convert -h 62 $< -o $@

# The release archive: modules/ as committed, to unpack in WHMCS's root.
dist:
	@mkdir -p dist
	git archive --format=zip HEAD modules > dist/.tmp.zip
	mv dist/.tmp.zip dist/elpan-whmcs-$(VERSION).zip
	@echo dist/elpan-whmcs-$(VERSION).zip

sync:
	@test -n "$(DESTINATION)" || { echo 'Set DESTINATION in Makefile.local (user@whmcs:/path/to/whmcs/modules/servers/elpan/).' >&2; exit 2; }
	rsync -av --delete modules/servers/elpan/ $(DESTINATION)

clean:
	rm -rf dist .phpunit.cache
