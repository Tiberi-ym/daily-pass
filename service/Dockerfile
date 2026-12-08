FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql \
    # Stack traces in error logs must not carry call arguments: they include subscriber ids.
    && echo 'zend.exception_ignore_args = On' > /usr/local/etc/php/conf.d/zz-app.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /app

# Dependencies first: this layer is reused while only application code changes.
# Dev dependencies are included so the test suite runs inside the same image.
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-autoloader --no-scripts

COPY . .
RUN composer dump-autoload --no-interaction \
    && mkdir -p runtime \
    && chown www-data:www-data runtime \
    && chmod +x docker/entrypoint.sh bin/*.sh

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["apache2-foreground"]
