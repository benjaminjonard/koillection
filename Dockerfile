FROM dunglas/frankenphp:php8.6 AS koillection-base

# Environment variables
ENV APP_ENV=prod
ENV PUID=1001
ENV PGID=1001
ENV USER=koillection
ENV FRANKENPHP_SERVER_NAME=":80"
ENV COMPOSER_ALLOW_SUPERUSER=1

COPY ./ /app/public
COPY ./docker/Caddyfile /etc/caddy/Caddyfile

# Install some basics dependencies
RUN set -eux ; \
    # Add User and Group \
    addgroup --gid "$PGID" "$USER" ; \
    adduser --gecos '' --no-create-home --disabled-password --uid "$PUID" --gid "$PGID" "$USER" ; \
    # Install packages \
    apt-get update -qq ; \
    apt-get install -qqy --no-install-recommends \
    chromium \
    curl \
    gnupg2 \
    libnss3 \
    nss-plugin-pem \
    ca-certificates \
    git \
    unzip \
    openssl \
    supervisor ; \
    # Install PHP extensions \
    install-php-extensions opcache pdo_pgsql pdo_mysql intl gd zip curl sockets mbstring ; \
    #Install composer dependencies \
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer ; \
    cd /app/public ; \
    COMPOSER_MEMORY_LIMIT=-1 composer install --classmap-authoritative ; \
    COMPOSER_MEMORY_LIMIT=-1 composer clearcache ; \
    # Dump translation files for javascript \
    cd /app/public ; \
    php bin/console app:translations:dump ; \
    # Clean up \
    apt-get purge -y git gnupg2 unzip ; \
    apt-get autoremove -y ; \
    apt-get clean ; \
    rm -rf /var/lib/apt/lists/* ; \
    rm -rf /usr/local/bin/composer ; \
    rm -rf /app/public/public/uploads ; \
    mkdir -p /uploads ; \
    ln -s /uploads /app/public/public/uploads ; \
    # Set permissions \
    chown -R "$USER":"$USER" /app/public ; \
    chown -R "$USER":0 /app/public/var /uploads /data /config ; \
    chgrp 0 /app/public /app/public/config ; \
    chmod -R g=u /app/public/var /uploads /data /config ; \
    chmod g=u /app/public /app/public/config ; \
    chmod +x /app/public/docker/entrypoint.sh ; \
    mkdir /run/php ; \
    # Add PHP config files \
    cp /app/public/docker/php.ini /usr/local/etc/php/conf.d/php.ini

FROM node:26-bookworm AS build-node

WORKDIR /app

COPY ./assets/ ./assets
COPY --from=koillection-base /app/public/assets/js/translations /app/assets/js/translations

WORKDIR /app/assets

RUN set -eux ; \
    npm install -g corepack ; \
    corepack enable ; \
    yarn --version ; \
    yarn install ; \
    yarn build ;

FROM koillection-base AS koillection-final

COPY --from=build-node /app/public/build/ /app/public/public/build/

VOLUME /uploads

EXPOSE 80
EXPOSE 443

WORKDIR /app/public

HEALTHCHECK CMD case "$FRANKENPHP_SERVER_NAME" in :[0-9]*) PORT="${FRANKENPHP_SERVER_NAME#:}" ;; *) PORT=80 ;; esac ; curl --fail "http://localhost:$PORT/" || exit 1

ENTRYPOINT ["sh", "/app/public/docker/entrypoint.sh" ]