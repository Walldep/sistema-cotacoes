#!/bin/sh
set -e

# O Railway injeta a porta em $PORT; o Apache é configurado em tempo de execução.
PORT="${PORT:-8080}"
sed -ri "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/:80>/:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Garante que o usuário do Apache consiga criar/escrever o banco no volume.
DB_PATH="${DB_PATH:-/data/cotacoes.sqlite}"
export DB_PATH
DB_DIR="$(dirname "$DB_PATH")"
mkdir -p "$DB_DIR"
chown -R www-data:www-data "$DB_DIR" 2>/dev/null || true
chmod 775 "$DB_DIR" 2>/dev/null || true

exec docker-php-entrypoint "$@"
