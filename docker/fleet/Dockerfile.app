FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libicu-dev \
        libzip-dev \
        libxml2-dev \
        libcurl4-openssl-dev \
        libldap2-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring xml zip curl intl ldap \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN { \
      echo 'date.timezone = Asia/Tehran'; \
      echo 'display_errors = Off'; \
      echo 'log_errors = On'; \
      echo 'memory_limit = 256M'; \
      echo 'upload_max_filesize = 32M'; \
      echo 'post_max_size = 36M'; \
    } > /usr/local/etc/php/conf.d/ticket-fleet.ini

RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
