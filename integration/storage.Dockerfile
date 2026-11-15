FROM php:8.5-cli
RUN apt-get update && apt-get install -y --no-install-recommends libyaml-dev libonig-dev unzip \
    && docker-php-ext-install pdo_mysql mbstring \
    && pecl install yaml && docker-php-ext-enable yaml \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY . /app
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts
CMD ["php", "vendor/bin/phpunit", "--configuration", "phpunit.xml", "--display-skipped", "--do-not-cache-result"]
