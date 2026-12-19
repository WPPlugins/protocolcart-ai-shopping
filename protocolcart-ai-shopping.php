<?php
/**
 * Plugin Name: ProtocolCart AI Shopping
 * Plugin URI: https://protocolcart.com/woocommerce
 * Description: Track AI assistant shopping visits missed by Google Analytics and publish UCP and ACP discovery feeds for WooCommerce.
 * Version: 1.6.2
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * Author: ProtocolCart
 * Author URI: https://protocolcart.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: protocolcart-ai-shopping
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PCART_DIR_VERSION', '1.6.2' );
define( 'PCART_DIR_CLOUD_ORIGIN', 'https://protocolcart.com' );

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Retrieve plugin settings with safe defaults.
 *
 * @return array<string, mixed>
 */
function pcart_dir_get_settings() {
	$defaults = array(
		'return_days'    => 30,
		'free_ship_over' => 75,
		'cloud_enabled'  => 'no',
		'store_id'       => '',
		'api_key'        => '',
	);
	$saved    = get_option( 'pcart_dir_settings', array() );
	if ( ! is_array( $saved ) ) {
		return $defaults;
	}
	return wp_parse_args( $saved, $defaults );
}

/**
 * Register rewrite rules for /.well-known/ucp and /.well-known/acp.json.
 */
function pcart_dir_register_rewrites() {
	add_rewrite_rule( '^\.well-known/ucp/?$', 'index.php?pcart_dir_manifest=ucp', 'top' );
	add_rewrite_rule( '^\.well-known/acp\.json/?$', 'index.php?pcart_dir_manifest=acp', 'top' );
}
add_action( 'init', 'pcart_dir_register_rewrites' );

add_filter(
	'query_vars',
	function ( $vars ) {
		$vars[] = 'pcart_dir_manifest';
		return $vars;
	}
);

add_filter(
	'redirect_canonical',
	function ( $redirect_url ) {
		if ( get_query_var( 'pcart_dir_manifest' ) ) {
			return false;
		}
		return $redirect_url;
	}
);

/**
 * Identify known AI shopping user agents.
 *
 * @param string $ua Raw User-Agent header.
 * @return string Empty string if not an AI assistant.
 */
function pcart_dir_detect_assistant( $ua ) {
	$lower = strtolower( $ua );
	if ( false !== strpos( $lower, 'chatgpt' ) || false !== strpos( $lower, 'oai-searchbot' ) || false !== strpos( $lower, 'openai' ) ) {
		return 'ChatGPT / OpenAI';
	}
	if ( false !== strpos( $lower, 'google-extended' ) || false !== strpos( $lower, 'gemini' ) || false !== strpos( $lower, 'ucp' ) ) {
		return 'Google AI / Gemini';
	}
	if ( false !== strpos( $lower, 'claude' ) || false !== strpos( $lower, 'anthropic' ) ) {
		return 'Claude';
	}
	if ( false !== strpos( $lower, 'perplexity' ) ) {
		return 'Perplexity';
	}
	if ( false !== strpos( $lower, 'copilot' ) ) {
		return 'Microsoft Copilot';
	}
	return '';
}

/**
 * Record an AI assistant visit locally inside WordPress (zero external account required).
 *
 * @param string $assistant Detected assistant label.
 * @param string $stage     Funnel stage.
 * @param string $path      Requested URI path.
 * @param string $sku       Optional product SKU.
 */
function pcart_dir_record_local_visit( $assistant, $stage, $path, $sku = '' ) {
	$counts = get_option( 'pcart_dir_bot_counts', array() );
	if ( ! is_array( $counts ) ) {
		$counts = array();
	}
	$counts[ $assistant ] = isset( $counts[ $assistant ] ) ? intval( $counts[ $assistant ] ) + 1 : 1;
	update_option( 'pcart_dir_bot_counts', $counts, false );

	$recent = get_option( 'pcart_dir_recent_visits', array() );
	if ( ! is_array( $recent ) ) {
		$recent = array();
	}
	array_unshift(
		$recent,
		array(
			'time'      => current_time( 'mysql' ),
			'assistant' => sanitize_text_field( $assistant ),
			'stage'     => sanitize_text_field( $stage ),
			'path'      => sanitize_text_field( $path ),
			'sku'       => sanitize_text_field( $sku ),
		)
	);
	$recent = array_slice( $recent, 0, 50 );
	update_option( 'pcart_dir_recent_visits', $recent, false );
}

