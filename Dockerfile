# phpgraph as a Docker image: no PHP needed on the machine.
#
#   docker run --rm -i -u "$(id -u):$(id -g)" -v "$PWD":/project ghcr.io/alpine-ronin/phpgraph serve /project
#
# Built and published by .github/workflows/release.yml for each release tag; locally: docker build -t phpgraph .

FROM composer:2 AS build
ARG PHPGRAPH_VERSION=dev
WORKDIR /src
COPY . .
RUN PHPGRAPH_VERSION="$PHPGRAPH_VERSION" php -d phar.readonly=0 tools/build-phar.php

# NTS: from 8.6 the official cli images are thread-safe (ZTS), 6 to 11% slower on a build (Sylius, Akeneo).
FROM php:8.6-nts-alpine
ARG PHPGRAPH_VERSION=dev
# The oldest PHP release the image may ship, raised with each PHP security release: the build fails until the base
# image has it.
ARG PHP_MINIMUM=8.6.0
RUN php -r 'if (version_compare(PHP_VERSION, getenv("PHP_MINIMUM"), "<")) { fwrite(STDERR, "PHP " . PHP_VERSION . " is older than " . getenv("PHP_MINIMUM") . "\n"); exit(1); }'
# pcntl: the files are parsed by one worker process per processor (ParallelExtraction). mbstring: not in the 8.6 image.
RUN apk add --no-cache oniguruma && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS oniguruma-dev \
    && docker-php-ext-install pcntl mbstring && apk del .build-deps
# Opcache with its JIT: builds about 20% faster, the same graph (measured on Sylius and Akeneo).
RUN printf 'opcache.enable_cli=1\nopcache.jit=tracing\nopcache.jit_buffer_size=128M\n' > /usr/local/etc/php/conf.d/phpgraph-opcache.ini
LABEL org.opencontainers.image.title="phpgraph" \
      org.opencontainers.image.description="Knowledge graph of a PHP project, for AI agents over MCP" \
      org.opencontainers.image.source="https://github.com/alpine-ronin/phpgraph" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="$PHPGRAPH_VERSION" \
      io.modelcontextprotocol.server.name="io.github.alpine-ronin/phpgraph"
COPY --from=build /src/build/phpgraph.phar /usr/local/bin/phpgraph
WORKDIR /project
ENTRYPOINT ["phpgraph"]
CMD ["serve", "/project"]
