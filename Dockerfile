# PHP 8.5 + Apache, servindo apenas a pasta public/
FROM php:8.5-apache

# Extensões necessárias: SQLite (PDO) e cURL (webhooks de saída)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev libcurl4-openssl-dev \
    && docker-php-ext-install pdo_sqlite curl \
    && rm -rf /var/lib/apt/lists/*

# O Apache passa a usar public/ como DocumentRoot (index.php, cotacao.php, estoque.php, api/)
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html

# Código da aplicação. O schema.sql vai na imagem; o arquivo .sqlite fica no volume.
COPY . /var/www/html

# O banco SQLite fica no volume persistente (monte um Volume do Railway em /data).
ENV DB_PATH=/data/cotacoes.sqlite
RUN mkdir -p /data

# Ajusta a porta ($PORT do Railway) e as permissões do volume na inicialização
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod 755 /usr/local/bin/docker-entrypoint.sh

EXPOSE 8080

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