/**
 * Build a 100% local UCP 2026-08-25 discovery manifest directly from WooCommerce settings.
 *
 * @return array<string, mixed>
 */
function pcart_dir_build_local_ucp() {
	$settings = pcart_dir_get_settings();
	$host     = wp_parse_url( home_url(), PHP_URL_HOST );
	$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
	$rest_url = rest_url( 'protocolcart-local/v1' );

	return array(
		'ucp' => array(
			'version'          => '2026-08-25',
			'merchant'         => array(
				'id'                            => sanitize_key( $host ? $host : 'woocommerce-store' ),
				'name'                          => get_bloginfo( 'name' ),
				'domain'                        => $host ? $host : '',
				'currency'                      => $currency,
				'return_window_days'            => intval( $settings['return_days'] ),
				'free_shipping_threshold_cents' => intval( $settings['free_ship_over'] ) * 100,
			),
			'services'         => array(
				'dev.ucp.shopping' => array(
					array(
						'version'           => '2026-08-25',
						'spec'              => 'https://ucp.dev/2026-08-25/specification/overview',
						'transport'         => 'rest',
						'schema'            => 'https://ucp.dev/2026-08-25/services/shopping/rest.openapi.json',
						'endpoint'          => $rest_url,
						'catalog_endpoint'  => $rest_url . '/products',
						'checkout_endpoint' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' ),
					),
				),
			),
			'capabilities'     => array(
				'dev.ucp.shopping.checkout' => array(
					array(
						'version' => '2026-08-25',
						'spec'    => 'https://ucp.dev/2026-08-25/specification/checkout',
						'schema'  => 'https://ucp.dev/2026-08-25/schemas/shopping/checkout.json',
					),
				),
			),
			'payment_handlers' => new stdClass(),
		),
	);
}

/**
 * Verify that a WooCommerce product is publicly accessible and not password-protected or hidden.
 *
 * @param mixed $prod        Candidate WC_Product instance.
 * @param bool  $for_catalog When true, enforce full catalog visibility and out-of-stock hiding rules.
 * @return bool True only when published, visible, and not password-protected.
 */
function pcart_dir_is_product_public( $prod, $for_catalog = true ) {
	if ( ! $prod || ! is_a( $prod, 'WC_Product' ) ) {
		return false;
	}
	$pid = $prod->get_id();
	if ( 'publish' !== $prod->get_status() || 'publish' !== get_post_status( $pid ) ) {
		return false;
	}
	if ( method_exists( $prod, 'is_viewable' ) && ! $prod->is_viewable() ) {
		return false;
	}
	if ( 'hidden' === $prod->get_catalog_visibility() ) {
		return false;
	}
	if ( $for_catalog ) {
		if ( ! in_array( $prod->get_catalog_visibility(), array( 'visible', 'catalog' ), true ) ) {
			return false;
		}
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $prod->is_in_stock() ) {
			return false;
		}
		if ( method_exists( $prod, 'is_visible' ) && ! $prod->is_visible() ) {
			return false;
		}
	}
	if ( method_exists( $prod, 'get_post_password' ) && '' !== (string) $prod->get_post_password() ) {
		return false;
	}
	if ( '' !== (string) get_post_field( 'post_password', $pid ) || post_password_required( $pid ) ) {
		return false;
	}
	return true;
}

/**
 * Resolve the product stock quantity only when WooCommerce is configured to display
 * inventory quantities publicly on the storefront.
 *
 * Mirrors WooCommerce core (`wc_format_stock_for_display` and Store API `ProductSchema`):
 * - Returns null when global or product-level stock management is disabled.
 * - Returns null when the product is out of stock or on backorder.
 * - Returns null when `woocommerce_stock_format` is `no_amount` ("Never show quantity remaining in stock").
 * - Returns the quantity when `woocommerce_stock_format` is `low_amount` ONLY if remaining stock is at or below the low-stock threshold.
 * - Returns the quantity when `woocommerce_stock_format` is `""` ("Always show quantity remaining in stock").
 *
 * @param WC_Product $prod Verified public WooCommerce product.
 * @return int|null Publicly displayable stock count, or null when hidden.
 */
