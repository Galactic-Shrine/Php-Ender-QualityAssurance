ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli
RUN apt-get update && apt-get install -y --no-install-recommends libyaml-dev libonig-dev unzip \
    && docker-php-ext-install pdo_mysql mbstring \
    && pecl install yaml && docker-php-ext-enable yaml \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app/Php-Ender-QualityAssurance
COPY . /app
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts
RUN php ../Php-Ender-Workspace/tools/applications.php install
CMD ["php", "vendor/bin/phpunit", "--configuration", "phpunit.xml", "--display-skipped", "--do-not-record-test-run-history"]