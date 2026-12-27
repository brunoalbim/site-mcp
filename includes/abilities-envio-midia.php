<?php
/**
 * Envio de mídia por endereço temporário de uso único (1.5.0+).
 *
 * Para arquivos que o agente gera e que não têm endereço público, como a capa
 * em WebP e a narração em MP3 de um post:
 *
 * 1. A ferramenta preparar-envio-midia (login do MCP e upload_files) recebe o
 *    nome, o tipo, o tamanho e, opcionalmente, o sha256 e os dados da mídia, e
 *    devolve um endereço https de uso único, válido por 10 minutos.
 * 2. O agente envia o arquivo cru com PUT /wp-json/site-mcp/v1/upload/<token>.
 *    O endpoint não usa cookie nem login: a autorização é o próprio token.
 * 3. O primeiro PUT apaga o token, com sucesso ou erro. O corpo precisa bater
 *    com o que foi declarado (usuário, nome, tipo, tamanho e sha256), e o tipo é
 *    conferido pelo conteúdo real. O arquivo entra na biblioteca com o nome
 *    único do WordPress: nada existente é substituído.
 *
 * O token tem 32 bytes de random_bytes() e fica guardado só como hash sha256,
 * numa option sem autoload por envio (site_mcp_envio_<hash>). A option some no
 * primeiro PUT e dá lugar a uma marca de uso sem segredo nenhum, para a
 * mensagem de "já usado". A limpeza diária apaga o que venceu.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Tokens, conferência do arquivo e endpoint de envio.
 */
final class Upload {

	/** Validade do endereço, em segundos. */
	const TTL = 600;

	/** Bytes aleatórios do token. */
	const TOKEN_BYTES = 32;

	/** Rota REST, dentro do namespace site-mcp. */
	const ROUTE = '/v1/upload/';

	/** Tamanho máximo do nome do arquivo. */
	const MAX_NAME = 200;

	/**
	 * Tipos que o painel pode liberar (lista fechada): MIME => extensões aceitas.
	 * SVG, HTML, PHP, ZIP e scripts nunca entram.
	 */
	const TYPES = array(
		'image/webp'      => array( 'webp' ),
		'image/png'       => array( 'png' ),
		'image/jpeg'      => array( 'jpg', 'jpeg', 'jpe' ),
		'image/gif'       => array( 'gif' ),
		'image/avif'      => array( 'avif' ),
		'audio/mpeg'      => array( 'mp3' ),
		'audio/ogg'       => array( 'ogg', 'oga' ),
		'audio/wav'       => array( 'wav' ),
		'video/mp4'       => array( 'mp4', 'm4v' ),
		'application/pdf' => array( 'pdf' ),
	);

	/** O que o finfo pode responder para cada tipo da lista. */
	const FINFO = array(
		'image/webp'      => array( 'image/webp' ),
		'image/png'       => array( 'image/png' ),
		'image/jpeg'      => array( 'image/jpeg', 'image/pjpeg' ),
		'image/gif'       => array( 'image/gif' ),
		'image/avif'      => array( 'image/avif', 'image/heif' ),
		'audio/mpeg'      => array( 'audio/mpeg', 'audio/mp3', 'audio/x-mpeg', 'audio/x-mp3', 'audio/mpeg3', 'audio/x-mpeg-3' ),
		'audio/ogg'       => array( 'audio/ogg', 'application/ogg', 'audio/x-vorbis+ogg', 'audio/vorbis' ),
		'audio/wav'       => array( 'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave' ),
		'video/mp4'       => array( 'video/mp4', 'video/x-m4v' ),
		'application/pdf' => array( 'application/pdf' ),
	);

	/** Padrão do painel. */
	const DEFAULT_TYPES = array( 'image/webp', 'image/png', 'image/jpeg', 'audio/mpeg' );

	const DEFAULT_MAX_MB = 20;

	const DEFAULT_PER_HOUR = 30;

	/** Limites aceitos no painel. */
	const MAX_MB_LIMIT = 100;

	const PER_HOUR_LIMIT = 500;

