PHP_IMAGE ?= php:8.3-cli
RUN = docker run --rm -v "$(CURDIR)":/app:z -w /app $(PHP_IMAGE)
WP = docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR)":/app:z -w /app wordpress:cli-php8.3 wp
FILES = views-for-metrika.php uninstall.php includes languages readme.txt LICENSE

.PHONY: test lint zip i18n mo

test:
	$(RUN) php tests/run.php

lint:
	$(RUN) sh -c 'for f in *.php includes/*.php tests/*.php; do php -l "$$f" >/dev/null || exit 1; done; echo ok'

# Strings → languages/views-for-metrika.pot; after updating a .po, `make mo`
i18n:
	$(WP) i18n make-pot . languages/views-for-metrika.pot --slug=views-for-metrika --domain=views-for-metrika --exclude=tests,build --headers='{"Report-Msgid-Bugs-To":"https://github.com/sysblok/views-for-metrika/issues"}'

mo:
	$(WP) i18n make-mo languages
	$(WP) i18n make-php languages

# The installable plugin: views-for-metrika/ with the runtime files only
zip:
	rm -rf build && mkdir -p build/views-for-metrika
	cp -R $(FILES) build/views-for-metrika/
	cd build && zip -qr ../views-for-metrika.zip views-for-metrika
	rm -rf build
