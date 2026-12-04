<?php
/**
 * UiChemy Multilingual: the provider UiChemy_I18n reads when this module runs
 * (registered with UiChemy_I18n::set_provider()).
 *
 * Once set, UiChemy_I18n::engine() returns 'uichemy' and every UiChemy_I18n
 * method (theme-builder conditions, Twig languages() / current_language() /
 * get_post(), SEO) answers from here. Same contract as UiChemy_I18n: never 0
 * for a real ID, '' when unknown.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'Uich_L10n_I18n_Provider' ) ) {

	/**
	 * Language answers for UiChemy_I18n.
	 */
	interface Uich_L10n_I18n_Provider {

		/**
		 * Default language code.
		 *
		 * @return string
		 */
		public function default_language();

		/**
		 * Current request language code.
		 *
		 * @return string
		 */
		public function current_language();

		/**
		 * Enabled language codes, default first.
		 *
		 * @return string[]
		 */
		public function languages();

		/**
		 * The post's ID in a language: the same post (one page for every language).
		 *
		 * @param int    $post_id   Any version of the post.
		 * @param string $lang      Language code.
		 * @param string $post_type Post type (unused here, kept for the shared signature).
		 * @return int
		 */
		public function post_id_in( $post_id, $lang, $post_type = '' );

		/**
		 * A term's ID in a language: terms are overlays, so always $term_id.
		 *
		 * @param int    $term_id  Term ID.
		 * @param string $taxonomy Taxonomy.
		 * @param string $lang     Language code.
		 * @return int
		 */
		public function term_id_in( $term_id, $taxonomy, $lang );

		/**
		 * Home URL in a language.
		 *
		 * @param string $lang Language code.
		 * @return string
		 */
		public function home_url( $lang );

		/**
		 * Switcher items for the current page.
		 *
		 * @return array<int,array{code:string,name:string,url:string,current:bool,flag:string}>
		 */
		public function switcher_items();
	}
}
