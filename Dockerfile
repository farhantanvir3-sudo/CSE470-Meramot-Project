# ==============================================================================
# Stage 1: Build Frontend Tailwind CSS Bundle
# ==============================================================================
FROM node:20-alpine AS frontend-builder

WORKDIR /app/frontend
COPY frontend/package*.json ./
RUN npm install

COPY frontend/ ./
COPY backend/ ../backend/
RUN npm run build:css && npm run build:app-css && npm run build:minify

# ==============================================================================
# Stage 2: Production PHP 8.2 + Apache Web Server (Laravel 10 MVC + Blade)
# ==============================================================================
FROM php:8.2-apache-bookworm

# Install system libraries, GD image optimizer & PostgreSQL PDO extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    libpq-dev \
    libzip-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_pgsql pgsql zip gd opcache \
    && a2enmod rewrite headers deflate expires \
    && printf "upload_max_filesize = 32M\npost_max_size = 64M\nmemory_limit = 512M\nmax_execution_time = 120\nmax_input_time = 120\nmax_file_uploads = 20\n" > /usr/local/etc/php/conf.d/uploads.ini \
    && printf "opcache.enable=1\nopcache.memory_consumption=128\nopcache.interned_strings_buffer=16\nopcache.max_accelerated_files=20000\nopcache.validate_timestamps=0\nopcache.save_comments=1\n" > /usr/local/etc/php/conf.d/opcache.ini \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/meramot

# Copy separated frontend/ and backend/ directories preserving relative paths
COPY frontend/ ./frontend/
COPY --from=frontend-builder /app/frontend/public/dist/styles.css ./frontend/public/dist/styles.css
COPY --from=frontend-builder /app/frontend/src/styles/compiled.css ./frontend/src/styles/compiled.css
COPY backend/ ./backend/

# Mirror minified frontend JS/CSS directly into Apache docroot so static assets bypass PHP boot
COPY --from=frontend-builder /app/frontend/public/dist/js/ ./backend/public/js/
COPY --from=frontend-builder /app/frontend/public/dist/styles/app-shell.css ./backend/public/styles/app-shell.css
RUN mkdir -p backend/public/js backend/public/styles \
    && cp -f frontend/src/styles/compiled.css backend/public/styles/compiled.css \
    && cp -f frontend/src/styles/main.css backend/public/styles/main.css

# Install PHP dependencies in backend/
WORKDIR /var/www/meramot/backend
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache/data storage/logs bootstrap/cache \
    && chown -R www-data:www-data /var/www/meramot/backend/storage /var/www/meramot/backend/bootstrap/cache

# Configure Apache DocumentRoot to /var/www/meramot/backend/public
ENV APACHE_DOCUMENT_ROOT=/var/www/meramot/backend/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && printf "<Directory /var/www/meramot/backend/public>\n    Options Indexes FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\n" > /etc/apache2/conf-enabled/meramot.conf

COPY docker/start.sh /usr/local/bin/start.sh
RUN sed -i 's/\r$//' /usr/local/bin/start.sh && chmod +x /usr/local/bin/start.sh

EXPOSE 8000

CMD ["/usr/local/bin/start.sh"]
