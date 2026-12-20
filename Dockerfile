# All-in-one DEMO image: React screens + Laravel API + MariaDB with sample data.
# The database lives inside the container, so it returns to the sample data on every
# restart. Do not use this image for real members; see "Production checklist" in README.

FROM node:24-slim AS web
WORKDIR /web
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

FROM php:8.5-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends mariadb-server unzip libicu-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath intl zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY deploy/demo/mariadb.cnf /etc/mysql/mariadb.conf.d/99-demo.cnf
COPY deploy/demo/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/demo/apache-mpm.conf /etc/apache2/conf-enabled/zz-demo.conf
COPY deploy/demo/php.ini /usr/local/etc/php/conf.d/zz-demo.ini
COPY deploy/demo/start.sh deploy/demo/build-db.sh /usr/local/bin/

WORKDIR /app
COPY backend/ backend/
RUN cd backend && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY --from=web /web/dist/ backend/public/

# Create the database and load the sample data once, at build time, so starts are quick.
RUN chmod +x /usr/local/bin/start.sh /usr/local/bin/build-db.sh && build-db.sh

# The host's proxy terminates HTTPS and passes on the visitor's address.
ENV TRUSTED_PROXIES=* PORT=10000
EXPOSE 10000
CMD ["start.sh"]
