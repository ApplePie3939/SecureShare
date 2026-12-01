FROM php:8.2-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install intl pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/secureshare
COPY . .
RUN install -d -o www-data -g www-data -m 700 /var/lib/secureshare/storage \
    /var/lib/secureshare/sessions /var/lib/secureshare/sessions/admin /var/lib/secureshare/sessions/public \
    && a2enmod rewrite \
    && cp apache.conf /etc/apache2/sites-available/000-default.conf \
    && cp uploads.ini /usr/local/etc/php/conf.d/secureshare.ini