function pcart_dir_get_public_stock_quantity( $prod ) {
	if ( ! $prod || ! is_a( $prod, 'WC_Product' ) ) {
		return null;
	}
	if ( 'yes' !== get_option( 'woocommerce_manage_stock', 'yes' ) || ! $prod->managing_stock() ) {
		return null;
	}
	if ( ! $prod->is_in_stock() || ( method_exists( $prod, 'is_on_backorder' ) && $prod->is_on_backorder( 1 ) ) ) {
		return null;
	}
	$raw_qty = $prod->get_stock_quantity();
	if ( null === $raw_qty ) {
		return null;
	}
	$stock_qty = intval( $raw_qty );
	if ( $stock_qty <= 0 ) {
		return null;
	}

	$stock_format = (string) get_option( 'woocommerce_stock_format', '' );
	if ( 'no_amount' === $stock_format ) {
		return null;
	}
	if ( 'low_amount' === $stock_format ) {
		$low_threshold = function_exists( 'wc_get_low_stock_amount' )
			? intval( wc_get_low_stock_amount( $prod ) )
			: intval( get_option( 'woocommerce_notify_low_stock_amount', 2 ) );
		return ( $stock_qty <= $low_threshold ) ? $stock_qty : null;
	}
	if ( '' === $stock_format ) {
		return $stock_qty;
	}

	return null;
}

/**
 * Build a local ACP product catalog feed from published, non-protected WooCommerce items.
 *
 * @param int $limit Max items for local feed response.
 * @return array<string, mixed>
 */
