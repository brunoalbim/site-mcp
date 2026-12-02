#!/bin/bash
# Prepara o WordPress de teste e inicia o Apache.
# 1. O entrypoint oficial copia o WordPress e gera wp-config.php (salts das variáveis).
# 2. Na primeira subida: instala o site, ativa os plugins e o tema, liga o Site MCP
#    e cria um usuário Editor e conteúdo de exemplo. Senhas vêm de variáveis do Coolify.
set -euo pipefail

docker-entrypoint.sh apache2ctl -v >/dev/null

cd /var/www/html
wp() { command wp --allow-root --path=/var/www/html "$@"; }

for _ in $(seq 1 60); do
	php -r 'exit(@mysqli_connect(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), getenv("WORDPRESS_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME")) ? 0 : 1);' && break
	sleep 2
done

url="${SERVICE_URL_WORDPRESS:-${SERVICE_FQDN_WORDPRESS:-http://localhost}}"
url="${url%%,*}"
case "$url" in http://*|https://*) ;; *) url="https://${url}" ;; esac
url="${url%/}"

if ! wp core is-installed 2>/dev/null; then
	: "${WP_ADMIN_PASSWORD:?WP_ADMIN_PASSWORD (SERVICE_PASSWORD_WPADMIN) is required}"
	wp core install --url="$url" --title="${WP_SITE_TITLE:-Teste MCP}" --admin_user="${WP_ADMIN_USER:-admin}" \
		--admin_password="$WP_ADMIN_PASSWORD" --admin_email="${WP_ADMIN_EMAIL:-admin@example.com}" --skip-email
	wp option update blog_public 0
	wp option update timezone_string America/Sao_Paulo
	wp language core install pt_BR --activate || true
	wp rewrite structure '/%postname%/'
	wp plugin activate mcp-adapter site-mcp
	wp theme activate mcp-teste
	wp option update site_mcp_ativo 1
	if [ -n "${WP_EDITOR_PASSWORD:-}" ]; then
		wp user create editor editor@example.com --role=editor --user_pass="$WP_EDITOR_PASSWORD" --display_name="Editor de teste" || true
	fi
	wp post create --post_type=servico --post_status=publish --post_title="Manutenção preventiva" --post_content="Serviço de exemplo para o teste do MCP." || true
	wp post create --post_type=post --post_status=publish --post_title="Post de exemplo" --post_content="Conteúdo inicial do site de teste." || true
fi

wp option update home "$url" >/dev/null
wp option update siteurl "$url" >/dev/null
wp plugin activate mcp-adapter site-mcp >/dev/null || true
chown -R www-data:www-data /var/www/html/wp-content/uploads || true

exec "$@"