	/** Extensões recusadas em qualquer parte do nome. */
	const BLOCKED_EXTENSIONS = array(
		'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'pht',
		'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'zip', 'gz', 'tar', 'rar', '7z',
		'js', 'mjs', 'cjs', 'css', 'exe', 'sh', 'bash', 'cgi', 'pl', 'py', 'rb', 'asp', 'aspx', 'jsp', 'htaccess', 'ini', 'swf',
	);

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'site_mcp_diario', array( __CLASS__, 'cleanup' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Configuração do painel                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Tipos aceitos, teto de tamanho e limite de envios por hora.
	 *
	 * @return array{types: string[], max_mb: int, per_hour: int}
	 */
	public static function settings(): array {
		$stored = get_option( Config::get()->key( 'midia_envio' ), array() );
		$stored = is_array( $stored ) ? $stored : array();
		$types  = isset( $stored['types'] ) && is_array( $stored['types'] ) ? $stored['types'] : self::DEFAULT_TYPES;
		return array(
			'types'    => array_values( array_intersect( array_keys( self::TYPES ), array_map( 'strval', $types ) ) ),
			'max_mb'   => self::clamp( isset( $stored['max_mb'] ) ? $stored['max_mb'] : self::DEFAULT_MAX_MB, 1, self::MAX_MB_LIMIT ),
			'per_hour' => self::clamp( isset( $stored['per_hour'] ) ? $stored['per_hour'] : self::DEFAULT_PER_HOUR, 1, self::PER_HOUR_LIMIT ),
		);
	}

	/**
	 * Grava a configuração do painel e registra o que mudou.
	 *
	 * @param string[] $types Tipos marcados (só os da lista fechada valem).
	 */
	public static function save_settings( array $types, int $max_mb, int $per_hour ): array {
		$before = self::settings();
		$data   = array(
			'types'    => array_values( array_intersect( array_keys( self::TYPES ), array_map( 'strval', $types ) ) ),
			'max_mb'   => self::clamp( $max_mb, 1, self::MAX_MB_LIMIT ),
			'per_hour' => self::clamp( $per_hour, 1, self::PER_HOUR_LIMIT ),
		);
		update_option( Config::get()->key( 'midia_envio' ), $data, false );
		if ( $before !== $data ) {
			Control::log(
				sprintf(
					/* translators: 1: tipos, 2: tamanho máximo, 3: envios por hora. */
					__( 'Envio de mídia por endereço temporário: tipos %1$s; até %2$d MB; %3$d envios por hora por usuário', 'site-mcp' ),
					$data['types'] ? implode( ', ', $data['types'] ) : '-',
					$data['max_mb'],
					$data['per_hour']
				)
			);
		}
		return $data;
	}

	public static function max_bytes(): int {
		return self::settings()['max_mb'] * 1048576;
	}

	/** @param mixed $value */
	private static function clamp( $value, int $min, int $max ): int {
		return max( $min, min( $max, (int) $value ) );
	}

	/* ------------------------------------------------------------------ */
	/* Preparação (ferramenta preparar-envio-midia)                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Nome do arquivo como vai para a biblioteca: um nome simples com uma única
	 * extensão, que precisa ser a do tipo declarado.
	 *
	 * @return string|WP_Error
	 */
	public static function clean_name( string $name, string $mime ) {
		$name = trim( $name );
		if ( '' === $name || strlen( $name ) > self::MAX_NAME || preg_match( '#[/\\\\\x00-\x1f]#', $name ) ) {
			return Util::error( 'mcp_upload_name', __( 'Nome de arquivo inválido: envie só o nome, sem pastas (ex.: capa-do-post.webp).', 'site-mcp' ) );
		}
		$parts = explode( '.', $name );
		foreach ( array_slice( $parts, 1 ) as $part ) {
			if ( in_array( strtolower( $part ), self::BLOCKED_EXTENSIONS, true ) ) {
				return Util::error( 'mcp_upload_type', __( 'Tipo de arquivo não permitido.', 'site-mcp' ), 415 );
			}
		}
		if ( 2 !== count( $parts ) || '' === trim( $parts[0] ) ) {
			return Util::error( 'mcp_upload_name', __( 'Use um nome com uma única extensão, sem ponto no meio (ex.: capa-do-post.webp).', 'site-mcp' ) );
		}
		$clean = sanitize_file_name( $name );
		$parts = explode( '.', $clean );
		$ext   = strtolower( (string) end( $parts ) );
		if ( 2 !== count( $parts ) || '' === $parts[0] || ! isset( self::TYPES[ $mime ] ) || ! in_array( $ext, self::TYPES[ $mime ], true ) ) {
			return Util::error(
				'mcp_upload_name',
				sprintf(
					/* translators: 1: tipo, 2: extensões. */
					__( 'A extensão do nome não corresponde ao tipo %1$s: use .%2$s.', 'site-mcp' ),
					$mime,
					isset( self::TYPES[ $mime ] ) ? implode( ' ou .', self::TYPES[ $mime ] ) : '?'
				)
			);
		}
		return $parts[0] . '.' . $ext;
	}

	/**
	 * Cria o endereço de envio.
	 *
	 * @param array $input file_name, mime, size_bytes e, opcionais, title, alt, caption, post_id, sha256.
	 * @return array|WP_Error
	 */
	public static function prepare( array $input ) {
		$settings = self::settings();
		$mime     = strtolower( trim( Util::str( $input, 'mime' ) ) );
		$allowed  = function_exists( 'get_allowed_mime_types' ) ? array_values( (array) get_allowed_mime_types() ) : array();
		if ( ! in_array( $mime, $settings['types'], true ) || ! in_array( $mime, $allowed, true ) ) {
			$accepted = array_values( array_intersect( $settings['types'], $allowed ) );
			if ( ! $accepted ) {
				return Util::error(
					'mcp_upload_type',
					__( 'Nenhum tipo de arquivo está liberado para este envio. Um administrador escolhe os tipos em Configurações › Integração com IA (MCP) › Ferramentas › Mídia e menus.', 'site-mcp' ),
					415
				);
			}
			return Util::error(
				'mcp_upload_type',
				sprintf(
					/* translators: 1: tipo, 2: tipos aceitos. */
					__( 'Tipo de arquivo não permitido: %1$s. Tipos aceitos neste site: %2$s.', 'site-mcp' ),
					'' !== $mime ? $mime : '-',
					implode( ', ', $accepted )
				),
				415
			);
		}

		$declared = Util::str( $input, 'file_name' );
		$name     = self::clean_name( $declared, $mime );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$size = isset( $input['size_bytes'] ) ? (int) $input['size_bytes'] : 0;
		if ( $size < 1 ) {
			return Util::error( 'mcp_upload_size', __( 'Informe o tamanho do arquivo em bytes (size_bytes).', 'site-mcp' ) );
		}
		if ( $size > $settings['max_mb'] * 1048576 ) {
			return Util::error(
				'mcp_upload_too_large',
				sprintf(
					/* translators: 1: tamanho declarado, 2: limite. */
					__( 'O arquivo tem %1$s MB; o limite deste site é %2$d MB.', 'site-mcp' ),
					number_format( $size / 1048576, 1, ',', '.' ),
					$settings['max_mb']
				),
				413
			);
		}

		$sha256 = strtolower( trim( Util::str( $input, 'sha256' ) ) );
		if ( '' !== $sha256 && ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
			return Util::error( 'mcp_upload_sha256', __( 'sha256 inválido: envie os 64 caracteres hexadecimais do hash do arquivo.', 'site-mcp' ) );
		}

		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		if ( $post_id && ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) ) {
			return Util::error( 'mcp_upload_post', __( 'O conteúdo informado em post_id não existe ou seu usuário não pode editá-lo.', 'site-mcp' ), 403 );
		}

		$base = rest_url( Config::get()->route_namespace() . self::ROUTE );
		if ( 0 !== strpos( $base, 'https://' ) && 'local' !== wp_get_environment_type() ) {
			return Util::error( 'mcp_upload_https', __( 'O envio por endereço temporário exige HTTPS no site.', 'site-mcp' ), 403 );
		}

		$user_id = get_current_user_id();
		$recent  = self::recent( $user_id );
		if ( count( $recent ) >= $settings['per_hour'] ) {
			return Util::error(
				'mcp_upload_rate_limit',
				sprintf(
					/* translators: 1: limite, 2: horário. */
					__( 'Limite de %1$d envios por hora atingido. Tente de novo a partir de %2$s.', 'site-mcp' ),
					$settings['per_hour'],
					wp_date( 'H:i', min( $recent ) + HOUR_IN_SECONDS )
				),
				429
			);
		}

		$token   = OAuthUtil::random_secret( self::TOKEN_BYTES );
		$hash    = OAuthUtil::hash( $token );
		$expires = time() + self::TTL;
		update_option(
			self::key( $hash ),
			array(
				'hash'    => $hash,
				'user'    => $user_id,
				'name'    => $name,
				'mime'    => $mime,
				'size'    => $size,
				'sha256'  => $sha256,
				'title'   => sanitize_text_field( Util::str( $input, 'title' ) ),
				'alt'     => sanitize_text_field( Util::str( $input, 'alt' ) ),
				'caption' => wp_kses_post( Util::str( $input, 'caption' ) ),
				'post_id' => $post_id,
				'created' => time(),
				'expires' => $expires,
			),
			false
		);
		$recent[] = time();
		set_transient( Config::get()->key( 'envios_' . $user_id ), array_values( $recent ), HOUR_IN_SECONDS );
		/* translators: 1: arquivo, 2: tipo, 3: bytes. */
		Control::log_tool( 'preparar-envio-midia', sprintf( __( 'envio preparado para %1$s (%2$s, %3$d bytes)', 'site-mcp' ), $name, $mime, $size ) );

		$url = $base . $token;
		return array(
			'upload_url' => $url,
			'method'     => 'PUT',
			'headers'    => array( 'Content-Type' => $mime ),
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $expires ),
			'expires_in' => self::TTL,
			'file_name'  => $name,
			'size_bytes' => $size,
			'command'    => sprintf( 'curl -X PUT --data-binary @%1$s -H "Content-Type: %2$s" "%3$s"', self::shell_arg( $declared ), $mime, $url ),
			'next_step'  => __( 'Rode o comando em até 10 minutos, trocando o nome pelo caminho do arquivo se ele estiver em outra pasta. O endereço aceita um único envio, com o mesmo tamanho, tipo e sha256 declarados. A resposta traz id e source_url: use o id em featured_image_id (imagem destacada) ou no campo do post que pede a mídia.', 'site-mcp' ),
		);
	}

	/** Argumento de shell entre aspas simples (escapeshellarg costuma estar desativada em hospedagens). */
	private static function shell_arg( string $value ): string {
		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * Envios preparados pelo usuário na última hora.
	 *
	 * @return int[] Horários (timestamp).
	 */
	private static function recent( int $user_id ): array {
		$list = get_transient( Config::get()->key( 'envios_' . $user_id ) );
		$now  = time();
		return array_values(
			array_filter(
				is_array( $list ) ? array_map( 'intval', $list ) : array(),
				static function ( $time ) use ( $now ) {
					return $time > $now - HOUR_IN_SECONDS;
				}
			)
		);
	}

	private static function key( string $hash ): string {
		return Config::get()->key( 'envio_' . $hash );
	}

	private static function used_key( string $hash ): string {
		return Config::get()->key( 'envio_usado_' . $hash );
	}

	/* ------------------------------------------------------------------ */
	/* Recebimento (PUT /wp-json/site-mcp/v1/upload/<token>)               */
	/* ------------------------------------------------------------------ */

	public static function routes(): void {
		if ( ! Config::get()->is_active() ) {
			return;
		}
		register_rest_route(
			Config::get()->route_namespace(),
			self::ROUTE . '(?P<token>[A-Za-z0-9_-]+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( __CLASS__, 'rest_upload' ),
				// A autorização é o token de uso único, conferido em receive().
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_upload( WP_REST_Request $request ) {
		$result = self::receive( (string) $request->get_param( 'token' ), (string) $request->get_header( 'content_type' ), (string) $request->get_body() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new WP_REST_Response( $result, 201 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Confere o envio e grava o arquivo na biblioteca.
	 *
	 * @return array|WP_Error id, source_url, mime, size.
	 */
	public static function receive( string $token, string $content_type, string $body ) {
		$record = self::claim( $token );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( (int) $record['expires'] < time() ) {
			return Util::error( 'mcp_upload_expired', __( 'Este endereço de envio venceu (vale 10 minutos). Chame preparar-envio-midia de novo.', 'site-mcp' ), 410 );
		}
		if ( ! Config::get()->is_active() || ! Control::is_enabled( Config::get()->ability( 'preparar-envio-midia' ), false, false ) ) {
			return Util::error( 'mcp_tool_disabled', __( 'O envio de mídia por endereço temporário está desligado no painel do site.', 'site-mcp' ), 403 );
		}
		if ( ! self::https_ok() ) {
			return Util::error( 'mcp_upload_https', __( 'O envio por endereço temporário exige HTTPS.', 'site-mcp' ), 403 );
		}

		$user = get_userdata( (int) $record['user'] );
		if ( ! $user || ! user_can( $user, 'upload_files' ) ) {
			return Util::error( 'mcp_upload_forbidden', __( 'O usuário que preparou o envio não pode enviar arquivos para a biblioteca.', 'site-mcp' ), 403 );
		}
		wp_set_current_user( (int) $record['user'] );

		$type = strtolower( trim( (string) strtok( $content_type, ';' ) ) );
		if ( $type !== $record['mime'] ) {
			return Util::error(
				'mcp_upload_content_type',
				/* translators: %s: tipo declarado. */
				sprintf( __( 'O cabeçalho Content-Type precisa ser %s, o tipo declarado ao preparar o envio.', 'site-mcp' ), $record['mime'] ),
				415
			);
		}
		$size = strlen( $body );
		if ( $size !== (int) $record['size'] ) {
			return Util::error(
				'mcp_upload_size',
				/* translators: 1: bytes recebidos, 2: bytes declarados. */
				sprintf( __( 'O arquivo enviado tem %1$d bytes, diferente dos %2$d declarados.', 'site-mcp' ), $size, (int) $record['size'] )
			);
		}
		if ( '' !== $record['sha256'] && ! hash_equals( (string) $record['sha256'], hash( 'sha256', $body ) ) ) {
			return Util::error( 'mcp_upload_sha256', __( 'O sha256 do arquivo enviado não confere com o declarado.', 'site-mcp' ), 422 );
		}
		if ( $record['post_id'] && ! current_user_can( 'edit_post', (int) $record['post_id'] ) ) {
			return Util::error( 'mcp_upload_post', __( 'Seu usuário não pode mais editar o conteúdo informado em post_id.', 'site-mcp' ), 403 );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( $record['name'] );
		if ( ! $tmp || strlen( $body ) !== file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
			return Util::error( 'mcp_upload_store', __( 'Não foi possível gravar o arquivo. Tente de novo mais tarde.', 'site-mcp' ), 500 );
		}
		$check = self::check_file( $tmp, $record['name'], $record['mime'] );
		if ( is_wp_error( $check ) ) {
			wp_delete_file( $tmp );
			return $check;
		}
		$result = self::store( $tmp, $record );
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		if ( ! is_wp_error( $result ) ) {
			/* translators: 1: ID, 2: arquivo. */
			Control::log_tool( 'preparar-envio-midia', sprintf( __( 'mídia %1$d (%2$s) gravada pelo endereço temporário', 'site-mcp' ), $result['id'], $record['name'] ) );
		}
		return $result;
	}

	/**
	 * Consome o token: o registro some no primeiro PUT, com sucesso ou erro, e
	 * fica só a marca de uso (sem segredo).
	 *
	 * @return array|WP_Error Registro do envio.
	 */
	private static function claim( string $token ) {
		$invalid = Util::error( 'mcp_upload_invalid', __( 'Endereço de envio inválido ou vencido. Chame preparar-envio-midia de novo.', 'site-mcp' ), 404 );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $token ) ) {
			return $invalid;
		}
		$hash   = OAuthUtil::hash( $token );
		$used   = Util::error( 'mcp_upload_used', __( 'Este endereço de envio já foi usado: cada endereço aceita um único envio. Chame preparar-envio-midia de novo.', 'site-mcp' ), 410 );
		$record = get_option( self::key( $hash ), null );
		if ( ! is_array( $record ) || ! isset( $record['hash'] ) || ! hash_equals( (string) $record['hash'], $hash ) ) {
			return get_option( self::used_key( $hash ), null ) ? $used : $invalid;
		}
		// delete_option() só devolve true para quem apagou: dois PUTs ao mesmo tempo não passam juntos.
		if ( ! delete_option( self::key( $hash ) ) ) {
			return $used;
		}
		update_option( self::used_key( $hash ), array( 'expires' => (int) $record['expires'] + DAY_IN_SECONDS ), false );
		return $record;
	}

	/** HTTPS, inclusive atrás de proxy que informa X-Forwarded-Proto, ou ambiente local. */
	public static function https_ok(): bool {
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) ) : '';
		return is_ssl() || 0 === strpos( $forwarded, 'https' ) || 'local' === wp_get_environment_type();
	}

	/**
	 * Começo do arquivo confere com o formato do tipo?
	 *
	 * @param string $head Primeiros bytes do arquivo.
	 */
	public static function signature_ok( string $mime, string $head ): bool {
		switch ( $mime ) {
			case 'image/webp':
				return 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 );
			case 'image/png':
				return "\x89PNG\r\n\x1a\n" === substr( $head, 0, 8 );
			case 'image/jpeg':
				return "\xFF\xD8\xFF" === substr( $head, 0, 3 );
			case 'image/gif':
				return in_array( substr( $head, 0, 6 ), array( 'GIF87a', 'GIF89a' ), true );
			case 'image/avif':
				return in_array( substr( $head, 4, 8 ), array( 'ftypavif', 'ftypavis' ), true );
			case 'audio/mpeg':
				return 'ID3' === substr( $head, 0, 3 ) || ( strlen( $head ) > 1 && 0xFF === ord( $head[0] ) && 0xE0 === ( ord( $head[1] ) & 0xE0 ) );
			case 'audio/ogg':
				return 'OggS' === substr( $head, 0, 4 );
			case 'audio/wav':
				return 'RIFF' === substr( $head, 0, 4 ) && 'WAVE' === substr( $head, 8, 4 );
			case 'video/mp4':
				return 'ftyp' === substr( $head, 4, 4 );
			case 'application/pdf':
				return '%PDF-' === substr( $head, 0, 5 );
		}
		return false;
	}

	/**
	 * Confere o conteúdo real do arquivo: assinatura, finfo e wp_check_filetype_and_ext().
	 *
	 * @return true|WP_Error
	 */
	public static function check_file( string $path, string $name, string $mime ) {
		$refused = Util::error(
			'mcp_upload_type',
			/* translators: %s: tipo declarado. */
			sprintf( __( 'Tipo de arquivo não permitido: o conteúdo enviado não é %s.', 'site-mcp' ), $mime ),
			415
		);
		if ( ! isset( self::TYPES[ $mime ] ) ) {
			return $refused;
		}
		if ( ! class_exists( '\finfo' ) ) {
			return Util::error( 'mcp_upload_check', __( 'O servidor não consegue conferir o tipo do arquivo. Fale com o administrador do site.', 'site-mcp' ), 500 );
		}
		$finfo = new \finfo( FILEINFO_MIME_TYPE );
		$real  = (string) $finfo->file( $path );
		$head  = (string) file_get_contents( $path, false, null, 0, 16 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$sig   = self::signature_ok( $mime, $head );
		if ( ! $sig || ! ( in_array( $real, self::FINFO[ $mime ], true ) || 'application/octet-stream' === $real ) ) {
			return $refused;
		}
		$checked = wp_check_filetype_and_ext( $path, $name, self::mimes( $mime ) );
		if ( empty( $checked['type'] ) || $checked['type'] !== $mime || ! empty( $checked['proper_filename'] ) ) {
			return $refused;
		}
		return true;
	}

	/** @return array<string, string> Formato do upload_mimes, só com o tipo declarado. */
	private static function mimes( string $mime ): array {
		return array( implode( '|', self::TYPES[ $mime ] ) => $mime );
	}

	/**
	 * Move o arquivo para a pasta de uploads (nome único) e cria o anexo.
	 *
	 * @return array|WP_Error
	 */
	private static function store( string $tmp, array $record ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$failed = Util::error( 'mcp_upload_store', __( 'Não foi possível gravar o arquivo na biblioteca de mídia.', 'site-mcp' ), 500 );
		$file   = array(
			'name'     => $record['name'],
			'type'     => $record['mime'],
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => (int) $record['size'],
		);
		$moved  = wp_handle_sideload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => self::mimes( $record['mime'] ),
			)
		);
		if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
			return $failed;
		}
		$title = '' !== $record['title'] ? $record['title'] : (string) preg_replace( '/\.[^.]+$/', '', $record['name'] );
		$id    = wp_insert_attachment(
			wp_slash(
				array(
					'post_mime_type' => $record['mime'],
					'guid'           => $moved['url'],
					'post_title'     => $title,
					'post_content'   => '',
					'post_excerpt'   => $record['caption'],
					'post_status'    => 'inherit',
					'post_author'    => (int) $record['user'],
				)
			),
			$moved['file'],
			(int) $record['post_id'],
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			wp_delete_file( $moved['file'] );
			return $failed;
		}
		wp_update_attachment_metadata( (int) $id, wp_generate_attachment_metadata( (int) $id, $moved['file'] ) );
		if ( '' !== $record['alt'] ) {
			update_post_meta( (int) $id, '_wp_attachment_image_alt', $record['alt'] );
		}
		return array(
			'id'         => (int) $id,
			'source_url' => (string) wp_get_attachment_url( (int) $id ),
			'mime'       => $record['mime'],
			'size'       => (int) $record['size'],
		);
	}

	/** Limpeza diária: endereços vencidos e marcas de uso antigas. */
	public static function cleanup(): void {
		global $wpdb;
		$prefix = Config::get()->key( 'envio_' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000", $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $names as $name ) {
			if ( ! preg_match( '/^' . preg_quote( $prefix, '/' ) . '(usado_)?[a-f0-9]{64}$/', (string) $name ) ) {
				continue;
			}
			$value = get_option( $name );
			if ( ! is_array( $value ) || (int) ( isset( $value['expires'] ) ? $value['expires'] : 0 ) < time() ) {
				delete_option( $name );
			}
		}
	}
}