function pcart_dir_build_local_acp( $limit = 50 ) {
	$settings = pcart_dir_get_settings();
	$host     = wp_parse_url( home_url(), PHP_URL_HOST );
	$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
	$items    = array();
	$max_rows = max( 1, min( 100, intval( $limit ) ) );

	if ( function_exists( 'wc_get_product' ) ) {
		$post_ids = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'has_password'     => false,
				'posts_per_page'   => min( 200, $max_rows * 2 ),
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		foreach ( $post_ids as $raw_pid ) {
			if ( count( $items ) >= $max_rows ) {
				break;
			}
			$prod = wc_get_product( $raw_pid );
			if ( ! pcart_dir_is_product_public( $prod, true ) ) {
				continue;
			}
			$pid          = $prod->get_id();
			$sku          = $prod->get_sku() ? $prod->get_sku() : 'WC-' . $pid;
			$cents        = intval( round( floatval( $prod->get_price() ) * 100 ) );
			$img_id       = $prod->get_image_id();
			$img_url      = $img_id ? wp_get_attachment_image_url( $img_id, 'large' ) : '';
			$raw_desc     = $prod->get_short_description() ? $prod->get_short_description() : $prod->get_description();
			$public_qty   = pcart_dir_get_public_stock_quantity( $prod );
			$on_backorder = method_exists( $prod, 'is_on_backorder' ) && $prod->is_on_backorder( 1 );
			$availability = ! $prod->is_in_stock() ? 'out_of_stock' : ( $on_backorder ? 'backorder' : 'in_stock' );
			$permalink    = get_permalink( $pid );
			$can_checkout = $prod->is_in_stock() && ( ! method_exists( $prod, 'is_purchasable' ) || $prod->is_purchasable() );

			$item = array(
				'item_id'       => $sku,
				'wc_product_id' => strval( $pid ),
				'title'         => $prod->get_name(),
				'description'   => wp_strip_all_tags( strip_shortcodes( (string) $raw_desc ) ),
				'price_cents'   => $cents,
				'currency'      => $currency,
				'availability'  => $availability,
				'url'           => $permalink,
				'checkout_url'  => $can_checkout
					? ( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' ) ) . '?add-to-cart=' . $pid
					: $permalink,
				'image_url'     => $img_url ? $img_url : '',
			);

			if ( null !== $public_qty ) {
				$item['inventory_quantity'] = $public_qty;
			}

			$items[] = $item;
		}
	}

	return array(
		'acp_version'                => '2026-04-17',
		'merchant'                   => array(
			'name'                          => get_bloginfo( 'name' ),
			'domain'                        => $host ? $host : '',
			'return_window_days'            => intval( $settings['return_days'] ),
			'free_shipping_threshold_cents' => intval( $settings['free_ship_over'] ) * 100,
			'checkout_modes'                => array( 'staged_native_checkout_handoff' ),
		),
		'checkout_sessions_endpoint' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' ),
		'products'                   => $items,
	);
}

/**
 * Register intentionally public, read-only local REST catalog route for UCP product discovery.
 * Only publicly visible products and storefront-permitted inventory fields are returned.
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'protocolcart-local/v1',
			'/products',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$feed = pcart_dir_build_local_acp( 50 );
					return new WP_REST_Response(
						array(
							'ucp_version' => '2026-08-25',
							'store'       => get_bloginfo( 'name' ),
							'count'       => count( $feed['products'] ),
							'items'       => $feed['products'],
						),
						200
					);
				},
			)
		);
	}
);

/**
 * Serve discovery manifests and log AI shopping crawler visits.
 * External cloud requests only occur when the store owner explicitly opts in under settings.
 */
add_action(
	'template_redirect',
	function () {
		$settings = pcart_dir_get_settings();
		$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$req_uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$manifest = get_query_var( 'pcart_dir_manifest' );

		if ( 'ucp' === $manifest || 'acp' === $manifest ) {
			$assistant = pcart_dir_detect_assistant( $ua );
			if ( $assistant ) {
				pcart_dir_record_local_visit( $assistant, 'discovery', $req_uri );
			}

			if ( 'yes' === $settings['cloud_enabled'] && ! empty( $settings['store_id'] ) ) {
				$cache_key = 'pcart_dir_cache_' . $manifest;
				$cached    = get_transient( $cache_key );
				if ( is_string( $cached ) && ! empty( $cached ) ) {
					$cached_json = json_decode( $cached, true );
					if ( is_array( $cached_json ) ) {
						wp_send_json( $cached_json, 200 );
					}
				}

				$cloud_url = ( 'ucp' === $manifest )
					? PCART_DIR_CLOUD_ORIGIN . '/api/bridge/' . rawurlencode( $settings['store_id'] ) . '/.well-known/ucp'
					: PCART_DIR_CLOUD_ORIGIN . '/api/bridge/' . rawurlencode( $settings['store_id'] ) . '/acp/feed';

				$res = wp_remote_get(
					$cloud_url,
					array(
						'timeout' => 4,
						'headers' => array( 'User-Agent' => $ua ? $ua : 'ProtocolCart-WP/' . PCART_DIR_VERSION ),
					)
				);
				if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
					$body    = wp_remote_retrieve_body( $res );
					$decoded = json_decode( $body, true );
					if ( ! empty( $body ) && is_array( $decoded ) ) {
						set_transient( $cache_key, $body, 5 * MINUTE_IN_SECONDS );
						wp_send_json( $decoded, 200 );
					}
				}
			}

			$payload = ( 'ucp' === $manifest ) ? pcart_dir_build_local_ucp() : pcart_dir_build_local_acp( 50 );
			wp_send_json( $payload, 200 );
		}

		$assistant = pcart_dir_detect_assistant( $ua );
		if ( $assistant ) {
			$sku   = '';
			$stage = 'discovery';
			if ( function_exists( 'is_product' ) && is_product() ) {
				$stage   = 'product_query';
				$prod_id = get_queried_object_id();
				$wc_prod = function_exists( 'wc_get_product' ) ? wc_get_product( $prod_id ) : false;
				if ( pcart_dir_is_product_public( $wc_prod, false ) ) {
					$sku = $wc_prod->get_sku() ? $wc_prod->get_sku() : 'WC-' . $wc_prod->get_id();
				}
			}
			pcart_dir_record_local_visit( $assistant, $stage, $req_uri, $sku );

			if ( 'yes' === $settings['cloud_enabled'] && ! empty( $settings['api_key'] ) ) {
				wp_remote_post(
					PCART_DIR_CLOUD_ORIGIN . '/api/v1/events',
					array(
						'timeout'  => 1,
						'blocking' => false,
						'headers'  => array(
							'Content-Type'       => 'application/json',
							'x-protocolcart-key' => $settings['api_key'],
						),
						'body'     => wp_json_encode(
							array(
								'stage'     => $stage,
								'sku'       => $sku ? $sku : null,
								'userAgent' => $ua,
								'metadata'  => array( 'path' => $req_uri ),
							)
						),
					)
				);
			}
		}
	},
	1
);

