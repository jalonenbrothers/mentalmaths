#!/usr/bin/env bash
# Generate the LOCAL-ONLY Docker development environment.
#
# The Docker files are deliberately NOT tracked in git (shared-hosting
# deployment does not use Docker). This script recreates them from the
# canonical definitions below, so a fresh clone reaches a working dev
# environment with:
#
#     bash scripts/dev-setup.sh
#     cp .env.example .env    # then set DB passwords
#     bash scripts/migrate.sh
#     docker compose up -d --build
#     bash scripts/test.sh
#
# Idempotent: re-running overwrites with the same content.
set -euo pipefail
cd "$(dirname "$0")/.."

mkdir -p docker

cat > Dockerfile <<'DOCKERFILE'
FROM php:8.4-apache
# Dev-only image: pdo_mysql (app) + the extensions PHPUnit 11 and the curl
# based HTTP test client need (dom, mbstring, tokenizer, xml, xmlwriter and
# curl ship with the base image) + Composer for the dev-only test tooling.
RUN apt-get update && apt-get install -y --no-install-recommends unzip libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql zip \
    && a2enmod rewrite headers \
    && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/security-extra.conf \
    && a2enconf security-extra \
    && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
# DEV ONLY: the document root is the REPOSITORY ROOT on purpose — this
# simulates the shared-hosting layout (repo deployed into public_html) so
# the root .htaccess does all routing and hardening work in development,
# exactly as it will in production.
COPY docker/site.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-mental-maths.ini
WORKDIR /var/www/html
DOCKERFILE

cat > docker/site.conf <<'APACHE'
<VirtualHost *:80>
    ServerName localhost
    DocumentRoot /var/www/html
    <Directory /var/www/html>
        Options -Indexes -MultiViews
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog ${APACHE_LOG_DIR}/error.log
    CustomLog ${APACHE_LOG_DIR}/access.log combined
</VirtualHost>
APACHE

cat > docker/php.ini <<'INI'
expose_php=Off
display_errors=Off
log_errors=On
session.use_strict_mode=1
session.cookie_httponly=1
session.cookie_samesite=Lax
session.gc_maxlifetime=86400
INI

cat > compose.yaml <<'COMPOSE'
services:
  web:
    build: .
    env_file: .env
    ports:
      - "127.0.0.1:${WEB_PORT:-8088}:80"
    volumes:
      - .:/var/www/html
    depends_on:
      db:
        condition: service_healthy
    restart: unless-stopped

  db:
    image: mariadb:11.4
    environment:
      MARIADB_DATABASE: ${DB_NAME:-mental_maths}
      MARIADB_USER: ${DB_USER:-maths_app}
      MARIADB_PASSWORD: ${DB_PASSWORD:?Set DB_PASSWORD in .env}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?Set DB_ROOT_PASSWORD in .env}
    volumes:
      - db_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 5s
      timeout: 5s
      retries: 30
    restart: unless-stopped

  phpmyadmin:
    image: phpmyadmin:5.2-apache
    environment:
      PMA_HOST: db
      PMA_PORT: 3306
      UPLOAD_LIMIT: 16M
    ports:
      - "127.0.0.1:${PMA_PORT:-8089}:80"
    depends_on:
      db:
        condition: service_healthy
    restart: unless-stopped

volumes:
  db_data:
COMPOSE

echo "Dev-only Docker environment generated (untracked): Dockerfile, compose.yaml, docker/."
echo "Next: cp .env.example .env  &&  docker compose up -d --build  &&  bash scripts/migrate.sh"
