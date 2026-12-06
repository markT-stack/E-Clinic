FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install pdo_mysql curl mbstring \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod headers \
    && printf '<Directory /var/www/html>\n    AllowOverride FileInfo\n</Directory>\n' \
       > /etc/apache2/conf-available/eclinic.conf \
    && a2enconf eclinic

WORKDIR /var/www/html

COPY .htaccess *.html *.css *.js *.png *.jpg change_password.php ./
COPY api/*.php ./api/
COPY config/ ./config/
COPY includes/ ./includes/

EXPOSE 80