/**
 * Ensure robots.txt explicitly allows verified AI shopping assistants.
 */
add_filter(
	'robots_txt',
	function ( $output ) {
		$block = "\n# ProtocolCart: Allow AI Shopping Assistants\n";
		$bots  = array( 'OAI-SearchBot', 'ChatGPT-User', 'Google-Extended', 'ClaudeBot', 'PerplexityBot' );
		foreach ( $bots as $bot ) {
			$block .= 'User-agent: ' . $bot . "\nAllow: /\n";
		}
		return $output . $block;
	},
	99
);

/**
 * Inject ACP discovery link and Schema.org MerchantReturnPolicy + OfferShippingDetails JSON-LD.
 */
add_action(
	'wp_head',
	function () {
		$settings = pcart_dir_get_settings();
		$acp_href = home_url( '/.well-known/acp.json' );
		echo '<link rel="acp-feed" href="' . esc_url( $acp_href ) . '" />' . "\n";

		$target_product = null;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$prod_id = get_queried_object_id();
			$wc_prod = function_exists( 'wc_get_product' ) ? wc_get_product( $prod_id ) : false;
			if ( pcart_dir_is_product_public( $wc_prod, false ) ) {
				$target_product = $wc_prod;
			}
		} elseif ( function_exists( 'wc_get_product' ) && ( is_front_page() || is_home() || ( function_exists( 'is_shop' ) && is_shop() ) ) ) {
			$featured_ids = get_posts(
				array(
					'post_type'        => 'product',
					'post_status'      => 'publish',
					'has_password'     => false,
					'posts_per_page'   => 5,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'fields'           => 'ids',
					'suppress_filters' => false,
				)
			);
			foreach ( $featured_ids as $fpid ) {
				$candidate = wc_get_product( $fpid );
				if ( pcart_dir_is_product_public( $candidate, true ) ) {
					$target_product = $candidate;
					break;
				}
			}
		}

		if ( pcart_dir_is_product_public( $target_product, false ) ) {
			$schema = array(
				'@context' => 'https://schema.org',
				'@type'    => 'Product',
				'name'     => $target_product->get_name(),
				'sku'      => $target_product->get_sku() ? $target_product->get_sku() : 'WC-' . $target_product->get_id(),
				'offers'   => array(
					'@type'                   => 'Offer',
					'price'                   => $target_product->get_price(),
					'priceCurrency'           => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
					'availability'            => $target_product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
					'shippingDetails'         => array(
						'@type'        => 'OfferShippingDetails',
						'deliveryTime' => array(
							'@type'        => 'ShippingDeliveryTime',
							'businessDays' => '2-4',
						),
					),
					'hasMerchantReturnPolicy' => array(
						'@type'                => 'MerchantReturnPolicy',
						'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
						'merchantReturnDays'   => intval( $settings['return_days'] ),
						'returnFees'           => 'https://schema.org/FreeReturn',
					),
				),
			);
			echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
		}
	}
);

/**
 * Add WP-Admin Dashboard summary widget for AI Shopper Visits.
 */
add_action(
	'wp_dashboard_setup',
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'pcart_dir_dashboard_widget',
			esc_html__( 'ProtocolCart: AI Shopper Visits', 'protocolcart-ai-shopping' ),
			function () {
				$counts = get_option( 'pcart_dir_bot_counts', array() );
				$total  = is_array( $counts ) ? array_sum( array_map( 'intval', $counts ) ) : 0;
				echo '<p><strong>' . esc_html( number_format_i18n( $total ) ) . '</strong> ' . esc_html__( 'server-side AI assistant visits recorded (invisible in Google Analytics 4).', 'protocolcart-ai-shopping' ) . '</p>';
				if ( ! empty( $counts ) && is_array( $counts ) ) {
					echo '<ul>';
					foreach ( $counts as $bot => $cnt ) {
						echo '<li>' . esc_html( $bot ) . ': <strong>' . esc_html( number_format_i18n( intval( $cnt ) ) ) . '</strong></li>';
					}
					echo '</ul>';
				}
				echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=protocolcart-ai-shopping' ) ) . '">' . esc_html__( 'View AI Shopping Report & Settings', 'protocolcart-ai-shopping' ) . '</a></p>';
			}
		);
	}
);