add_action(
	'site_mcp_define',
	static function () {
		$settings = Upload::settings();
		Catalog::define(
			'preparar-envio-midia',
			array(
				'label'        => __( 'Preparar envio de mídia', 'site-mcp' ),
				'description'  => __( 'Para arquivos gerados pela IA, sem endereço público (capa, imagem, narração em MP3): devolve um endereço https de uso único, válido por 10 minutos, e o comando curl que envia o arquivo com PUT. Declare nome, tipo, tamanho em bytes e, de preferência, o sha256; o arquivo enviado precisa bater com tudo isso. A resposta do envio traz o id da mídia. Para arquivos que já têm endereço público, use enviar-midia-por-url.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'default'      => false,
				'input_schema' => Util::schema(
					array(
						'file_name'  => array(
							'type'        => 'string',
							'maxLength'   => Upload::MAX_NAME,
							'description' => 'Nome do arquivo com uma única extensão, ex.: capa-do-post.webp.',
						),
						'mime'       => array(
							'type'        => 'string',
							'enum'        => $settings['types'] ? $settings['types'] : array( 'image/webp' ),
							'description' => 'Tipo do arquivo (lista aceita pelo site).',
						),
						'size_bytes' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Tamanho exato do arquivo em bytes.',
						),
						'sha256'     => array(
							'type'        => 'string',
							'pattern'     => '^[A-Fa-f0-9]{64}$',
							'description' => 'Hash sha256 do arquivo em hexadecimal (recomendado).',
						),
						'title'      => array( 'type' => 'string', 'description' => 'Título da mídia; sem ele, o nome do arquivo.' ),
						'alt'        => array( 'type' => 'string', 'description' => 'Texto alternativo (imagens).' ),
						'caption'    => array( 'type' => 'string', 'description' => 'Legenda.' ),
						'post_id'    => array( 'type' => 'integer', 'description' => 'Conteúdo ao qual anexar (opcional).' ),
					),
					array( 'file_name', 'mime', 'size_bytes' )
				),
				'permission'   => static function () {
					return current_user_can( 'upload_files' );
				},
				'execute'      => static function ( $input ) {
					return Upload::prepare( (array) $input );
				},
			)
		);
	}
);
