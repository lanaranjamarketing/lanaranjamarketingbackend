FROM php:8.3-apache

# 1. Instalar librerías de GD + ImageMagick (preprocesamiento/upscale) + Potrace (curvas de Bézier)
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    imagemagick \
    potrace \
    && rm -rf /var/lib/apt/lists/*

# 2. Configurar e instalar GD + extensiones PDO MySQL
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql

# 3. Habilitar mod_rewrite y cabeceras en Apache
RUN a2enmod rewrite headers

# 4. Evitar advertencias de ServerName en el arranque de Apache
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

# 5. Copiar los archivos PHP al servidor web
COPY . /var/www/html/

# 6. Permisos adecuados (incluyendo escritura para /uploads/logos)
RUN mkdir -p /var/www/html/uploads/logos \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/uploads

EXPOSE 80