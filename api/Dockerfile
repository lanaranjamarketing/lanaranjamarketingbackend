FROM php:8.3-apache

# Instalar extensión PDO MySQL
RUN docker-php-ext-install pdo pdo_mysql

# Habilitar mod_rewrite y cabeceras en Apache
RUN a2enmod rewrite headers

# Copiar los archivos PHP al servidor web
COPY . /var/www/html/

# Permisos adecuados
RUN chown -R www-data:www-data /var/www/html
EXPOSE 80