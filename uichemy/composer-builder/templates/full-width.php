<?php
/**
 * UiChemy Full width — the theme's header and footer, the page's sections
 * edge to edge in between, and no page title.
 *
 * Classic themes print their header and footer through get_header() and
 * get_footer(). Block themes have no header.php: their header and footer are
 * Template Part blocks, so they are rendered as such inside the same document
 * scaffold a block template uses.
 *
 * @package Uichemy
 * @subpackage Uichemy/composer-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$uich_cb_block_theme = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();

if ( $uich_cb_block_theme ) :
	// As Template Part blocks, the way the theme's own templates place them, so
	// a header or footer built in UiChemy's Theme Builder replaces them here too
	// (UiChemy_Locations::filter_template_part_block()); block_template_part()
	// printed the theme's parts directly and the site-wide ones never showed.
	// Rendered before wp_head(), as core's block template canvas does: a part's
	// blocks (Navigation) add script modules while they render, and the import
	// map they need prints in <head>.
	$uich_cb_header = do_blocks( '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header"} /-->' );
	$uich_cb_footer = do_blocks( '<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer"} /-->' );
	?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php
	Uich_CB_Render::block_theme_head(); // A block theme's <title>.
	wp_head();
	?>
</head>
<body <?php body_class( 'uich-template-full-width' ); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php echo $uich_cb_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block markup. ?>
	<?php
else :
	add_filter(
		'body_class',
		static function ( $classes ) {
			$classes[] = 'uich-template-full-width';
			return $classes;
		}
	);
	get_header();
endif;
?>
<main id="content" class="uich-template-main">
	<?php
	while ( have_posts() ) :
		the_post();
		the_content();
	endwhile;
	?>
</main>
<?php
if ( $uich_cb_block_theme ) :
	echo $uich_cb_footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block markup.
	?>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
else :
	get_footer();
endif;
