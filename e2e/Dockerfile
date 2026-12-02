# WordPress de teste com MCP Adapter, Site MCP (este repositório), WP-CLI e o tema "mcp-teste".
# Contexto de build: a raiz do repositório (o Coolify usa o diretório base como --project-directory).
FROM wordpress:php8.3-apache

RUN apt-get update \
	&& apt-get install -y --no-install-recommends unzip \
	&& rm -rf /var/lib/apt/lists/*

# WP-CLI e plugin oficial MCP Adapter (última versão publicada).
RUN curl -fsSL -o /usr/local/bin/wp https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar \
	&& chmod +x /usr/local/bin/wp \
	&& curl -fsSL -o /tmp/mcp-adapter.zip https://github.com/WordPress/mcp-adapter/releases/latest/download/mcp-adapter.zip \
	&& mkdir -p /tmp/mcp \
	&& unzip -q /tmp/mcp-adapter.zip -d /tmp/mcp \
	&& plugin_dir="$(dirname "$(find /tmp/mcp -maxdepth 3 -name mcp-adapter.php | head -n 1)")" \
	&& mv "$plugin_dir" /usr/src/wordpress/wp-content/plugins/mcp-adapter \
	&& rm -rf /tmp/mcp /tmp/mcp-adapter.zip

# Plugin Site MCP a partir do código deste repositório (só os arquivos do plugin).
COPY site-mcp.php uninstall.php /usr/src/wordpress/wp-content/plugins/site-mcp/
COPY includes/ /usr/src/wordpress/wp-content/plugins/site-mcp/includes/

# Tema mínimo de teste, com uma ferramenta própria do site em inc/mcp-site/.
COPY e2e/tema/ /usr/src/wordpress/wp-content/themes/mcp-teste/
COPY e2e/htaccess /usr/src/wordpress/.htaccess
COPY e2e/setup.sh /usr/local/bin/mcp-teste-setup

RUN chmod +x /usr/local/bin/mcp-teste-setup \
	&& chown -R www-data:www-data /usr/src/wordpress

ENTRYPOINT ["/usr/local/bin/mcp-teste-setup"]
CMD ["apache2-foreground"]
