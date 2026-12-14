FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql

WORKDIR /var/www/html
COPY *.php /var/www/html/
COPY assets/ /var/www/html/assets/
COPY config/ /var/www/html/config/
COPY includes/ /var/www/html/includes/

COPY docker-entrypoint.sh /usr/local/bin/railway-entrypoint
RUN chmod +x /usr/local/bin/railway-entrypoint

EXPOSE 8080
CMD ["/usr/local/bin/railway-entrypoint"]
