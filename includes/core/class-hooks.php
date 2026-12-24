<?php
/**
 * WooCommerce Call for Price Hooks Class
 *
 * This class is responsible for applying all the functionality for the call for price.
 *
 * @package WooCommerce-Call-For-Price-Lite
 * @since   4.2.0
 * @version 4.2.0
 */

namespace TycheSoftwares\CallForPrice\Lite;

defined( 'ABSPATH' ) || exit;

/**
 * Class Hooks.
 */
class Hooks {

	/**
	 * Whether WooCommerce version is below 3.0.0.
	 *
	 * @var bool
	 */
	public $is_wc_below_3_0_0 = '';

	/**
	 * Constructor.
	 *
	 * Sets up all hooks and filters based on the current plugin settings.
	 */
	/**
	 * Cached SQL subquery for products with a hidden price.
	 *
	 * @var string|null
	 */
	private $hidden_price_products_sql = null;

	/**
	 * Guard against re-entry while the hidden-price SQL is being built.
	 *
	 * @var bool
	 */
	private $building_hidden_price_sql = false;

	public function __construct() {
		// Load pluggable functions for user role checks.
		require_once ABSPATH . WPINC . '/pluggable.php';

		$current_user = wp_get_current_user();
		$current_role = isset( $current_user->roles[0] ) && '' !== $current_user->roles[0]
			? $current_user->roles[0]
			: 'guest';

		$user_roles = Compatibility::get_setting( 'general', 'logged_in_only', array() );
		$match      = ! empty( $user_roles ) && in_array( $current_role, $user_roles, true );

		// Admin CSS for product listing page.
		add_action( 'admin_head', array( $this, 'css_on_all_products_page' ) );

		// Only proceed if plugin is enabled and user role matches (if restricted).
		$plugin_enabled = Compatibility::get_setting( 'general', 'enabled', true );
		if ( $plugin_enabled && ( empty( $user_roles ) || $match ) ) {

			$this->is_wc_below_3_0_0 = version_compare( get_option( 'woocommerce_version', null ), '3.0.0', '<' );

			// Empty price hooks.
			add_action( 'init', array( $this, 'add_hooks' ), PHP_INT_MAX );

			// Sale flash.
			add_filter( 'woocommerce_sale_flash', array( $this, 'hide_sales_flash' ), PHP_INT_MAX, 3 );

			// Variable product specific hooks.
			if ( Compatibility::get_setting( 'variable', 'enabled', true ) ) {
				if ( Compatibility::get_setting( 'variable', array( 'views', 'variation', 'enabled' ), true ) ) {
					add_filter( 'woocommerce_variation_is_visible', array( $this, 'make_variation_visible_with_empty_price' ), PHP_INT_MAX, 4 );
					add_action( 'admin_head', array( $this, 'hide_variation_price_required_placeholder' ), PHP_INT_MAX );
				}
				if ( Compatibility::get_setting( 'general', 'hide_variations_atc_button', true ) ) {
					add_action( 'wp_head', array( $this, 'hide_disabled_variation_add_to_cart_button' ) );
				}
			}

			// Per product meta box is handled by the metabox class.

			// Force "Call for Price" for all products.
			if ( Compatibility::get_setting( 'general', array( 'force', 'all_products' ), false ) ) {
				$this->hook_price_filters( 'make_empty_price' );
			}

			// Out of stock products.
			if ( Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false ) ) {
				$this->hook_price_filters( 'make_empty_price_out_of_stock' );
			}

			// By product taxonomy.
			if ( Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'enabled' ), false ) ) {
				$this->hook_price_filters( 'make_empty_price_per_taxonomy' );
			}

			// By product price range.
			if ( Compatibility::get_setting( 'general', array( 'force', 'by_price', 'enabled' ), false ) ) {
				$this->hook_price_filters( 'make_empty_price_by_product_price' );
			}

			// Variation prices hash for cache busting.
			add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'get_variation_prices_hash' ), PHP_INT_MAX, 3 );

			// Button label on archives.
			if ( Compatibility::get_setting( 'general', 'change_button_text', false ) ) {
				add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'change_button_text' ), PHP_INT_MAX, 2 );
				if ( '' !== Compatibility::get_setting( 'general', 'button_url', '' ) ) {
					add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'redirect_button_url' ), PHP_INT_MAX, 2 );
				}
			}

			// Hide add-to-cart button on archives.
			if ( Compatibility::get_setting( 'general', 'hide_button', false ) ) {
				add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'remove_button_on_archives' ), PHP_INT_MAX, 2 );
			}

			// Hide main variable price.
			$hide_type = Compatibility::get_setting( 'general', 'hide_main_variable_price', 'no' );
			if ( 'yes' === $hide_type ) {
				add_filter( 'woocommerce_variable_price_html', array( $this, 'hide_main_variable_price_on_single_product_page' ), PHP_INT_MAX );
			} elseif ( 'yes_with_css' === $hide_type ) {
				add_action( 'wp_head', array( $this, 'hide_main_variable_price_on_single_product_page_with_css' ) );
			}

			// Force variation price always shown.
			if ( Compatibility::get_setting( 'general', 'force_variation_price', false ) ) {
				add_filter( 'woocommerce_show_variation_price', '__return_true', PHP_INT_MAX );
			}

			// Zero-price products: show CFP text and remove ATC button.
			if ( Compatibility::get_setting( 'general', array( 'force', 'for_zero_price' ), false ) ) {
				add_filter( 'woocommerce_get_price_html', array( $this, 'alg_wc_cfp_handle_cfp_text' ), 10, 2 );
				add_filter( 'woocommerce_is_purchasable', array( $this, 'alg_call_for_price_to_remove_atc_button' ), 10, 2 );
			}

			// For all products text (show CFP label even with price).
			if ( Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false ) ) {
				add_filter( 'woocommerce_get_price_html', array( $this, 'alg_wc_cfp_handle_cfp_text' ), 10, 2 );
				add_filter( 'woocommerce_is_purchasable', array( $this, 'alg_cfp_remove_atc_button_for_priced_products' ), 10, 2 );
			}

			// Out-of-stock products: show CFP text if enabled.
			if ( Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false ) ) {
				add_filter( 'woocommerce_get_price_html', array( $this, 'alg_wc_cfp_handle_cfp_text' ), 10, 2 );
			}

			// Keep hidden prices out of machine-readable data (Store API, JSON-LD, variation JSON).
			if ( $this->is_any_price_hiding_mode_enabled() ) {
				add_filter( 'woocommerce_structured_data_product', array( $this, 'remove_hidden_price_from_structured_data' ), PHP_INT_MAX, 2 );
				add_filter( 'woocommerce_available_variation', array( $this, 'remove_hidden_price_from_variation_data' ), PHP_INT_MAX, 3 );
				add_filter( 'rest_request_after_callbacks', array( $this, 'remove_hidden_price_from_store_api' ), PHP_INT_MAX, 3 );
				// Product queries filter and sort on the real prices in wc_product_meta_lookup: keep hidden products out of that.
				add_filter( 'posts_clauses', array( $this, 'exclude_hidden_prices_from_product_query' ), PHP_INT_MAX, 2 );
				add_filter( 'query', array( $this, 'exclude_hidden_prices_from_price_range_query' ), PHP_INT_MAX );
			}
		}

		// Variation per-product overrides.
		if ( Compatibility::get_setting( 'general', array( 'force', 'for_zero_price_variation' ), false ) ) {
			add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'alg_call_for_price_add_variable_field' ), 10, 3 );
			add_action( 'woocommerce_save_product_variation', array( $this, 'variable_save_fields' ), 10, 2 );
			add_filter( 'woocommerce_available_variation', array( $this, 'alg_call_for_price_save_content_on_frontent' ), 10, 1 );
			add_action( 'woocommerce_variable_add_to_cart', array( $this, 'alg_call_for_price_display_frontent' ), 10 );
			// Enforce the per-variation Call for Price on the server, not only in JavaScript.
			add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'make_cfp_variation_unpurchasable' ), PHP_INT_MAX, 2 );
			// Keep the real price of Call for Price variations out of the Store API.
			if ( false === has_filter( 'rest_request_after_callbacks', array( $this, 'remove_hidden_price_from_store_api' ) ) ) {
				add_filter( 'rest_request_after_callbacks', array( $this, 'remove_hidden_price_from_store_api' ), PHP_INT_MAX, 3 );
			}
		}

		// Clear product count cache on product changes.
		add_action( 'save_post_product', array( $this, 'clear_cfp_product_count_cache' ) );
		add_action( 'wp_trash_post', array( $this, 'clear_cfp_product_count_cache' ) );
		add_action( 'delete_post', array( $this, 'clear_cfp_product_count_cache' ) );
		add_action( 'updated_post_meta', array( $this, 'clear_cfp_product_count_cache' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'clear_cfp_product_count_cache' ), 10, 4 );

		// Admin script for deactivation survey.
		add_action( 'admin_enqueue_scripts', array( $this, 'alg_call_for_price_setting_script' ) );
	}

	/**
	 * Clear the cached product count when a product's CFP settings are updated.
	 *
	 * @return void
	 */
	public static function clear_cfp_product_count_cache() {
		delete_transient( 'cfp_pro_enabled_product_count' );
	}

	/**
	 * Enqueue CSS on the product listing page (admin).
	 *
	 * @return void
	 */
	public function css_on_all_products_page() {
		$screen = get_current_screen();
		if ( ! isset( $screen->id ) || 'edit-product' !== $screen->id ) {
			return;
		}
		?>
		<style>
			.column-price .alg-cfp-btn {
				white-space: normal !important;
				padding: 4px 8px;
				line-height: 2;
			}
		</style>
		<?php
	}

	/**
	 * Enqueue JavaScript for deactivation survey.
	 *
	 * @return void
	 */
	public static function alg_call_for_price_setting_script() {
		$plugin_url = CFP_LITE_PLUGIN_URL;
		wp_register_script(
			'tyche',
			$plugin_url . '/assets/js/tyche.js',
			array( 'jquery' ),
			CFP_LITE_VERSION,
			true
		);
		wp_enqueue_script( 'tyche' );
	}

	/**
	 * Retrieve setting for zero-priced products.
	 *
	 * @return bool
	 */
	public function alg_wc_cfp_setting_for_zero_priced_product() {
		return Compatibility::get_setting( 'general', array( 'force', 'for_zero_price' ), false );
	}

	/**
	 * Retrieve setting for showing stock status on empty price products.
	 *
	 * @return bool
	 */
	public function alg_wc_cfp_stock_setting_for_empty_price_product() {
		return Compatibility::get_setting( 'general', 'show_stock_for_empty_price', false );
	}

	/**
	 * Determine if per-product override is enabled for a given product.
	 *
	 * @param int $_product_id Product ID.
	 * @return bool
	 */
	public function is_enabled_per_product( $_product_id ) {
		$meta = Compatibility::get_product_meta( $_product_id );
		return ( true === Compatibility::get_setting( 'general', 'per_product_enabled', false )
			&& 'yes' === ( $meta['enabled'] ?? 'no' ) );
	}

	/**
	 * Fetch product price after applying zero/empty price rules.
	 *
	 * @param mixed  $price     Product price.
	 * @param object $_product  Product object.
	 * @return mixed
	 */
	public function fetch_product_price_if_zero_or_empty( $price, $_product ) {
		$is_zero_price_enabled = $this->alg_wc_cfp_setting_for_zero_priced_product();
		if ( false === $is_zero_price_enabled ) {
			if ( 0.0 === (float) $price ) {
				return $price;
			}
			return '';
		} else {
			if ( 0.0 === (float) $price ) {
				$status = apply_filters( 'alg_call_for_price_for_zero_price_products', false, $_product->get_id() );
				if ( true === $status ) {
					return $price;
				}
				return '';
			}
			return '';
		}
	}

	/**
	 * Hook price filters for a given method.
	 *
	 * @param string $function_name Method name to hook.
	 * @return void
	 */
	public function hook_price_filters( $function_name ) {
		$filter = $this->is_wc_below_3_0_0 ? 'woocommerce_get_price' : 'woocommerce_product_get_price';
		add_filter( $filter, array( $this, $function_name ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_variation_prices_price', array( $this, $function_name ), PHP_INT_MAX, 2 );
		if ( ! $this->is_wc_below_3_0_0 ) {
			add_filter( 'woocommerce_product_variation_get_price', array( $this, $function_name ), PHP_INT_MAX, 2 );
		}
	}

	public function make_empty_price( $price, $_product ) {
		$exclude_products   = Compatibility::get_setting( 'general', array( 'exclude', 'products' ), array() );
		$exclude_categories = Compatibility::get_setting( 'general', array( 'exclude', 'categories' ), array() );

		if ( $_product instanceof \WC_Product && 'variation' === $_product->get_type() ) {
			$product_id = $_product->get_parent_id();
		} else {
			$product_id = $_product->get_id();
		}

		if ( in_array( $product_id, $exclude_products, true ) ) {
			return $price;
		}

		$categories = get_the_terms( $product_id, 'product_cat' );
		if ( $categories && ! is_wp_error( $categories ) ) {
			foreach ( $categories as $cat ) {
				if ( in_array( $cat->term_id, $exclude_categories, true ) ) {
					return $price;
				}
			}
		}

		return $this->fetch_product_price_if_zero_or_empty( $price, $_product );
	}

	/**
	 * Force empty price for out-of-stock products.
	 *
	 * @param mixed  $price     Product price.
	 * @param object $_product  Product object.
	 * @return mixed
	 */
	public function make_empty_price_out_of_stock( $price, $_product ) {
		if ( ! $_product->is_in_stock() ) {
			return $this->fetch_product_price_if_zero_or_empty( $price, $_product );
		}
		return $price;
	}

	/**
	 * Force empty price based on product taxonomy.
	 *
	 * @param mixed  $price     Product price.
	 * @param object $_product  Product object.
	 * @return mixed
	 */
	public function make_empty_price_per_taxonomy( $price, $_product ) {
		$exclude_products = Compatibility::get_setting( 'general', array( 'exclude', 'products' ), array() );
		if ( in_array( $_product->get_id(), $exclude_products, true ) ) {
			return $price;
		}

		$product_id = ( $this->is_wc_below_3_0_0 )
			? $_product->id
			: ( $_product->is_type( 'variation' ) ? $_product->get_parent_id() : $_product->get_id() );

		return $this->is_hidden_by_taxonomy( $product_id ) ? '' : $price;
	}

	/**
	 * Whether the "by category / tag" rule hides this product's price.
	 *
	 * The product's terms are checked in the order get_the_terms() returns them
	 * (by name): the first term that is an excluded category shows the price, the
	 * first forced term hides it. Shared by the price filter and the SQL used for
	 * price filtering/sorting so both give the same answer.
	 *
	 * @param int $product_id Product ID (parent ID for variations).
	 * @return bool
	 */
	public function is_hidden_by_taxonomy( $product_id ) {
		$exclude_cats = Compatibility::get_setting( 'general', array( 'exclude', 'categories' ), array() );
		foreach ( array( 'product_cat', 'product_tag' ) as $taxonomy ) {
			$term_ids = Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', $taxonomy ), array() );
			if ( empty( $term_ids ) ) {
				continue;
			}
			$product_terms = get_the_terms( $product_id, $taxonomy );
			if ( ! empty( $product_terms ) && ! is_wp_error( $product_terms ) ) {
				foreach ( $product_terms as $product_term ) {
					if ( in_array( $product_term->term_id, (array) $exclude_cats ) ) {
						return false;
					}
					if ( in_array( $product_term->term_id, (array) $term_ids ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Force empty price based on product price range.
	 *
	 * @param mixed  $price     Product price.
	 * @param object $_product  Product object.
	 * @return mixed
	 */
	public function make_empty_price_by_product_price( $price, $_product ) {
		$min_price = Compatibility::get_setting( 'general', array( 'force', 'by_price', 'min' ), 0 );
		$max_price = Compatibility::get_setting( 'general', array( 'force', 'by_price', 'max' ), 0 );

		if ( '0' === $min_price && '0' === $max_price ) {
			return $price;
		}
		if ( '0' === $max_price ) {
			$max_price = PHP_INT_MAX;
		}

		if ( $price >= $min_price && $price <= $max_price ) {
			return $this->fetch_product_price_if_zero_or_empty( $price, $_product );
		}

		if ( 0.0 === (float) $price ) {
			$is_zero_price_enabled = $this->alg_wc_cfp_setting_for_zero_priced_product();
			if ( ! $is_zero_price_enabled ) {
				return $price;
			}
			$status = apply_filters( 'alg_call_for_price_for_zero_price_products', false, $_product->get_id() );
			if ( true === $status ) {
				return $price;
			}
			return '';
		}
		return $price;
	}

	/**
	 * Make variations visible even if they have an empty price.
	 *
	 * @param bool   $visible        Current visibility.
	 * @param int    $_variation_id  Variation ID.
	 * @param int    $_id            Product ID.
	 * @param object $_product       Product object.
	 * @return bool
	 */
	public function make_variation_visible_with_empty_price( $visible, $_variation_id, $_id, $_product ) {
		if ( '' === $_product->get_price() ) {
			$visible = true;
			if ( 'publish' !== get_post_status( $_variation_id ) ) {
				$visible = false;
			}
		}
		return $visible;
	}

	/**
	 * Hide the "price required" placeholder in variation admin.
	 *
	 * @return void
	 */
	public function hide_variation_price_required_placeholder() {
		?>
		<style>
			div.variable_pricing input.wc_input_price::-webkit-input-placeholder { color: transparent; }
			div.variable_pricing input.wc_input_price:-moz-placeholder { color: transparent; }
			div.variable_pricing input.wc_input_price::-moz-placeholder { color: transparent; }
			div.variable_pricing input.wc_input_price:-ms-input-placeholder { color: transparent; }
		</style>
		<?php
	}

	/**
	 * Hide the "Add to Cart" button for disabled variations.
	 *
	 * @return void
	 */
	public function hide_disabled_variation_add_to_cart_button() {
		?>
		<style>div.woocommerce-variation-add-to-cart-disabled { display: none !important; }</style>
		<?php
	}

	/**
	 * Add custom fields to variable product variations in admin.
	 *
	 * @param int    $loop            Loop index.
	 * @param array  $variation_data  Variation data.
	 * @param object $variation       Variation post object.
	 * @return void
	 */
	public function alg_call_for_price_add_variable_field( $loop, $variation_data, $variation ) {
		$enabled = get_post_meta( $variation->ID, 'variation_check', true );
		$text    = get_post_meta( $variation->ID, 'variation_text', true );

		woocommerce_wp_checkbox(
			array(
				'id'    => 'cfp_enable_for_variation[' . $loop . ']',
				'label' => '<span style="margin-left:10px">' . esc_html__( 'Enable Call For Price', 'woocommerce-call-for-price' ) . '</span>',
				'value' => $enabled,
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => 'cfp_custom_text_for_variation[' . $loop . ']',
				'label'         => esc_html__( 'Call For Price Text', 'woocommerce-call-for-price' ),
				'wrapper_class' => 'form-row',
				'placeholder'   => '<strong> Call for Price</strong>',
				'description'   => esc_html__( 'This will replace the variation price when call for price is enabled for this variation.', 'woocommerce-call-for-price' ),
				'desc_tip'      => true,
				'value'         => $text,
			)
		);
	}

	/**
	 * Save variation custom fields.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop         Loop index.
	 * @return void
	 */
	public function variable_save_fields( $variation_id, $loop ) {
		$checkbox = ! empty( $_POST['cfp_enable_for_variation'][ $loop ] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification
		$text     = isset( $_POST['cfp_custom_text_for_variation'][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST['cfp_custom_text_for_variation'][ $loop ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		update_post_meta( $variation_id, 'variation_text', $text );
		update_post_meta( $variation_id, 'variation_check', $checkbox );
	}

	/**
	 * Add custom data to the variation object for frontend use.
	 *
	 * @param array $variation Variation data.
	 * @return array
	 */
	public function alg_call_for_price_save_content_on_frontent( $variation ) {
		$variation['cfp_text_content']     = get_post_meta( $variation['variation_id'], 'variation_text', true );
		$variation['cfp_enable_variation'] = get_post_meta( $variation['variation_id'], 'variation_check' );

		// Do not send the real price of a Call for Price variation to the browser.
		if ( $this->is_cfp_enabled_for_variation( $variation['variation_id'] ) ) {
			$text = '' !== $variation['cfp_text_content'] ? $variation['cfp_text_content'] : __( 'Call for Price', 'woocommerce-call-for-price' );

			$variation['price_html']            = '<span class="cfp-text">' . esc_html( $text ) . '</span>';
			$variation['display_price']         = '';
			$variation['display_regular_price'] = '';
		}
		return $variation;
	}

	/**
	 * Whether Call for Price is enabled on an individual variation.
	 *
	 * @param int $variation_id Variation ID.
	 * @return bool
	 */
	public function is_cfp_enabled_for_variation( $variation_id ) {
		return 'yes' === get_post_meta( $variation_id, 'variation_check', true );
	}

	/**
	 * Prevent variations with Call for Price enabled from being added to the cart.
	 *
	 * @param bool   $is_purchasable Current purchasable status.
	 * @param object $variation      Variation product object.
	 * @return bool
	 */
	public function make_cfp_variation_unpurchasable( $is_purchasable, $variation ) {
		if ( $variation instanceof \WC_Product && $this->is_cfp_enabled_for_variation( $variation->get_id() ) ) {
			return false;
		}
		return $is_purchasable;
	}

	/**
	 * Whether any setting that hides product prices is enabled.
	 *
	 * @return bool
	 */
	public function is_any_price_hiding_mode_enabled() {
		return Compatibility::get_setting( 'general', array( 'force', 'all_products' ), false )
			|| Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false )
			|| Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'enabled' ), false )
			|| Compatibility::get_setting( 'general', array( 'force', 'by_price', 'enabled' ), false )
			|| Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false );
	}

	/**
	 * Whether the label is switched on for a product type on at least one view.
	 *
	 * alg_wc_cfp_handle_cfp_text() shows the label only on enabled views. When every view
	 * is off, the price is visible on every page, so it is not treated as hidden.
	 *
	 * @param string $product_type Product type (simple, variable, grouped, external...).
	 * @return bool
	 */
	public function is_label_enabled_for_type( $product_type ) {
		if ( true !== Compatibility::get_setting( $product_type, 'enabled', true ) ) {
			return false;
		}

		$views = array( 'single', 'related', 'home', 'page', 'archive' );
		if ( 'variable' === $product_type ) {
			$views[] = 'variation';
		}
		foreach ( $views as $view ) {
			if ( true === Compatibility::get_setting( $product_type, array( 'views', $view, 'enabled' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the "Show on Products With a Price Set" label replaces this product's price.
	 *
	 * Mirrors the checks in alg_wc_cfp_handle_cfp_text(). The view a request is for is
	 * unknown (Store API, cart), so the label counts as applied when it is on for at
	 * least one view: the price is hidden on those pages and must not leak elsewhere.
	 *
	 * @param object $_product Product object.
	 * @return bool
	 */
	public function is_price_set_label_applied( $_product ) {
		if ( ! Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false ) ) {
			return false;
		}

		$price = $_product->get_price();
		if ( '' === $price || 0.0 === (float) $price ) {
			return false;
		}

		if ( $_product->is_type( 'variation' ) ) {
			$product_id   = $_product->get_parent_id();
			$product_type = 'variable';
		} else {
			$product_id   = $_product->get_id();
			$product_type = $_product->get_type();
		}

		if ( $this->is_enabled_per_product( $product_id ) ) {
			return true;
		}

		return $this->is_label_enabled_for_type( $product_type );
	}

	/**
	 * Whether Call for Price hides the price of this product from visitors.
	 *
	 * @param mixed $_product Product object.
	 * @return bool
	 */
	public function is_price_hidden( $_product ) {
		if ( ! $_product instanceof \WC_Product ) {
			return false;
		}

		// Force modes replace the price with an empty string.
		if ( '' === $_product->get_price() ) {
			return true;
		}

		// Call for Price switched on for this individual variation.
		if ( $_product->is_type( 'variation' )
			&& Compatibility::get_setting( 'general', array( 'force', 'for_zero_price_variation' ), false )
			&& $this->is_cfp_enabled_for_variation( $_product->get_id() ) ) {
			return true;
		}

		return $this->is_price_set_label_applied( $_product );
	}

	/**
	 * Whether product queries in this request should leave out hidden prices.
	 * Admin screens keep the real prices (Quick Edit, sorting the product list).
	 *
	 * @return bool
	 */
	private function should_protect_price_queries() {
		return ! is_admin() || wp_doing_ajax();
	}

	/**
	 * Comma-separated list of integer IDs, or '' when empty.
	 *
	 * @param array $ids IDs.
	 * @return string
	 */
	private function sql_id_list( $ids ) {
		$ids = array_unique( array_filter( array_map( 'absint', (array) $ids ) ) );
		return implode( ',', $ids );
	}

	/**
	 * Subquery selecting the products in the given terms.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $term_ids Comma-separated term IDs.
	 * @return string
	 */
	private function sql_products_in_terms( $taxonomy, $term_ids ) {
		global $wpdb;
		return $wpdb->prepare(
			"SELECT cfp_tr.object_id FROM {$wpdb->term_relationships} cfp_tr
			INNER JOIN {$wpdb->term_taxonomy} cfp_tt ON cfp_tt.term_taxonomy_id = cfp_tr.term_taxonomy_id
			WHERE cfp_tt.taxonomy = %s AND cfp_tt.term_id IN ( {$term_ids} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
			$taxonomy
		);
	}

	/**
	 * Products matched by a forced category/tag that also sit in an excluded category
	 * and whose price is shown (see is_hidden_by_taxonomy()).
	 *
	 * Whether such a product's price is shown depends on the order of its terms, which
	 * SQL cannot reproduce reliably, so these few products are checked in PHP with the
	 * same function the price filter uses.
	 *
	 * @param string $forced_condition SQL condition (alias cfp_p) for products in forced terms.
	 * @return int[]
	 */
	private function get_taxonomy_overlap_shown_ids( $forced_condition ) {
		global $wpdb;
		$excl_cats = $this->sql_id_list( (array) Compatibility::get_setting( 'general', array( 'exclude', 'categories' ), array() ) );
		if ( '' === $excl_cats ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- built from integers and prepared subqueries.
		$overlap = array_map(
			'intval',
			$wpdb->get_col(
				"SELECT cfp_p.ID FROM {$wpdb->posts} cfp_p
				WHERE cfp_p.post_type = 'product' AND {$forced_condition}
				AND cfp_p.ID IN ( " . $this->sql_products_in_terms( 'product_cat', $excl_cats ) . ' )'
			)
		);
		if ( empty( $overlap ) ) {
			return array();
		}

		update_object_term_cache( $overlap, 'product' );
		$shown = array();
		foreach ( $overlap as $product_id ) {
			if ( ! $this->is_hidden_by_taxonomy( $product_id ) ) {
				$shown[] = $product_id;
			}
		}
		return $shown;
	}

	/**
	 * IDs of products with the per-product Call for Price setting switched on.
	 *
	 * @return int[]
	 */
	private function get_per_product_enabled_ids() {
		global $wpdb;

		if ( true !== Compatibility::get_setting( 'general', 'per_product_enabled', false ) ) {
			return array();
		}

		// Candidates by a loose match, then the exact check used everywhere else.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$candidates = $wpdb->get_col(
			"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'product'
			WHERE ( pm.meta_key = '_cfp_pro_product_settings' AND pm.meta_value LIKE '%yes%' )
			   OR ( pm.meta_key = '_alg_wc_call_for_price_enabled' AND pm.meta_value = 'yes' )"
		);

		$ids = array();
		foreach ( $candidates as $id ) {
			if ( $this->is_enabled_per_product( (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * SQL subquery that selects the IDs of products and variations whose price
	 * Call for Price hides. Mirrors the price-hiding modes, at product level.
	 *
	 * @return string SQL, or '' when nothing is hidden.
	 */
	public function get_hidden_price_products_sql() {
		global $wpdb;

		if ( null !== $this->hidden_price_products_sql ) {
			return $this->hidden_price_products_sql;
		}

		$conditions = array();

		// Force: all products, except excluded products and categories (strict match, as in make_empty_price()).
		if ( Compatibility::get_setting( 'general', array( 'force', 'all_products' ), false ) ) {
			$condition     = '1=1';
			$excl_products = $this->sql_id_list( array_filter( (array) Compatibility::get_setting( 'general', array( 'exclude', 'products' ), array() ), 'is_int' ) );
			$excl_cats     = $this->sql_id_list( array_filter( (array) Compatibility::get_setting( 'general', array( 'exclude', 'categories' ), array() ), 'is_int' ) );
			if ( '' !== $excl_products ) {
				$condition .= " AND cfp_p.ID NOT IN ( {$excl_products} )";
			}
			if ( '' !== $excl_cats ) {
				$condition .= ' AND cfp_p.ID NOT IN ( ' . $this->sql_products_in_terms( 'product_cat', $excl_cats ) . ' )';
			}
			$conditions[] = "( {$condition} )";
		}

		// Force: out-of-stock products.
		if ( Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false ) ) {
			$conditions[] = "cfp_l.stock_status = 'outofstock'";
		}

		// Force: by category / tag.
		if ( Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'enabled' ), false ) ) {
			$terms = array();
			foreach ( array( 'product_cat', 'product_tag' ) as $taxonomy ) {
				$ids = $this->sql_id_list( Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', $taxonomy ), array() ) );
				if ( '' !== $ids ) {
					$terms[] = 'cfp_p.ID IN ( ' . $this->sql_products_in_terms( $taxonomy, $ids ) . ' )';
				}
			}
			if ( $terms ) {
				$condition     = '( ' . implode( ' OR ', $terms ) . ' )';
				$excl_products = $this->sql_id_list( array_filter( (array) Compatibility::get_setting( 'general', array( 'exclude', 'products' ), array() ), 'is_int' ) );
				if ( '' !== $excl_products ) {
					$condition .= " AND cfp_p.ID NOT IN ( {$excl_products} )";
				}
				$shown = $this->sql_id_list( $this->get_taxonomy_overlap_shown_ids( $condition ) );
				if ( '' !== $shown ) {
					$condition .= " AND cfp_p.ID NOT IN ( {$shown} )";
				}
				$conditions[] = "( {$condition} )";
			}
		}

		// Force: by price range (same reading of the settings as make_empty_price_by_product_price()).
		if ( Compatibility::get_setting( 'general', array( 'force', 'by_price', 'enabled' ), false ) ) {
			$min = Compatibility::get_setting( 'general', array( 'force', 'by_price', 'min' ), 0 );
			$max = Compatibility::get_setting( 'general', array( 'force', 'by_price', 'max' ), 0 );
			if ( ! ( '0' === $min && '0' === $max ) ) {
				$condition = $wpdb->prepare( 'cfp_l.min_price >= %f', (float) $min );
				if ( '0' !== $max ) {
					$condition .= $wpdb->prepare( ' AND cfp_l.min_price <= %f', (float) $max );
				}
				$conditions[] = "( {$condition} )";
			}
		}

		// Label on products with a price set: product types with the label on, and per-product overrides.
		if ( Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false ) ) {
			$labels   = array();
			$type_ids = array();
			$types    = get_terms(
				array(
					'taxonomy'   => 'product_type',
					'hide_empty' => false,
				)
			);
			if ( is_array( $types ) ) {
				foreach ( $types as $type ) {
					if ( $this->is_label_enabled_for_type( $type->slug ) ) {
						$type_ids[] = $type->term_id;
					}
				}
			}
			$type_ids = $this->sql_id_list( $type_ids );
			if ( '' !== $type_ids ) {
				$labels[] = 'cfp_p.ID IN ( ' . $this->sql_products_in_terms( 'product_type', $type_ids ) . ' )';
			}
			$per_product = $this->sql_id_list( $this->get_per_product_enabled_ids() );
			if ( '' !== $per_product ) {
				$labels[] = "cfp_p.ID IN ( {$per_product} )";
			}
			if ( $labels ) {
				$conditions[] = '( ' . implode( ' OR ', $labels ) . ' )';
			}
		}

		$parts = array();
		if ( $conditions ) {
			// Zero prices are shown as 0 or as the label, so they are not hidden information.
			$products = "SELECT cfp_p.ID FROM {$wpdb->posts} cfp_p
				INNER JOIN {$wpdb->wc_product_meta_lookup} cfp_l ON cfp_l.product_id = cfp_p.ID
				WHERE cfp_p.post_type = 'product' AND cfp_l.max_price > 0 AND ( " . implode( ' OR ', $conditions ) . ' )';
			$parts[]  = $products;
			$parts[]  = "SELECT cfp_v.ID FROM {$wpdb->posts} cfp_v WHERE cfp_v.post_type = 'product_variation' AND cfp_v.post_parent IN ( {$products} )";
		}

		if ( Compatibility::get_setting( 'general', array( 'force', 'for_zero_price_variation' ), false ) ) {
			$parts[] = "SELECT cfp_m.post_id AS ID FROM {$wpdb->postmeta} cfp_m WHERE cfp_m.meta_key = 'variation_check' AND cfp_m.meta_value = 'yes'";
		}

		$this->hidden_price_products_sql = implode( ' UNION ', $parts );
		return $this->hidden_price_products_sql;
	}

	/**
	 * Keep hidden prices out of product queries that filter or sort on price.
	 *
	 * Price filter: hidden products have no visible price, so they do not match it.
	 * Price sorting: hidden products go last, ordered by ID instead of price.
	 *
	 * @param array     $clauses  Query clauses.
	 * @param \WP_Query $wp_query Query.
	 * @return array
	 */
	public function exclude_hidden_prices_from_product_query( $clauses, $wp_query ) {
		global $wpdb;

		if ( ! $this->should_protect_price_queries() ) {
			return $clauses;
		}

		$price_column = '/wc_product_meta_lookup\.`?(min|max)_price`?/';
		$filters      = isset( $clauses['where'] ) && preg_match( $price_column, $clauses['where'] );
		$sorts        = isset( $clauses['orderby'] ) && preg_match( $price_column, $clauses['orderby'] );
		if ( ! $filters && ! $sorts ) {
			return $clauses;
		}

		$hidden = $this->get_hidden_price_products_sql();
		if ( '' === $hidden ) {
			return $clauses;
		}

		if ( $filters ) {
			$clauses['where'] .= " AND {$wpdb->posts}.ID NOT IN ( {$hidden} )";
		}

		if ( $sorts ) {
			$is_hidden          = "{$wpdb->posts}.ID IN ( {$hidden} )";
			$clauses['orderby'] = "( {$is_hidden} ) ASC, " . preg_replace(
				$price_column,
				"( CASE WHEN {$is_hidden} THEN NULL ELSE wc_product_meta_lookup." . '${1}' . '_price END )',
				$clauses['orderby']
			);
		}

		return $clauses;
	}

	/**
	 * Leave hidden products out of the price range (min/max) shown by price filters.
	 *
	 * WooCommerce builds this query in three places (Store API collection data, the classic
	 * price filter widget and the product filter blocks), all with the same shape.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function exclude_hidden_prices_from_price_range_query( $query ) {
		global $wpdb;

		if ( $this->building_hidden_price_sql || false === stripos( $query, 'min( min_price )' ) || ! $this->should_protect_price_queries() ) {
			return $query;
		}

		$pattern = '/^\s*SELECT\s+min\(\s*min_price\s*\)\s+as\s+min_price\s*,\s*MAX\(\s*max_price\s*\)\s+as\s+max_price\s+FROM\s+`?' . preg_quote( $wpdb->wc_product_meta_lookup, '/' ) . '`?\s+WHERE\s+/i';
		if ( ! preg_match( $pattern, $query ) ) {
			return $query;
		}

		$this->building_hidden_price_sql = true;
		$hidden                          = $this->get_hidden_price_products_sql();
		$this->building_hidden_price_sql = false;

		if ( '' === $hidden ) {
			return $query;
		}

		return rtrim( $query, " \t\n\r;" ) . " AND product_id NOT IN ( {$hidden} )";
	}

	/**
	 * Remove the offer (price) from schema.org structured data when the price is hidden.
	 *
	 * @param array  $markup   Structured data.
	 * @param object $_product Product object.
	 * @return array
	 */
	public function remove_hidden_price_from_structured_data( $markup, $_product ) {
		if ( is_array( $markup ) && isset( $markup['offers'] ) && $this->is_price_hidden( $_product ) ) {
			unset( $markup['offers'] );
		}
		return $markup;
	}

	/**
	 * Remove hidden prices from the variation data embedded in the product page.
	 *
	 * @param array  $data      Variation data.
	 * @param object $product   Parent product object.
	 * @param object $variation Variation object.
	 * @return array
	 */
	public function remove_hidden_price_from_variation_data( $data, $product, $variation ) {
		if ( is_array( $data ) && $this->is_price_hidden( $variation ) ) {
			$data['display_price']         = '';
			$data['display_regular_price'] = '';
		}
		return $data;
	}

	/**
	 * Remove hidden prices from WooCommerce Store API product responses.
	 *
	 * @param mixed            $response Response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function remove_hidden_price_from_store_api( $response, $handler, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		if ( ! preg_match( '#^/wc/store(?:/v\d+)?/products(?:/[^/]+)?/?$#', $request->get_route() ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		if ( isset( $data['id'], $data['prices'] ) ) {
			$data = $this->remove_hidden_price_from_store_api_item( $data );
		} else {
			foreach ( $data as $key => $item ) {
				if ( is_array( $item ) && isset( $item['id'], $item['prices'] ) ) {
					$data[ $key ] = $this->remove_hidden_price_from_store_api_item( $item );
				}
			}
		}

		$response->set_data( $data );
		return $response;
	}

	/**
	 * Blank the price fields of one Store API product item when its price is hidden.
	 *
	 * @param array $item Product data.
	 * @return array
	 */
	private function remove_hidden_price_from_store_api_item( $item ) {
		$product = wc_get_product( $item['id'] );
		if ( ! $product || ! $this->is_price_hidden( $product ) ) {
			return $item;
		}

		$is_object = is_object( $item['prices'] );
		$prices    = (array) $item['prices'];
		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
			if ( array_key_exists( $key, $prices ) ) {
				$prices[ $key ] = '';
			}
		}
		if ( array_key_exists( 'price_range', $prices ) ) {
			$prices['price_range'] = null;
		}
		$item['prices'] = $is_object ? (object) $prices : $prices;

		if ( isset( $item['on_sale'] ) ) {
			$item['on_sale'] = false;
		}
		return $item;
	}

	/**
	 * Output inline JavaScript for variation price replacement.
	 *
	 * @return void
	 */
	public function alg_call_for_price_display_frontent() {
		wp_enqueue_script( 'wc-add-to-cart-variation' );
		$default_text = esc_js( __( 'Call for Price', 'woocommerce-call-for-price' ) );
		$js           = "
			(function($) {
				$(document).on('found_variation','form.cart',function(event,variation){
					setTimeout(function() {
						var cfpText = variation.cfp_text_content || '$default_text';
						if ( 'yes' === variation.cfp_enable_variation[0] ) {
							$('.woocommerce-variation-price').html('<span class=\"cfp-text\">' + cfpText + '</span>');
							$('.single_add_to_cart_button').hide();
							$('.quantity').hide();
						} else {
							$('.woocommerce-variation-price').html(variation.price_html);
							$('.single_add_to_cart_button').show();
							$('.quantity').show();
						}
					}, 1000);
				});
			})(jQuery);
		";
		wp_add_inline_script( 'wc-add-to-cart-variation', $js );
	}

	/**
	 * Hide the sale flash for empty price products.
	 *
	 * @param string $onsale_html  Sale HTML.
	 * @param object $post         Post object.
	 * @param object $_product     Product object.
	 * @return string
	 */
	public function hide_sales_flash( $onsale_html, $post, $_product ) {
		if ( true === Compatibility::get_setting( 'general', 'hide_sale_tag', true ) && '' === $_product->get_price() ) {
			return '';
		}
		return $onsale_html;
	}

	/**
	 * Change the "Add to Cart" button text on archives.
	 *
	 * @param string $text      Default text.
	 * @param object $_product  Product object.
	 * @return string
	 */
	public function change_button_text( $text, $_product ) {
		$price       = $_product->get_price();
		$zero_enabled = Compatibility::get_setting( 'general', array( 'force', 'for_zero_price' ), false );
		$force_text  = Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false );

		if ( '' === $price || ( 0.0 === (float) $price && $zero_enabled ) || $force_text ) {
			return apply_filters( 'alg_call_for_price', __( 'Call for Price', 'woocommerce-call-for-price' ), 'button_text' );
		}
		return $text;
	}

	/**
	 * Redirect the "Add to Cart" URL on archives.
	 *
	 * @param string $url       Default URL.
	 * @param object $_product  Product object.
	 * @return string
	 */
	public function redirect_button_url( $url, $_product ) {
		$price       = $_product->get_price();
		$zero_enabled = Compatibility::get_setting( 'general', array( 'force', 'for_zero_price' ), false );
		$force_text  = Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false );

		if ( '' === $price || ( 0.0 === (float) $price && $zero_enabled ) || $force_text ) {
			return apply_filters( 'alg_call_for_price', __( 'Call for Price', 'woocommerce-call-for-price' ), 'button_url' );
		}
		return $url;
	}

	/**
	 * Remove the "Add to Cart" button on archives.
	 *
	 * @param string $link      Button HTML.
	 * @param object $_product  Product object.
	 * @return string
	 */
	public function remove_button_on_archives( $link, $_product ) {
		$price       = $_product->get_price();
		$zero_enabled = Compatibility::get_setting( 'general', array( 'force', 'for_zero_price' ), false );
		$force_text  = Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false );

		if ( '' === $price || ( 0.0 === (float) $price && $zero_enabled ) || $force_text ) {
			return '';
		}
		return $link;
	}

	/**
	 * Hide the variable price HTML on single product page.
	 *
	 * @param string $price_html Price HTML.
	 * @return string
	 */
	public function hide_main_variable_price_on_single_product_page( $price_html ) {
		return is_product() ? '' : $price_html;
	}

	/**
	 * Hide the variable price using CSS on single product page.
	 *
	 * @return void
	 */
	public function hide_main_variable_price_on_single_product_page_with_css() {
		?>
		<style>.single-product div.product-type-variable p.price { display: none !important; }</style>
		<?php
	}

	/**
	 * Add our settings to the variation prices hash.
	 *
	 * @param array  $price_hash Current hash array.
	 * @param object $_product   Product object.
	 * @param bool   $display    Whether to display.
	 * @return array
	 */
	public function get_variation_prices_hash( $price_hash, $_product, $display ) {
		$exclude_categories = Compatibility::get_setting( 'general', array( 'exclude', 'categories' ), array() );
		$exclude_products   = Compatibility::get_setting( 'general', array( 'exclude', 'products' ), array() );

		$categories = get_the_terms( $_product->get_id(), 'product_cat' );
		if ( $categories && is_array( $categories ) ) {
			foreach ( $categories as $cat ) {
				if ( in_array( $cat->term_id, $exclude_categories, true ) ) {
					return $price_hash;
				}
			}
		}
		if ( in_array( $_product->get_id(), $exclude_products, true ) ) {
			return $price_hash;
		}

		$price_hash['alg_call_for_price'] = array(
			'force_all'               => Compatibility::get_setting( 'general', array( 'force', 'all_products' ), false ),
			'force_out_of_stock'      => Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false ),
			'force_per_taxonomy'      => Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'enabled' ), false ),
			'force_per_taxonomy_cats' => Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'product_cat' ), array() ),
			'force_per_taxonomy_tags' => Compatibility::get_setting( 'general', array( 'force', 'by_taxonomy', 'product_tag' ), array() ),
			'force_by_price'          => Compatibility::get_setting( 'general', array( 'force', 'by_price', 'enabled' ), false ),
			'force_by_price_min'      => Compatibility::get_setting( 'general', array( 'force', 'by_price', 'min' ), 0 ),
			'force_by_price_max'      => Compatibility::get_setting( 'general', array( 'force', 'by_price', 'max' ), 0 ),
		);
		return $price_hash;
	}

	/**
	 * Replace empty price HTML with the Call for Price label.
	 *
	 * @param mixed  $price_html Current price HTML.
	 * @param object $_product   Product object.
	 * @return string
	 */
	public function on_empty_price( $price_html, $_product ) {
		$current_filter = current_filter();

		if ( $this->is_wc_below_3_0_0 ) {
			$_product_id  = $_product->id;
			$product_type = 'simple';
			switch ( $current_filter ) {
				case 'woocommerce_variable_empty_price_html':
				case 'woocommerce_variation_empty_price_html':
					$product_type = 'variable';
					break;
				case 'woocommerce_grouped_empty_price_html':
					$product_type = 'grouped';
					break;
				default:
					$product_type = $_product->is_type( 'external' ) ? 'external' : 'simple';
			}
		} else {
			$_product_id = $_product->is_type( 'variation' )
				? $_product->get_parent_id()
				: $_product->get_id();
			if ( $_product->is_type( 'variation' ) ) {
				$current_filter = 'woocommerce_variation_empty_price_html';
				$product_type   = 'variable';
			} else {
				$product_type = $_product->get_type();
			}
		}

		if ( $this->is_enabled_per_product( $_product_id ) ) {
			$product_type = 'per_product';
		}

		if ( 'per_product' !== $product_type && true !== Compatibility::get_setting( $product_type, 'enabled', true ) ) {
			return $price_html;
		}

		$view = 'single';
		if ( 'woocommerce_variation_empty_price_html' === $current_filter ) {
			$view = 'variation';
		} elseif ( is_single( $_product_id ) ) {
			$view = 'single';
		} elseif ( is_single() ) {
			$view = 'related';
		} elseif ( is_front_page() ) {
			$view = 'home';
		} elseif ( is_page() ) {
			$view = 'page';
		} elseif ( is_archive() ) {
			$view = 'archive';
		}

		if ( 'per_product' !== $product_type && true !== Compatibility::get_setting( $product_type, array( 'views', $view, 'enabled' ), true ) ) {
			return $price_html;
		}

		$label = apply_filters(
			'alg_call_for_price',
			'<strong>' . esc_html__( 'Call for Price', 'woocommerce-call-for-price' ) . '</strong>',
			'value',
			$product_type,
			$view,
			array( 'product_id' => $_product_id )
		);

		// For per-product, we might have additional call type handling, but the filter already handles it.
		return wp_kses_post( do_shortcode( $label ) );
	}

	/**
	 * Show CFP text for products with zero price, all products (force), or out-of-stock.
	 *
	 * @param mixed  $price_html Current price HTML.
	 * @param object $_product   Product object.
	 * @return string
	 */
	public function alg_wc_cfp_handle_cfp_text( $price_html, $_product ) {
		$current_filter = current_filter();

		if ( $this->is_wc_below_3_0_0 ) {
			$_product_id  = $_product->id;
			$product_type = 'simple';
			switch ( $current_filter ) {
				case 'woocommerce_variable_empty_price_html':
				case 'woocommerce_variation_empty_price_html':
					$product_type = 'variable';
					break;
				case 'woocommerce_grouped_empty_price_html':
					$product_type = 'grouped';
					break;
				default:
					$product_type = $_product->is_type( 'external' ) ? 'external' : 'simple';
			}
		} else {
			$_product_id = $_product->is_type( 'variation' )
				? $_product->get_parent_id()
				: $_product->get_id();
			if ( $_product->is_type( 'variation' ) ) {
				$current_filter = 'woocommerce_variation_empty_price_html';
				$product_type   = 'variable';
			} else {
				$product_type = $_product->get_type();
			}
		}

		if ( $this->is_enabled_per_product( $_product_id ) ) {
			$product_type = 'per_product';
		}

		if ( 'per_product' !== $product_type && true !== Compatibility::get_setting( $product_type, 'enabled', true ) ) {
			return $price_html;
		}

		$view = 'single';
		if ( 'woocommerce_variation_empty_price_html' === $current_filter ) {
			$view = 'variation';
		} elseif ( is_single( $_product_id ) ) {
			$view = 'single';
		} elseif ( is_single() ) {
			$view = 'related';
		} elseif ( is_front_page() ) {
			$view = 'home';
		} elseif ( is_page() ) {
			$view = 'page';
		} elseif ( is_archive() ) {
			$view = 'archive';
		}

		if ( 'per_product' !== $product_type && true !== Compatibility::get_setting( $product_type, array( 'views', $view, 'enabled' ), true ) ) {
			return $price_html;
		}

		$label = apply_filters(
			'alg_call_for_price',
			'<strong>' . esc_html__( 'Call for Price', 'woocommerce-call-for-price' ) . '</strong>',
			'value',
			$product_type,
			$view,
			array( 'product_id' => $_product_id )
		);

		$is_zero_price    = ( 0.0 === (float) $_product->get_price() );
		$has_price        = ( '' !== $_product->get_price() && 0.0 !== (float) $_product->get_price() );
		$is_out_of_stock  = ! $_product->is_in_stock();

		$show_cfp = false;

		// Zero price products.
		if ( $is_zero_price && $this->alg_wc_cfp_setting_for_zero_priced_product() ) {
			$status = apply_filters( 'alg_call_for_price_for_zero_price_products', false, $_product_id );
			if ( true !== $status ) {
				$show_cfp = true;
			}
		}

		// All products (force text).
		if ( $has_price && Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false ) ) {
			$show_cfp = true;
		}

		// Out-of-stock products (force text).
		if ( $is_out_of_stock && Compatibility::get_setting( 'general', array( 'force', 'out_of_stock' ), false ) ) {
			$show_cfp = true;
		}

		if ( $show_cfp ) {
			// Build the button if needed (call type handling).
			$button_html = $label; // fallback to plain text.
			// For per-product, we may have custom call type; but the filter already handles it.
			// We'll output the label as is.
			return do_shortcode( $label );
		}

		return $price_html;
	}

	/**
	 * Remove the Add to Cart button for zero-price products.
	 *
	 * @param bool   $is_purchasable Current purchasable status.
	 * @param object $product        Product object.
	 * @return bool
	 */
	public function alg_call_for_price_to_remove_atc_button( $is_purchasable, $product ) {
		if ( 0.0 === (float) $product->get_price() ) {
			return false;
		}
		return $is_purchasable;
	}

	/**
	 * Remove the Add to Cart button for all products (if force text enabled).
	 *
	 * @param bool   $is_purchasable Current purchasable status.
	 * @param object $_product       Product object.
	 * @return bool
	 */
	public function alg_cfp_remove_atc_button_for_priced_products( $is_purchasable, $_product ) {
		if ( 'product_pack' === $_product->get_type() ) {
			return $is_purchasable;
		}
		if ( Compatibility::get_setting( 'general', array( 'force', 'for_all_products_text' ), false )
			&& false === Compatibility::get_setting( 'general', 'per_product_enabled', false ) ) {
			return false;
		}
		$product_id = $_product->get_id();
		$meta       = Compatibility::get_product_meta( $product_id );

		if ( 'yes' === ( $meta['enabled'] ?? 'no' ) ) {
			$show_atc = apply_filters( 'alg_wc_cfp_show_atc_button', false );
			if ( $show_atc ) {
				$author = get_user_by( 'id', (int) get_post_field( 'post_author', $product_id ) );
				if ( $author && in_array( 'seller', (array) $author->roles, true ) ) {
					return $is_purchasable;
				}
			}
			return false;
		}

		// The Call for Price label replaces the price, so the product must not be purchasable either.
		if ( $this->is_price_set_label_applied( $_product ) ) {
			return false;
		}
		return $is_purchasable;
	}

	/**
	 * Add stock status to short description for empty price products.
	 *
	 * @param string $short_desc Short description.
	 * @return string
	 */
	public function alg_cfp_empty_price_products_stock_management( $short_desc ) {
		if ( is_product() ) {
			global $post;
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				return $short_desc;
			}
			$price = $product->get_price();
			if ( ( '' === $price || ( 0.0 === (float) $price && $this->alg_wc_cfp_setting_for_zero_priced_product() ) )
				&& $this->alg_wc_cfp_stock_setting_for_empty_price_product() ) {
				$short_desc .= wc_get_stock_html( $product );
			}
		}
		return $short_desc;
	}

	/**
	 * Add hooks for empty price and stock management.
	 *
	 * @return void
	 */
	public function add_hooks() {
		add_filter( 'woocommerce_empty_price_html', array( $this, 'on_empty_price' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_variable_empty_price_html', array( $this, 'on_empty_price' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_grouped_empty_price_html', array( $this, 'on_empty_price' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_variation_empty_price_html', array( $this, 'on_empty_price' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_short_description', array( $this, 'alg_cfp_empty_price_products_stock_management' ) );
	}
}