# Keyless test image: PHP + APCu, enabled for the CLI so PHPUnit can use it.
#   docker build -t keyless-php82-apcu tests/Keyless/docker
#   docker build -t keyless-php74-apcu --build-arg PHP_IMAGE=php:7.4-cli tests/Keyless/docker
#   docker run --rm -v "$PWD":/app -w /app keyless-php82-apcu vendor/bin/phpunit tests/Keyless
# APCu is built from its GitHub release tag (the same code PECL ships).
ARG PHP_IMAGE=php:8.2-cli
FROM ${PHP_IMAGE}
ARG APCU_VERSION=5.1.24
RUN mkdir -p /usr/src/php/ext/apcu \
 && curl -fsSL "https://github.com/krakjoe/apcu/archive/refs/tags/v${APCU_VERSION}.tar.gz" \
    | tar xz --strip-components=1 -C /usr/src/php/ext/apcu \
 && docker-php-ext-install apcu \
 && printf 'apc.enable_cli=1\napc.shm_size=32M\n' > /usr/local/etc/php/conf.d/zz-apcu.ini
