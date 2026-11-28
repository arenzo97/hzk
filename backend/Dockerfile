FROM php:8.4.28-fpm

# Install system dependencies & PHP extensions
RUN apt-get update && apt-get install -y \
    libpq-dev \
    zip \
    unzip \
    git \
    curl \
    libzip-dev \
    libicu-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install \
        pdo \
        pdo_pgsql \
        zip \
        intl \
        gd \
        opcache \
    && rm -rf /var/lib/apt/lists/*

# Upload limits: assets are capped at 25MB by the app (config/assets.php); PHP gets a
# little headroom so oversized files get a friendly validation error, not a PHP failure.
RUN printf "upload_max_filesize=30M\npost_max_size=32M\n" > /usr/local/etc/php/conf.d/uploads.ini

# Install Composer globally
RUN curl -sS https://getcomposer.org/installer \
    | php -- --install-dir=/usr/local/bin --filename=composer

# Set working directory
WORKDIR /var/www/html