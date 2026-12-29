FROM php:8.2-apache

# Pasang ekstensi PDO MySQL dan aktifkan mod_rewrite + mod_headers Apache
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers

# Izinkan .htaccess di seluruh DocumentRoot
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html

EXPOSE 80