/**
 * Render admin page under WooCommerce -> ProtocolCart AI.
 */
add_action(
	'admin_menu',
	function () {
		add_submenu_page(
			'woocommerce',
			esc_html__( 'ProtocolCart AI Shopping', 'protocolcart-ai-shopping' ),
			esc_html__( 'ProtocolCart AI', 'protocolcart-ai-shopping' ),
			'manage_woocommerce',
			'protocolcart-ai-shopping',
			'pcart_dir_render_admin_page'
		);
	}
);

/**
 * Admin settings and local AI visit log screen.
 */
function pcart_dir_render_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'protocolcart-ai-shopping' ) );
	}

	$notice = '';
	if ( isset( $_POST['pcart_dir_save_settings'] ) ) {
		check_admin_referer( 'pcart_dir_settings_nonce' );
		$updated = array(
			'return_days'    => isset( $_POST['return_days'] ) ? max( 0, intval( wp_unslash( $_POST['return_days'] ) ) ) : 30,
			'free_ship_over' => isset( $_POST['free_ship_over'] ) ? max( 0, intval( wp_unslash( $_POST['free_ship_over'] ) ) ) : 75,
			'cloud_enabled'  => ( isset( $_POST['cloud_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['cloud_enabled'] ) ) ) ? 'yes' : 'no',
			'store_id'       => isset( $_POST['store_id'] ) ? sanitize_text_field( wp_unslash( $_POST['store_id'] ) ) : '',
			'api_key'        => isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '',
		);
		update_option( 'pcart_dir_settings', $updated, false );
		delete_transient( 'pcart_dir_cache_ucp' );
		delete_transient( 'pcart_dir_cache_acp' );
		$notice = __( 'Settings saved and discovery endpoints updated.', 'protocolcart-ai-shopping' );
	}

	$settings = pcart_dir_get_settings();
	$counts   = get_option( 'pcart_dir_bot_counts', array() );
	$recent   = get_option( 'pcart_dir_recent_visits', array() );
	$host     = wp_parse_url( home_url(), PHP_URL_HOST );

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'ProtocolCart: AI Shopping Analytics & Discovery (v1.6.2)', 'protocolcart-ai-shopping' ) . '</h1>';
	if ( ! empty( $notice ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}

	echo '<p>' . esc_html__( 'Your store is actively publishing local Google UCP (2026-08-25) and ChatGPT ACP discovery feeds and logging server-side AI shopping visits with zero account required.', 'protocolcart-ai-shopping' ) . '</p>';
	echo '<p><strong>' . esc_html__( 'Active Local Endpoints:', 'protocolcart-ai-shopping' ) . '</strong> ';
	echo '<code>' . esc_html( home_url( '/.well-known/ucp' ) ) . '</code> &middot; ';
	echo '<code>' . esc_html( home_url( '/.well-known/acp.json' ) ) . '</code></p>';

	echo '<h2>' . esc_html__( 'Recorded AI Assistant Visits (Local Log)', 'protocolcart-ai-shopping' ) . '</h2>';
	if ( empty( $recent ) || ! is_array( $recent ) ) {
		echo '<p>' . esc_html__( 'Waiting for the next ChatGPT, Google Gemini, Claude, or Perplexity crawl. Visits appear here automatically.', 'protocolcart-ai-shopping' ) . '</p>';
	} else {
		if ( is_array( $counts ) && ! empty( $counts ) ) {
			echo '<p>';
			foreach ( $counts as $bot => $cnt ) {
				echo '<span style="display:inline-block;margin-right:16px;padding:6px 10px;background:#fff;border:1px solid #cbd5e1;border-radius:6px;"><strong>' . esc_html( $bot ) . ':</strong> ' . esc_html( number_format_i18n( intval( $cnt ) ) ) . '</span>';
			}
			echo '</p>';
		}
		echo '<table class="widefat striped" style="max-width:960px;"><thead><tr>';
		echo '<th>' . esc_html__( 'Time', 'protocolcart-ai-shopping' ) . '</th>';
		echo '<th>' . esc_html__( 'AI Assistant', 'protocolcart-ai-shopping' ) . '</th>';
		echo '<th>' . esc_html__( 'Stage', 'protocolcart-ai-shopping' ) . '</th>';
		echo '<th>' . esc_html__( 'SKU', 'protocolcart-ai-shopping' ) . '</th>';
		echo '<th>' . esc_html__( 'Path', 'protocolcart-ai-shopping' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $recent, 0, 15 ) as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( isset( $row['time'] ) ? $row['time'] : '' ) . '</td>';
			echo '<td><strong>' . esc_html( isset( $row['assistant'] ) ? $row['assistant'] : '' ) . '</strong></td>';
			echo '<td>' . esc_html( isset( $row['stage'] ) ? $row['stage'] : '' ) . '</td>';
			echo '<td>' . esc_html( ! empty( $row['sku'] ) ? $row['sku'] : '-' ) . '</td>';
			echo '<td><code>' . esc_html( isset( $row['path'] ) ? $row['path'] : '/' ) . '</code></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	echo '<hr style="margin:28px 0;" />';
	echo '<h2>' . esc_html__( 'Store Policy & Optional ProtocolCart Cloud Bridge', 'protocolcart-ai-shopping' ) . '</h2>';
	echo '<p>' . esc_html__( 'Want live pre-filled cart handoff for PayPal, Square, Authorize.net, WooPayments, and Stripe, plus competitor readiness reports? Connect an optional ProtocolCart Cloud account (free Radar tier available, zero external calls until enabled below).', 'protocolcart-ai-shopping' ) . ' ';
	echo '<a href="' . esc_url( 'https://protocolcart.com/dashboard?onboard=' . rawurlencode( $host ? $host : '' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get a free Store ID & API Key', 'protocolcart-ai-shopping' ) . '</a></p>';

	echo '<form method="post">';
	wp_nonce_field( 'pcart_dir_settings_nonce' );
	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="pcart_return_days">' . esc_html__( 'Return Window (Days)', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="return_days" id="pcart_return_days" type="number" min="0" max="365" value="' . esc_attr( strval( $settings['return_days'] ) ) . '" class="small-text" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_free_ship">' . esc_html__( 'Free Shipping Threshold', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="free_ship_over" id="pcart_free_ship" type="number" min="0" value="' . esc_attr( strval( $settings['free_ship_over'] ) ) . '" class="small-text" /></td></tr>';

	echo '<tr><th scope="row">' . esc_html__( 'Optional Cloud Sync', 'protocolcart-ai-shopping' ) . '</th>';
	echo '<td><label><input name="cloud_enabled" type="checkbox" value="yes" ' . checked( 'yes', $settings['cloud_enabled'], false ) . ' /> ' . esc_html__( 'Enable opt-in cloud telemetry and multi-gateway cart bridge with ProtocolCart.com', 'protocolcart-ai-shopping' ) . '</label></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_store_id">' . esc_html__( 'Cloud Store ID', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="store_id" id="pcart_store_id" type="text" value="' . esc_attr( strval( $settings['store_id'] ) ) . '" class="regular-text" placeholder="store_..." /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_api_key">' . esc_html__( 'Cloud Store API Key', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="api_key" id="pcart_api_key" type="password" value="' . esc_attr( strval( $settings['api_key'] ) ) . '" class="regular-text" autocomplete="off" /></td></tr>';

	echo '</tbody></table>';
	submit_button( esc_html__( 'Save Settings', 'protocolcart-ai-shopping' ), 'primary', 'pcart_dir_save_settings' );
	echo '</form></div>';
}

register_activation_hook(
	__FILE__,
	function () {
		pcart_dir_register_rewrites();
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		flush_rewrite_rules();
	}
);
