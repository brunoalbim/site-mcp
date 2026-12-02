<?php
/**
 * Listagem mínima.
 *
 * @package McpTeste
 */

?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo( 'charset' ); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<header><strong><?php bloginfo( 'name' ); ?></strong> — tema de teste do servidor MCP</header>
<main>
<?php
if ( have_posts() ) {
	while ( have_posts() ) {
		the_post();
		echo '<article><h2><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a></h2>';
		the_excerpt();
		echo '</article>';
	}
} else {
	echo '<p>Nenhum conteúdo.</p>';
}
?>
</main>
<?php wp_footer(); ?>
</body>
</html>
