FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
        libcurl4-openssl-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql curl \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY geo-service/public /var/www/geo/public

RUN { \
      echo '<VirtualHost *:80>'; \
      echo '  DocumentRoot /var/www/geo/public'; \
      echo '  <Directory /var/www/geo/public>'; \
      echo '    AllowOverride All'; \
      echo '    Require all granted'; \
      echo '  </Directory>'; \
      echo '</VirtualHost>'; \
    } > /etc/apache2/sites-available/000-default.conf

RUN { \
      echo 'date.timezone = Asia/Tehran'; \
      echo 'display_errors = Off'; \
      echo 'log_errors = On'; \
    } > /usr/local/etc/php/conf.d/fleet-geo.ini
