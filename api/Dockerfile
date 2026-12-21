FROM php:8.3-apache

# 1. Instalar utilidades de descarga/descompresión y librerías de imagen para GD
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    ca-certificates \
    tar \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    && rm -rf /var/lib/apt/lists/*

# 2. Configurar e instalar la extensión GD (PNG, JPEG, WebP, FreeType) + PDO MySQL
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql

# 3. Descargar e instalar el binario precompilado de VTracer en /usr/local/bin/vtracer
RUN curl -fsSL "https://github.com/visioncortex/vtracer/releases/latest/download/vtracer-x86_64-unknown-linux-musl.tar.gz" -o /tmp/vtracer.tar.gz \
    && tar -xzf /tmp/vtracer.tar.gz -C /tmp \
    && find /tmp -maxdepth 3 -type f -name "vtracer" -exec mv {} /usr/local/bin/vtracer \; \
    && chmod +x /usr/local/bin/vtracer \
    && rm -rf /tmp/vtracer*

# 4. Habilitar mod_rewrite y headers en Apache
RUN a2enmod rewrite headers \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

# 5. Copiar los archivos del proyecto PHP
COPY . /var/www/html/

# 6. Crear estructura de subidas y asignar permisos correctos a Apache
RUN mkdir -p /var/www/html/uploads/logos /var/www/html/services \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/uploads

EXPOSE 80