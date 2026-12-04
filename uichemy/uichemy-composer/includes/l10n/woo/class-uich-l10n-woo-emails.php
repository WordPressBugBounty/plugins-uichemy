<?php
/**
 * UiChemy Multilingual, WooCommerce lane (L4): customer emails in the order language.
 *
 * WooCommerce switches a customer email to get_locale() in setup_locale(), the
 * first line of trigger, before the email has its order. The
 * order is known one step later: trigger() sets `$this->object`, then
 * send_notification() calls get_recipient(), whose filter
 * `woocommerce_email_recipient_{id}` receives the order, and only then builds
 * the subject, heading and body. So, for a customer email whose order has a
 * secondary language, that filter:
 *
 *     1. pushes Uich_L10n_Context to the order language (overlays follow it:
 *        product names, purchase notes, gateway instructions, page links);
 *     2. switches the WordPress locale to that language's locale (WooCommerce's
 *        own strings and every textdomain follow it).
 *
 * Both are undone in `woocommerce_allow_restoring_email_locale`, which
 * restore_locale() applies before WooCommerce restores its own switch, so the
 * locale stack unwinds in order. This works the same whether the email is sent
 * at checkout, from a wp-admin status change, a resend, a customer note, a
 * refund, or the deferred email queue: none of them is needed to pass the
 * order earlier.
 *
 * A store-owner email sent while the request is in a secondary language (the
 * "New order" email during a French checkout) is pushed to the default
 * language the same way, so it stays in the site language.
 *
 * Customised subject, heading and additional content come from option units
 * `opt:woocommerce_{email_id}_settings.{field}`; the footer from
 * `opt:woocommerce_email_footer_text`.
 *
 * trigger() fills the {site_title} and {order_date} placeholders before the
 * switch; they are refilled after it and put back on restore.
 *
 * @package UiChemy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Uich_L10n_Woo_Emails' ) ) {

	/**
	 * Email language.
	 */
	final class Uich_L10n_Woo_Emails {

		/**
		 * Active switches: spl_object_id( email ) => { switched: bool }.
		 *
		 * @var array<int,array>
		 */
		private $active = array();

		/**
		 * Email IDs whose recipient filter is hooked.
		 *
		 * @var array<string,true>
		 */
		private $hooked = array();

		/**
		 * Hooks (always on; nothing runs until an email is sent).
		 *
		 * @return void
		 */
		public function init() {
			add_filter( 'woocommerce_email_classes', array( $this, 'hook_emails' ), PHP_INT_MAX, 1 );
			add_filter( 'woocommerce_allow_restoring_email_locale', array( $this, 'restore' ), 1, 2 );
			add_filter( 'woocommerce_email_get_option', array( $this, 'email_option' ), 10, 4 );
			add_filter( 'woocommerce_email_footer_text', array( $this, 'footer_text' ), 5, 1 );
		}

		/**
		 * Email IDs an email takes for one of its variants while it sends
		 * (WooCommerce's refund email sets `$this->id` in trigger(), before
		 * get_recipient() applies `woocommerce_email_recipient_{id}`): variant =>
		 * the registered ID, whose settings the email keeps.
		 */
		const ALIASES = array( 'customer_partially_refunded_order' => 'customer_refunded_order' );

		/**
		 * Hook the recipient filter of every registered email, and of the IDs
		 * its variants send under (ALIASES).
		 *
		 * @param WC_Email[] $emails Emails.
		 * @return WC_Email[]
		 */
		public function hook_emails( $emails ) {
			$ids = array();
			foreach ( (array) $emails as $email ) {
				if ( $email instanceof WC_Email && '' !== (string) $email->id ) {
					$ids[] = (string) $email->id;
					foreach ( self::ALIASES as $variant => $registered ) {
						if ( $registered === (string) $email->id ) {
							$ids[] = $variant;
						}
					}
				}
			}
			foreach ( $ids as $id ) {
				if ( ! isset( $this->hooked[ $id ] ) ) {
					$this->hooked[ $id ] = true;
					add_filter( 'woocommerce_email_recipient_' . $id, array( $this, 'recipient' ), PHP_INT_MAX, 3 );
				}
			}
			return $emails;
		}

		/**
		 * The moment the email knows its order: switch to the order language.
		 *
		 * @param string   $recipient Recipient.
		 * @param mixed    $object    Email object (order for order emails).
		 * @param WC_Email $email     Email.
		 * @return string
		 */
		public function recipient( $recipient, $object = null, $email = null ) {
			if ( ! $email instanceof WC_Email || isset( $this->active[ spl_object_id( $email ) ] ) ) {
				return $recipient;
			}
			if ( $email->is_customer_email() ) {
				$order = $object instanceof WC_Order ? $object : null;
				$lang  = Uich_L10n_Woo_Checkout::order_language( $order );
				if ( '' === $lang ) {
					return $recipient;
				}
			} else {
				if ( Uich_L10n_Context::is_default() ) {
					return $recipient;
				}
				$order = $object instanceof WC_Order ? $object : null;
				$lang  = Uich_L10n_Languages::default_code();
			}
			if ( Uich_L10n_Context::current() === $lang && ! Uich_L10n_Context::is_default() ) {
				// Already in the order's language (French checkout): only the locale may differ.
				$this->switch_to( $email, $lang, $order, false );
				return $recipient;
			}
			$this->switch_to( $email, $lang, $order, true );
			return $recipient;
		}

		/**
		 * Undo a switch before WooCommerce restores its own.
		 *
		 * @param bool     $allow Whether WooCommerce restores the locale.
		 * @param WC_Email $email Email.
		 * @return bool
		 */
		public function restore( $allow, $email = null ) {
			if ( ! $email instanceof WC_Email ) {
				return $allow;
			}
			$sid = spl_object_id( $email );
			if ( ! isset( $this->active[ $sid ] ) ) {
				return $allow;
			}
			$state = $this->active[ $sid ];
			unset( $this->active[ $sid ] );
			foreach ( $state['placeholders'] as $find => $replace ) {
				$email->placeholders[ $find ] = $replace;
			}
			if ( $state['switched'] ) {
				restore_previous_locale();
			}
			if ( $state['pushed'] ) {
				Uich_L10n_Context::pop();
			}
			return $allow;
		}

		/**
		 * Customised subject, heading, additional content.
		 *
		 * @param string   $value Value.
		 * @param WC_Email $email Email.
		 * @param string   $raw   Raw value.
		 * @param string   $key   Setting key.
		 * @return string
		 */
		public function email_option( $value, $email = null, $raw = '', $key = '' ) {
			if ( ! $email instanceof WC_Email || '' === (string) $value || ! in_array( $key, array( 'subject', 'heading', 'additional_content', 'subject_full', 'subject_partial', 'heading_full', 'heading_partial' ), true ) ) {
				return $value;
			}
			$id = isset( self::ALIASES[ (string) $email->id ] ) ? self::ALIASES[ (string) $email->id ] : (string) $email->id; // Settings stay under the registered ID.
			$t  = Uich_L10n_Woo_Checkout::option_unit( 'woocommerce_' . $id . '_settings', $key );
			return null === $t ? $value : $t;
		}

		/**
		 * Footer text (before WooCommerce replaces its placeholders).
		 *
		 * @param string $text Text.
		 * @return string
		 */
		public function footer_text( $text ) {
			$t = Uich_L10n_Woo_Checkout::option_unit( 'woocommerce_email_footer_text', '' );
			return null === $t ? $text : $t;
		}

		/**
		 * Switch the request language and locale for one email.
		 *
		 * @param WC_Email      $email Email.
		 * @param string        $lang  Language code.
		 * @param WC_Order|null $order Order.
		 * @param bool          $push  Push the context.
		 * @return void
		 */
		private function switch_to( $email, $lang, $order, $push ) {
			$language = Uich_L10n_Languages::language( $lang );
			if ( null === $language ) {
				return;
			}
			if ( $push ) {
				Uich_L10n_Context::push( $lang );
			}
			$switched = switch_to_locale( (string) $language['locale'] );

			// Placeholders trigger() filled before the switch: site title, order date.
			$before = array();
			if ( is_array( $email->placeholders ) ) {
				if ( array_key_exists( '{site_title}', $email->placeholders ) ) {
					$before['{site_title}']              = $email->placeholders['{site_title}'];
					$email->placeholders['{site_title}'] = $email->get_blogname();
				}
				if ( $order && array_key_exists( '{order_date}', $email->placeholders ) && $order->get_date_created() ) {
					$before['{order_date}']              = $email->placeholders['{order_date}'];
					$email->placeholders['{order_date}'] = wc_format_datetime( $order->get_date_created() );
				}
			}

			$this->active[ spl_object_id( $email ) ] = array(
				'pushed'       => $push,
				'switched'     => (bool) $switched,
				'placeholders' => $before,
			);

			if ( $order && ! Uich_L10n_Context::is_default() ) {
				$ids = array();
				foreach ( $order->get_items() as $item ) {
					if ( $item instanceof WC_Order_Item_Product ) {
						$ids[] = $item->get_product_id();
						$ids[] = $item->get_variation_id();
					}
				}
				Uich_L10n_Woo_Products::prefetch( $ids );
			}
		}
	}
}
