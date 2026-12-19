<?php
/**
 * Plugin Name: ProtocolCart AI Shopping
 * Plugin URI: https://protocolcart.com/woocommerce
 * Description: Track AI assistant shopping visits & referral revenue, publish UCP and ACP product feeds, fix variation Price-Mismatch & GMC Trust JSON-LD, and shield WooCommerce checkout from card-testing bots.
 * Version: 1.9.0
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

define( 'PCART_DIR_VERSION', '1.9.0' );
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
 * Retrieve plugin settings with safe local-first defaults.
 * All external network features (cloud_enabled, indexnow_enabled) default strictly to 'no'.
 *
 * @return array<string, mixed>
 */
function pcart_dir_get_settings() {
	$defaults = array(
		'return_days'         => 30,
		'free_ship_over'      => 75,
		'handling_days'       => '1-2',
		'transit_days'        => '2-4',
		'legal_name'          => '',
		'business_phone'      => '',
		'support_email'       => '',
		'support_hours'       => 'Mon-Fri 9:00 AM - 5:00 PM',
		'card_shield_enabled' => 'yes',
		'max_attempts_10m'    => 5,
		'max_declines_30m'    => 3,
		'block_training_bots' => 'no',
		'indexnow_enabled'    => 'no',
		'cloud_enabled'       => 'no',
		'store_id'            => '',
		'api_key'             => '',
	);
	$saved    = get_option( 'pcart_dir_settings', array() );
	if ( ! is_array( $saved ) ) {
		return $defaults;
	}
	return wp_parse_args( $saved, $defaults );
}

/**
 * Deterministic per-site IndexNow verification key (used only when indexnow_enabled === 'yes').
 *
 * @return string 32-char lowercase hex key.
 */
function pcart_dir_get_indexnow_key() {
	$stored = get_option( 'pcart_dir_indexnow_key', '' );
	if ( is_string( $stored ) && 32 === strlen( $stored ) && ctype_xdigit( $stored ) ) {
		return strtolower( $stored );
	}
	$generated = md5( home_url( '/' ) . '|pcart_dir_indexnow_v19' );
	update_option( 'pcart_dir_indexnow_key', $generated, false );
	return $generated;
}

/**
 * Resolve private SKU Cost of Goods Sold (never exposed on public endpoints).
 * Supports _pcart_dir_cogs, WooCommerce 9.x _cogs_total_value, SkyVerge _wc_cog_cost, and WPFactory _alg_wc_cog_cost.
 *
 * @param int $product_id Product or variation ID.
 * @return float|null Unit COGS in store currency or null if unset.
 */
function pcart_dir_resolve_product_cogs( $product_id ) {
	$keys = array( '_pcart_dir_cogs', '_protocolcart_cogs', '_cogs_total_value', '_wc_cog_cost', '_alg_wc_cog_cost' );
	foreach ( $keys as $ckey ) {
		$raw = get_post_meta( intval( $product_id ), $ckey, true );
		if ( '' !== $raw && null !== $raw && is_numeric( $raw ) && floatval( $raw ) >= 0 ) {
			return round( floatval( $raw ), 2 );
		}
	}
	return null;
}

add_action(
	'woocommerce_product_options_pricing',
	function () {
		if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
			return;
		}
		wp_nonce_field( 'pcart_dir_save_cogs', 'pcart_dir_cogs_nonce' );
		woocommerce_wp_text_input(
			array(
				'id'          => '_pcart_dir_cogs',
				'label'       => esc_html__( 'Cost of Goods (COGS - ProtocolCart POAS)', 'protocolcart-ai-shopping' ),
				'desc_tip'    => true,
				'description' => esc_html__( 'Private unit cost used by ProtocolCart to calculate net order profit in WP-Admin (never shown publicly).', 'protocolcart-ai-shopping' ),
				'data_type'   => 'price',
			)
		);
	}
);

add_action(
	'woocommerce_admin_process_product_object',
	function ( $product ) {
		if ( ! isset( $_POST['pcart_dir_cogs_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['pcart_dir_cogs_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'pcart_dir_save_cogs' ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		if ( isset( $_POST['_pcart_dir_cogs'] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_POST['_pcart_dir_cogs'] ) );
			if ( '' === $raw ) {
				$product->delete_meta_data( '_pcart_dir_cogs' );
			} elseif ( is_numeric( $raw ) && floatval( $raw ) >= 0 ) {
				$formatted = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $raw ) : strval( round( floatval( $raw ), 2 ) );
				$product->update_meta_data( '_pcart_dir_cogs', $formatted );
			}
		}
	}
);

/**
 * Resolve client IP safely for local transient velocity limiting.
 *
 * @return string Sanitized IP address.
 */
function pcart_dir_client_ip() {
	if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
	}
	return '0.0.0.0';
}

/**
 * Record a blocked card-testing checkout attempt locally (and optionally to Cloud if opted in).
 *
 * @param string $vector Attack vector code.
 * @param string $ip     Client IP (hashed immediately, never stored raw).
 */
function pcart_dir_record_card_shield_block( $vector, $ip ) {
	$stats = get_option( 'pcart_dir_card_shield_stats', array() );
	if ( ! is_array( $stats ) ) {
		$stats = array();
	}
	$stats['total_blocked']    = isset( $stats['total_blocked'] ) ? intval( $stats['total_blocked'] ) + 1 : 1;
	$stats['fees_saved_cents'] = isset( $stats['fees_saved_cents'] ) ? intval( $stats['fees_saved_cents'] ) + 25 : 25;
	$stats['last_vector']      = sanitize_key( $vector );
	$stats['last_blocked_at']  = current_time( 'mysql' );
	update_option( 'pcart_dir_card_shield_stats', $stats, false );

	$settings = pcart_dir_get_settings();
	if ( 'yes' === $settings['cloud_enabled'] && ! empty( $settings['store_id'] ) && ! empty( $settings['api_key'] ) ) {
		$ip_hash = substr( hash( 'sha256', $settings['store_id'] . ':' . strval( $ip ) ), 0, 16 );
		wp_remote_post(
			PCART_DIR_CLOUD_ORIGIN . '/api/stores/' . rawurlencode( $settings['store_id'] ) . '/card-shield',
			array(
				'timeout'  => 1,
				'blocking' => false,
				'headers'  => array(
					'Content-Type'       => 'application/json',
					'x-protocolcart-key' => $settings['api_key'],
				),
				'body'     => wp_json_encode(
					array(
						'action'                  => 'telemetry',
						'attackVector'            => sanitize_key( $vector ),
						'blockedCount'            => 1,
						'ipHash'                  => $ip_hash,
						'estimatedFeesSavedCents' => 25,
					)
				),
			)
		);
	}
}

/**
 * WooCommerce Headless Store API (/wp-json/wc/store/v1/checkout) & Classic Checkout Card-Testing Shield.
 */
add_filter(
	'rest_post_dispatch',
	function ( $result, $server, $request ) {
		$settings = pcart_dir_get_settings();
		if ( 'yes' !== $settings['card_shield_enabled'] ) {
			return $result;
		}
		$route = ( is_object( $request ) && method_exists( $request, 'get_route' ) ) ? strval( $request->get_route() ) : '';
		if ( 0 === strpos( $route, '/wc/store/' ) && is_object( $result ) && method_exists( $result, 'header' ) ) {
			$result->header( 'X-ProtocolCart-Card-Shield', 'active; v=' . PCART_DIR_VERSION . '; max-10m=' . intval( $settings['max_attempts_10m'] ) );
		}
		return $result;
	},
	10,
	3
);

add_filter(
	'rest_pre_dispatch',
	function ( $result, $server, $request ) {
		$settings = pcart_dir_get_settings();
		if ( 'yes' !== $settings['card_shield_enabled'] ) {
			return $result;
		}
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}
		$route  = strval( $request->get_route() );
		$method = strtoupper( strval( $request->get_method() ) );
		if ( 'POST' !== $method || ( 0 !== strpos( $route, '/wc/store/v1/checkout' ) && 0 !== strpos( $route, '/wc/store/checkout' ) ) ) {
			return $result;
		}

		$ip     = pcart_dir_client_ip();
		$ip_key = substr( md5( $ip ), 0, 16 );
		$ua     = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		// 1. Block blank or raw script User-Agents hitting headless Store API checkout.
		if ( '' === $ua || preg_match( '/^(python-requests|python-urllib|curl\/|Go-http-client|axios\/|node-fetch|libwww-perl|Scrapy)/i', $ua ) ) {
			pcart_dir_record_card_shield_block( 'store_api_headless_ua', $ip );
			return new WP_Error(
				'pcart_dir_card_shield_ua',
				esc_html__( 'Automated headless checkout requests are blocked.', 'protocolcart-ai-shopping' ),
				array( 'status' => 429 )
			);
		}

		// 2. Require a Store API Nonce, Cart-Token, or active WooCommerce cart cookie.
		$nonce         = $request->get_header( 'nonce' ) ? $request->get_header( 'nonce' ) : $request->get_header( 'x-wc-store-api-nonce' );
		$cart_tok      = $request->get_header( 'cart-token' );
		$has_wc_cookie = false;
		if ( is_array( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $ck ) {
				$ck_str = sanitize_text_field( strval( $ck ) );
				if ( 0 === strpos( $ck_str, 'wp_woocommerce_session_' ) || 'woocommerce_items_in_cart' === $ck_str ) {
					$has_wc_cookie = true;
					break;
				}
			}
		}
		if ( empty( $nonce ) && empty( $cart_tok ) && ! $has_wc_cookie ) {
			pcart_dir_record_card_shield_block( 'store_api_missing_nonce', $ip );
			return new WP_Error(
				'pcart_dir_card_shield_nonce',
				esc_html__( 'Valid checkout session nonce required.', 'protocolcart-ai-shopping' ),
				array( 'status' => 403 )
			);
		}

		// 3. Enforce 30-min declined-card lockout and 10-min per-IP attempt burst cap.
		$max_declines = max( 1, intval( $settings['max_declines_30m'] ) );
		$max_attempts = max( 2, intval( $settings['max_attempts_10m'] ) );

		$declines = intval( get_transient( 'pcart_dir_dec_' . $ip_key ) );
		if ( $declines >= $max_declines ) {
			pcart_dir_record_card_shield_block( 'decline_velocity_lockout', $ip );
			return new WP_Error(
				'pcart_dir_card_shield_declines',
				esc_html__( 'Too many declined payment attempts. Please wait 30 minutes.', 'protocolcart-ai-shopping' ),
				array( 'status' => 429 )
			);
		}

		$attempts = intval( get_transient( 'pcart_dir_att_' . $ip_key ) ) + 1;
		set_transient( 'pcart_dir_att_' . $ip_key, $attempts, 10 * MINUTE_IN_SECONDS );
		if ( $attempts > $max_attempts ) {
			pcart_dir_record_card_shield_block( 'ip_velocity_burst', $ip );
			return new WP_Error(
				'pcart_dir_card_shield_rate',
				esc_html__( 'Too many checkout attempts from this connection. Please wait a few minutes.', 'protocolcart-ai-shopping' ),
				array( 'status' => 429 )
			);
		}

		// 4. Multi-email BIN enumeration guard (>3 distinct billing emails from 1 IP in 15m).
		$params  = $request->get_json_params();
		$b_email = ( is_array( $params ) && isset( $params['billing_address']['email'] ) )
			? sanitize_email( strval( $params['billing_address']['email'] ) )
			: '';
		if ( '' !== $b_email ) {
			$email_hash  = substr( hash( 'sha256', strtolower( $b_email ) ), 0, 16 );
			$seen_emails = get_transient( 'pcart_dir_em_' . $ip_key );
			if ( ! is_array( $seen_emails ) ) {
				$seen_emails = array();
			}
			$seen_emails[ $email_hash ] = 1;
			set_transient( 'pcart_dir_em_' . $ip_key, $seen_emails, 15 * MINUTE_IN_SECONDS );
			if ( count( $seen_emails ) > 3 ) {
				pcart_dir_record_card_shield_block( 'multi_email_bin_enum', $ip );
				return new WP_Error(
					'pcart_dir_card_shield_enum',
					esc_html__( 'Suspicious multi-account payment velocity blocked.', 'protocolcart-ai-shopping' ),
					array( 'status' => 429 )
				);
			}
		}

		return $result;
	},
	5,
	3
);

add_action(
	'woocommerce_after_checkout_validation',
	function ( $data, $errors ) {
		$settings = pcart_dir_get_settings();
		if ( 'yes' !== $settings['card_shield_enabled'] ) {
			return;
		}
		$ip           = pcart_dir_client_ip();
		$ip_key       = substr( md5( $ip ), 0, 16 );
		$max_declines = max( 1, intval( $settings['max_declines_30m'] ) );
		$declines     = intval( get_transient( 'pcart_dir_dec_' . $ip_key ) );
		if ( $declines >= $max_declines && is_object( $errors ) && method_exists( $errors, 'add' ) ) {
			pcart_dir_record_card_shield_block( 'decline_velocity_lockout', $ip );
			$errors->add(
				'pcart_dir_card_shield',
				esc_html__( 'Too many recent declined payment attempts from this connection. Please wait 30 minutes.', 'protocolcart-ai-shopping' )
			);
		}
	},
	5,
	2
);

add_action(
	'woocommerce_order_status_failed',
	function ( $order_id ) {
		$settings = pcart_dir_get_settings();
		if ( 'yes' !== $settings['card_shield_enabled'] ) {
			return;
		}
		$ip = pcart_dir_client_ip();
		if ( '0.0.0.0' === $ip && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$ip = strval( $order->get_customer_ip_address() ? $order->get_customer_ip_address() : '0.0.0.0' );
			}
		}
		$ip_key   = substr( md5( $ip ), 0, 16 );
		$declines = intval( get_transient( 'pcart_dir_dec_' . $ip_key ) ) + 1;
		set_transient( 'pcart_dir_dec_' . $ip_key, $declines, 30 * MINUTE_IN_SECONDS );
	},
	10,
	1
);

/**
 * Detect AI assistant click-through referral sources (?utm_source=chatgpt.com, perplexity.ai, gemini, claude, copilot).
 *
 * @param string $utm_source UTM source value.
 * @param string $referer    HTTP Referer value.
 * @return array<string, string>|null Matched assistant & source or null.
 */
function pcart_dir_detect_ai_referral_source( $utm_source = '', $referer = '' ) {
	$candidates = strtolower( trim( strval( $utm_source ) . ' ' . strval( $referer ) ) );
	if ( '' === $candidates ) {
		return null;
	}
	if ( false !== strpos( $candidates, 'chatgpt.com' ) || false !== strpos( $candidates, 'chat.openai.com' ) || false !== strpos( $candidates, 'openai' ) ) {
		return array(
			'assistant' => 'ChatGPT',
			'source'    => 'chatgpt.com',
		);
	}
	if ( false !== strpos( $candidates, 'perplexity.ai' ) || false !== strpos( $candidates, 'perplexity' ) ) {
		return array(
			'assistant' => 'Perplexity',
			'source'    => 'perplexity.ai',
		);
	}
	if ( false !== strpos( $candidates, 'gemini.google.com' ) || false !== strpos( $candidates, 'google_ai' ) || false !== strpos( $candidates, 'ai.google' ) ) {
		return array(
			'assistant' => 'Google AI',
			'source'    => 'gemini.google.com',
		);
	}
	if ( false !== strpos( $candidates, 'claude.ai' ) ) {
		return array(
			'assistant' => 'Claude',
			'source'    => 'claude.ai',
		);
	}
	if ( false !== strpos( $candidates, 'copilot.microsoft.com' ) || false !== strpos( $candidates, 'copilot' ) ) {
		return array(
			'assistant' => 'Microsoft Copilot',
			'source'    => 'copilot.microsoft.com',
		);
	}
	return null;
}

add_action(
	'init',
	function () {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public landing URL UTM attribution read-only check.
		$utm     = isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '';
		$ref     = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$matched = pcart_dir_detect_ai_referral_source( $utm, $ref );
		if ( $matched ) {
			$cookie_val = $matched['assistant'] . '|' . $matched['source'];
			if ( ! headers_sent() ) {
				setcookie(
					'pcart_dir_ai_ref',
					$cookie_val,
					time() + ( 30 * DAY_IN_SECONDS ),
					COOKIEPATH ? COOKIEPATH : '/',
					COOKIE_DOMAIN,
					is_ssl(),
					true
				);
			}
			if ( function_exists( 'WC' ) && WC()->session ) {
				WC()->session->set( 'pcart_dir_ai_assistant', $matched['assistant'] );
				WC()->session->set( 'pcart_dir_ai_source', $matched['source'] );
			}
		}
	},
	5
);

/**
 * Stamp AI referral metadata onto new Classic & Block Checkout orders.
 *
 * @param WC_Order $order WooCommerce order object.
 */
function pcart_dir_attach_order_ai_attribution( $order ) {
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	$assistant = '';
	$source    = '';
	if ( function_exists( 'WC' ) && WC()->session ) {
		$assistant = strval( WC()->session->get( 'pcart_dir_ai_assistant', '' ) );
		$source    = strval( WC()->session->get( 'pcart_dir_ai_source', '' ) );
	}
	if ( '' === $assistant && isset( $_COOKIE['pcart_dir_ai_ref'] ) ) {
		$raw_cookie = sanitize_text_field( wp_unslash( $_COOKIE['pcart_dir_ai_ref'] ) );
		$parts      = explode( '|', $raw_cookie );
		if ( ! empty( $parts[0] ) ) {
			$assistant = sanitize_text_field( $parts[0] );
			$source    = isset( $parts[1] ) ? sanitize_text_field( $parts[1] ) : '';
		}
	}
	if ( '' !== $assistant ) {
		$order->update_meta_data( '_pcart_dir_ai_assistant', $assistant );
		$order->update_meta_data( '_pcart_dir_ai_source', $source );
	}
}
add_action( 'woocommerce_checkout_create_order', 'pcart_dir_attach_order_ai_attribution', 10, 1 );
add_action( 'woocommerce_store_api_checkout_update_order_meta', 'pcart_dir_attach_order_ai_attribution', 10, 1 );

/**
 * Output deterministic event_id (pc_order_{id}) on thank-you page dataLayer for browser/server CAPI deduplication.
 */
add_action(
	'woocommerce_thankyou',
	function ( $order_id ) {
		if ( ! $order_id ) {
			return;
		}
		$eid = 'pc_order_' . intval( $order_id );
		echo '<script data-pcart-capi="1">window.dataLayer=window.dataLayer||[];window.dataLayer.push({event:"protocolcart_purchase_sync",event_id:' . wp_json_encode( $eid ) . ',transaction_id:' . wp_json_encode( strval( intval( $order_id ) ) ) . '});</script>' . "\n";
	},
	5
);

/**
 * Record paid AI-referred order revenue & POAS net profit locally (and relay to Cloud only when opted in).
 *
 * @param int $order_id WooCommerce order ID.
 */
function pcart_dir_record_paid_order( $order_id ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->is_paid() ) {
		return;
	}
	if ( 'yes' === $order->get_meta( '_pcart_dir_order_logged' ) ) {
		return;
	}

	$assistant = strval( $order->get_meta( '_pcart_dir_ai_assistant' ) );
	$source    = strval( $order->get_meta( '_pcart_dir_ai_source' ) );
	if ( '' === $assistant ) {
		$late = pcart_dir_detect_ai_referral_source(
			strval( $order->get_meta( '_wc_order_attribution_utm_source' ) ),
			strval( $order->get_meta( '_wc_order_attribution_referrer' ) )
		);
		if ( is_array( $late ) && ! empty( $late['assistant'] ) ) {
			$assistant = $late['assistant'];
			$source    = $late['source'];
			$order->update_meta_data( '_pcart_dir_ai_assistant', $assistant );
			$order->update_meta_data( '_pcart_dir_ai_source', $source );
		}
	}

	$total_cents = intval( round( floatval( $order->get_total() ) * 100 ) );
	$cogs_cents  = 0;
	foreach ( $order->get_items() as $item ) {
		if ( is_object( $item ) && method_exists( $item, 'get_product' ) ) {
			$iprod = $item->get_product();
			if ( $iprod && is_a( $iprod, 'WC_Product' ) ) {
				$qty       = max( 1, intval( $item->get_quantity() ) );
				$unit_cogs = pcart_dir_resolve_product_cogs( $iprod->get_id() );
				if ( null === $unit_cogs && $iprod->is_type( 'variation' ) && $iprod->get_parent_id() ) {
					$unit_cogs = pcart_dir_resolve_product_cogs( $iprod->get_parent_id() );
				}
				if ( null !== $unit_cogs ) {
					$cogs_cents += intval( round( $unit_cogs * 100 ) ) * $qty;
				}
			}
		}
	}

	$fee_cents = 0;
	foreach ( array( '_stripe_fee', '_paypal_transaction_fee', '_wcpay_transaction_fee' ) as $fkey ) {
		$fval = $order->get_meta( $fkey );
		if ( '' !== $fval && null !== $fval && is_numeric( $fval ) && floatval( $fval ) >= 0 ) {
			$fee_cents = intval( round( floatval( $fval ) * 100 ) );
			break;
		}
	}
	$net_profit_cents = $total_cents - $cogs_cents - $fee_cents;

	if ( '' !== $assistant ) {
		$summary = get_option( 'pcart_dir_ai_orders_summary', array() );
		if ( ! is_array( $summary ) ) {
			$summary = array();
		}
		$summary['order_count']      = isset( $summary['order_count'] ) ? intval( $summary['order_count'] ) + 1 : 1;
		$summary['revenue_cents']    = isset( $summary['revenue_cents'] ) ? intval( $summary['revenue_cents'] ) + $total_cents : $total_cents;
		$summary['net_profit_cents'] = isset( $summary['net_profit_cents'] ) ? intval( $summary['net_profit_cents'] ) + $net_profit_cents : $net_profit_cents;
		$summary['last_assistant']   = sanitize_text_field( $assistant );
		update_option( 'pcart_dir_ai_orders_summary', $summary, false );
	}

	$order->update_meta_data( '_pcart_dir_order_logged', 'yes' );
	$order->save();

	$settings = pcart_dir_get_settings();
	if ( '' !== $assistant && 'yes' === $settings['cloud_enabled'] && ! empty( $settings['api_key'] ) ) {
		wp_remote_post(
			PCART_DIR_CLOUD_ORIGIN . '/api/v1/events',
			array(
				'timeout'  => 2,
				'blocking' => false,
				'headers'  => array(
					'Content-Type'       => 'application/json',
					'x-protocolcart-key' => $settings['api_key'],
				),
				'body'     => wp_json_encode(
					array(
						'agentName'    => $assistant,
						'stage'        => 'checkout_completed',
						'protocol'     => 'referral',
						'revenueCents' => $total_cents,
						'metadata'     => array(
							'wc_order_id' => strval( intval( $order_id ) ),
							'utm_source'  => $source ? $source : 'ai_referral',
							'currency'    => $order->get_currency(),
						),
					)
				),
			)
		);
	}
}
add_action( 'woocommerce_payment_complete', 'pcart_dir_record_paid_order', 10, 1 );
add_action( 'woocommerce_order_status_processing', 'pcart_dir_record_paid_order', 10, 1 );
add_action( 'woocommerce_order_status_completed', 'pcart_dir_record_paid_order', 10, 1 );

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
 * Resolve product stock quantity ONLY when WooCommerce is configured to show inventory quantities publicly.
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
 * Resolve public GTIN, MPN, and Brand metadata for a WooCommerce product.
 *
 * @param WC_Product $prod       Product or variation.
 * @param int        $parent_pid Parent product ID.
 * @param string     $fallback_sku Fallback SKU for MPN.
 * @return array<string, string> Associative array with keys gtin, mpn, brand.
 */
function pcart_dir_resolve_identifiers( $prod, $parent_pid, $fallback_sku ) {
	$gtin = '';
	if ( method_exists( $prod, 'get_global_unique_id' ) ) {
		$gtin = trim( strval( $prod->get_global_unique_id() ) );
	}
	if ( '' === $gtin ) {
		foreach ( array( '_global_unique_id', '_gtin', '_ean', '_upc', '_isbn', '_wpm_gtin_code', '_alg_ean' ) as $gkey ) {
			$val = get_post_meta( $prod->get_id(), $gkey, true );
			if ( empty( $val ) && $parent_pid ) {
				$val = get_post_meta( $parent_pid, $gkey, true );
			}
			if ( ! empty( $val ) && is_scalar( $val ) ) {
				$gtin = trim( strval( $val ) );
				break;
			}
		}
	}

	$mpn_meta = get_post_meta( $prod->get_id(), '_mpn', true );
	$mpn      = ( ! empty( $mpn_meta ) && is_scalar( $mpn_meta ) ) ? trim( strval( $mpn_meta ) ) : $fallback_sku;

	$brand = get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : '';
	foreach ( array( 'product_brand', 'pa_brand', 'pwb-brand', 'yith_product_brand' ) as $btax ) {
		if ( taxonomy_exists( $btax ) ) {
			$terms = wp_get_post_terms( $parent_pid, $btax, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $terms ) && ! empty( $terms[0] ) ) {
				$brand = trim( strval( $terms[0] ) );
				break;
			}
		}
	}

	return array(
		'gtin'  => $gtin,
		'mpn'   => $mpn,
		'brand' => $brand,
	);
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
			$ids          = pcart_dir_resolve_identifiers( $prod, $pid, $sku );

			$variants = array();
			if ( $prod->is_type( 'variable' ) && method_exists( $prod, 'get_children' ) ) {
				foreach ( array_slice( $prod->get_children(), 0, 40 ) as $var_id ) {
					$var_obj = wc_get_product( $var_id );
					if ( ! $var_obj || ! is_a( $var_obj, 'WC_Product_Variation' ) || 'publish' !== $var_obj->get_status() ) {
						continue;
					}
					if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $var_obj->is_in_stock() ) {
						continue;
					}
					$attrs = $var_obj->get_variation_attributes();
					$label = is_array( $attrs ) ? implode( ' / ', array_filter( $attrs ) ) : '';
					$variants[] = array(
						'variant_id'   => 'wc_var_' . $var_id,
						'sku'          => $var_obj->get_sku() ? $var_obj->get_sku() : 'WC-VAR-' . $var_id,
						'label'        => $label ? $label : 'Variation #' . $var_id,
						'price_cents'  => intval( round( floatval( $var_obj->get_price() ) * 100 ) ),
						'availability' => $var_obj->is_in_stock() ? 'in_stock' : 'out_of_stock',
					);
				}
			}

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
				'mpn'           => $ids['mpn'],
				'brand'         => $ids['brand'],
			);

			if ( '' !== $ids['gtin'] ) {
				$item['gtin'] = $ids['gtin'];
			}
			if ( ! empty( $variants ) ) {
				$item['variants'] = $variants;
			}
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
 * Serve discovery manifests, opt-in IndexNow verification file, and log AI shopping crawler visits.
 * External cloud requests only occur when the store owner explicitly opts in under settings.
 */
add_action(
	'template_redirect',
	function () {
		$settings = pcart_dir_get_settings();
		$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$req_uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path     = strtok( $req_uri, '?' );

		if ( 'yes' === $settings['indexnow_enabled'] ) {
			$idx_key = pcart_dir_get_indexnow_key();
			if ( '/' . $idx_key . '.txt' === $path ) {
				status_header( 200 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo esc_html( $idx_key );
				exit;
			}
		}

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
 * Ensure robots.txt explicitly allows verified AI shopping assistants (and optionally disallows free model-training scrapers).
 */
add_filter(
	'robots_txt',
	function ( $output ) {
		$settings = pcart_dir_get_settings();
		$block    = "\n# ProtocolCart: Allow AI Shopping Assistants\n";
		$bots     = array( 'OAI-SearchBot', 'ChatGPT-User', 'Google-Extended', 'ClaudeBot', 'PerplexityBot' );
		foreach ( $bots as $bot ) {
			$block .= 'User-agent: ' . $bot . "\nAllow: /\n";
		}
		if ( 'yes' === $settings['block_training_bots'] ) {
			$block .= "# ProtocolCart: Block Free AI Model-Training Scrapers\n";
			foreach ( array( 'GPTBot', 'CCBot', 'Bytespider' ) as $tbot ) {
				$block .= 'User-agent: ' . $tbot . "\nDisallow: /\n";
			}
		}
		return $output . $block;
	},
	99
);

/**
 * Resolve exact requested variation (?attribute_* or ?variation_id=*) to eliminate Google Merchant Center "Price Mismatch" disapprovals.
 *
 * @param mixed $product Candidate variable WC_Product.
 * @return WC_Product_Variation|null Matched public variation or null.
 */
function pcart_dir_resolve_requested_variation( $product ) {
	if ( ! $product || ! is_a( $product, 'WC_Product' ) || ! $product->is_type( 'variable' ) || ! method_exists( $product, 'get_children' ) ) {
		return null;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront variation URL query parameters.
	if ( ! empty( $_GET['variation_id'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$vid  = intval( wp_unslash( $_GET['variation_id'] ) );
		$vobj = function_exists( 'wc_get_product' ) ? wc_get_product( $vid ) : false;
		if ( $vobj && is_a( $vobj, 'WC_Product_Variation' ) && intval( $vobj->get_parent_id() ) === intval( $product->get_id() ) && 'publish' === $vobj->get_status() ) {
			return $vobj;
		}
	}
	$requested_attrs = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	foreach ( $_GET as $gk => $gv ) {
		$gk_str = strval( $gk );
		if ( 0 === strpos( $gk_str, 'attribute_' ) && is_scalar( $gv ) && '' !== strval( $gv ) ) {
			$requested_attrs[ strtolower( sanitize_text_field( $gk_str ) ) ] = strtolower( sanitize_text_field( wp_unslash( strval( $gv ) ) ) );
		}
	}
	if ( empty( $requested_attrs ) ) {
		return null;
	}

	foreach ( array_slice( $product->get_children(), 0, 80 ) as $child_id ) {
		$vobj = function_exists( 'wc_get_product' ) ? wc_get_product( $child_id ) : false;
		if ( ! $vobj || ! is_a( $vobj, 'WC_Product_Variation' ) || 'publish' !== $vobj->get_status() ) {
			continue;
		}
		$vattrs = $vobj->get_variation_attributes();
		if ( ! is_array( $vattrs ) ) {
			continue;
		}
		$all_match = true;
		foreach ( $requested_attrs as $rk => $rv ) {
			$found_key = false;
			foreach ( $vattrs as $vk => $vv ) {
				if ( strtolower( strval( $vk ) ) === $rk ) {
					$found_key = true;
					if ( '' !== $vv && strtolower( strval( $vv ) ) !== $rv ) {
						$all_match = false;
					}
					break;
				}
			}
			if ( ! $found_key ) {
				$all_match = false;
			}
		}
		if ( $all_match ) {
			return $vobj;
		}
	}
	return null;
}

/**
 * Override WooCommerce core AggregateOffer range with exact single-variation Offer when a variation URL is crawled.
 */
add_filter(
	'woocommerce_structured_data_product',
	function ( $markup, $product ) {
		if ( ! pcart_dir_is_product_public( $product, false ) ) {
			return $markup;
		}
		$matched_var = pcart_dir_resolve_requested_variation( $product );
		if ( $matched_var && is_array( $markup ) ) {
			$var_sku          = $matched_var->get_sku() ? $matched_var->get_sku() : 'WC-VAR-' . $matched_var->get_id();
			$markup['sku']    = $var_sku;
			$markup['mpn']    = $var_sku;
			$markup['offers'] = array(
				array(
					'@type'         => 'Offer',
					'price'         => $matched_var->get_price(),
					'priceCurrency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
					'availability'  => $matched_var->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
					'url'           => esc_url_raw( add_query_arg( null, null ) ),
				),
			);
		}
		return $markup;
	},
	99,
	2
);

/**
 * Inject ACP discovery link, GMC Misrepresentation-Proof OnlineStore Trust JSON-LD, and Variation-Exact Product JSON-LD.
 */
add_action(
	'wp_head',
	function () {
		$settings = pcart_dir_get_settings();
		$acp_href = home_url( '/.well-known/acp.json' );
		echo '<link rel="acp-feed" href="' . esc_url( $acp_href ) . '" />' . "\n";

		$host_domain   = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$clean_host    = $host_domain ? preg_replace( '/^www\./i', '', strtolower( strval( $host_domain ) ) ) : '';
		$trust_name    = ! empty( $settings['legal_name'] ) ? strval( $settings['legal_name'] ) : ( get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : 'Online Store' );
		$trust_street  = trim( strval( get_option( 'woocommerce_store_address', '' ) ) . ' ' . strval( get_option( 'woocommerce_store_address_2', '' ) ) );
		$trust_city    = strval( get_option( 'woocommerce_store_city', '' ) );
		$trust_post    = strval( get_option( 'woocommerce_store_postcode', '' ) );
		$trust_country = strval( get_option( 'woocommerce_default_country', 'US' ) );
		$country_parts = explode( ':', $trust_country );
		$iso_country   = ! empty( $country_parts[0] ) ? $country_parts[0] : 'US';
		$iso_region    = isset( $country_parts[1] ) ? $country_parts[1] : '';

		$admin_em    = strval( get_option( 'admin_email', '' ) );
		$trust_email = ! empty( $settings['support_email'] )
			? strval( $settings['support_email'] )
			: ( ( '' !== $clean_host && substr( strtolower( $admin_em ), -strlen( '@' . $clean_host ) ) === '@' . $clean_host ) ? $admin_em : '' );

		$org_schema = array(
			'@context'                => 'https://schema.org',
			'@type'                   => 'OnlineStore',
			'name'                    => $trust_name,
			'url'                     => home_url( '/' ),
			'hasMerchantReturnPolicy' => array(
				'@type'                => 'MerchantReturnPolicy',
				'applicableCountry'    => $iso_country,
				'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
				'merchantReturnDays'   => intval( $settings['return_days'] ),
				'returnMethod'         => 'https://schema.org/ReturnByMail',
				'returnFees'           => 'https://schema.org/FreeReturn',
			),
		);
		if ( '' !== $trust_email ) {
			$org_schema['email']        = $trust_email;
			$org_schema['contactPoint'] = array(
				'@type'          => 'ContactPoint',
				'contactType'    => 'customer support',
				'email'          => $trust_email,
				'hoursAvailable' => strval( $settings['support_hours'] ),
			);
			if ( ! empty( $settings['business_phone'] ) ) {
				$org_schema['telephone']                   = strval( $settings['business_phone'] );
				$org_schema['contactPoint']['telephone'] = strval( $settings['business_phone'] );
			}
		} elseif ( ! empty( $settings['business_phone'] ) ) {
			$org_schema['telephone'] = strval( $settings['business_phone'] );
		}
		if ( '' !== $trust_street || '' !== $trust_city ) {
			$org_schema['address'] = array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => $trust_street,
				'addressLocality' => $trust_city,
				'addressRegion'   => $iso_region,
				'postalCode'      => $trust_post,
				'addressCountry'  => $iso_country,
			);
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $org_schema, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";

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
			$matched_var   = pcart_dir_resolve_requested_variation( $target_product );
			$offer_product = $matched_var ? $matched_var : $target_product;
			$head_pid      = $target_product->get_id();
			$head_sku      = $offer_product->get_sku()
				? $offer_product->get_sku()
				: ( $matched_var ? 'WC-VAR-' . $matched_var->get_id() : 'WC-' . $head_pid );
			$ids           = pcart_dir_resolve_identifiers( $offer_product, $head_pid, $head_sku );
			$transit_days  = ! empty( $settings['transit_days'] ) ? strval( $settings['transit_days'] ) : '2-4';

			$schema = array(
				'@context' => 'https://schema.org',
				'@type'    => 'Product',
				'name'     => $offer_product->get_name(),
				'sku'      => $head_sku,
				'mpn'      => $ids['mpn'],
				'offers'   => array(
					'@type'                   => 'Offer',
					'price'                   => $offer_product->get_price(),
					'priceCurrency'           => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
					'availability'            => $offer_product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
					'shippingDetails'         => array(
						'@type'        => 'OfferShippingDetails',
						'deliveryTime' => array(
							'@type'        => 'ShippingDeliveryTime',
							'businessDays' => $transit_days,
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
			if ( '' !== $ids['brand'] ) {
				$schema['brand'] = array(
					'@type' => 'Brand',
					'name'  => $ids['brand'],
				);
			}
			if ( '' !== $ids['gtin'] ) {
				$schema['gtin'] = $ids['gtin'];
			}
			echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
		}
	}
);

/**
 * Opt-in IndexNow Price & Stock Change Push (strictly disabled by default unless indexnow_enabled === 'yes').
 *
 * @param mixed $product_or_id Product object or ID.
 */
function pcart_dir_push_product_indexnow( $product_or_id ) {
	$settings = pcart_dir_get_settings();
	if ( 'yes' !== $settings['indexnow_enabled'] || ! function_exists( 'wc_get_product' ) ) {
		return;
	}
	$prod = is_object( $product_or_id ) ? $product_or_id : wc_get_product( $product_or_id );
	if ( ! $prod || ! is_a( $prod, 'WC_Product' ) ) {
		return;
	}
	$parent_id = $prod->is_type( 'variation' ) ? $prod->get_parent_id() : $prod->get_id();
	$parent    = $parent_id ? wc_get_product( $parent_id ) : $prod;
	if ( ! pcart_dir_is_product_public( $parent, false ) ) {
		return;
	}

	$lock_key = 'pcart_dir_idx_' . intval( $parent->get_id() );
	if ( get_transient( $lock_key ) ) {
		return;
	}
	set_transient( $lock_key, '1', 5 * MINUTE_IN_SECONDS );

	$permalink = get_permalink( $parent->get_id() );
	if ( ! $permalink ) {
		return;
	}
	$url_list = array( $permalink );
	if ( $parent->is_type( 'variable' ) && method_exists( $parent, 'get_children' ) ) {
		foreach ( array_slice( $parent->get_children(), 0, 10 ) as $cid ) {
			$cvar = wc_get_product( $cid );
			if ( $cvar && is_a( $cvar, 'WC_Product_Variation' ) ) {
				$qargs = array_filter( $cvar->get_variation_attributes() );
				if ( ! empty( $qargs ) ) {
					$url_list[] = add_query_arg( $qargs, $permalink );
				}
			}
		}
	}
	$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	if ( ! $host || false !== strpos( $host, 'localhost' ) || false !== strpos( $host, '127.0.0.1' ) ) {
		return;
	}
	$idx_key = pcart_dir_get_indexnow_key();
	wp_remote_post(
		'https://api.indexnow.org/indexnow',
		array(
			'timeout'  => 1,
			'blocking' => false,
			'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'     => wp_json_encode(
				array(
					'host'        => $host,
					'key'         => $idx_key,
					'keyLocation' => home_url( '/' . $idx_key . '.txt' ),
					'urlList'     => array_values( array_unique( $url_list ) ),
				)
			),
		)
	);
}
add_action( 'woocommerce_update_product', 'pcart_dir_push_product_indexnow', 20, 1 );
add_action( 'woocommerce_product_set_stock', 'pcart_dir_push_product_indexnow', 20, 1 );
add_action( 'woocommerce_variation_set_stock', 'pcart_dir_push_product_indexnow', 20, 1 );

/**
 * Add WP-Admin Dashboard summary widget for AI Shopper Visits, Referral Revenue, & Card-Testing Shield.
 */
add_action(
	'wp_dashboard_setup',
	function () {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'pcart_dir_dashboard_widget',
			esc_html__( 'ProtocolCart: AI Shopping & Checkout Shield', 'protocolcart-ai-shopping' ),
			function () {
				$counts     = get_option( 'pcart_dir_bot_counts', array() );
				$total      = is_array( $counts ) ? array_sum( array_map( 'intval', $counts ) ) : 0;
				$ai_orders  = get_option( 'pcart_dir_ai_orders_summary', array() );
				$shield     = get_option( 'pcart_dir_card_shield_stats', array() );
				$blocked    = ( is_array( $shield ) && isset( $shield['total_blocked'] ) ) ? intval( $shield['total_blocked'] ) : 0;
				$ord_count  = ( is_array( $ai_orders ) && isset( $ai_orders['order_count'] ) ) ? intval( $ai_orders['order_count'] ) : 0;
				$rev_amount = ( is_array( $ai_orders ) && isset( $ai_orders['revenue_cents'] ) ) ? ( floatval( $ai_orders['revenue_cents'] ) / 100 ) : 0;

				echo '<p><strong>' . esc_html( number_format_i18n( $total ) ) . '</strong> ' . esc_html__( 'server-side AI assistant visits recorded (invisible in Google Analytics 4).', 'protocolcart-ai-shopping' ) . '</p>';
				if ( $ord_count > 0 ) {
					$formatted_rev = function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $rev_amount ) ) : number_format_i18n( $rev_amount, 2 );
					echo '<p><strong>' . esc_html( number_format_i18n( $ord_count ) ) . '</strong> ' . esc_html__( 'AI-referred paid orders:', 'protocolcart-ai-shopping' ) . ' <strong>' . esc_html( $formatted_rev ) . '</strong></p>';
				}
				if ( $blocked > 0 ) {
					echo '<p><strong>' . esc_html( number_format_i18n( $blocked ) ) . '</strong> ' . esc_html__( 'automated card-testing checkout attacks blocked.', 'protocolcart-ai-shopping' ) . '</p>';
				}
				if ( ! empty( $counts ) && is_array( $counts ) ) {
					echo '<ul>';
					foreach ( $counts as $bot => $cnt ) {
						echo '<li>' . esc_html( $bot ) . ': <strong>' . esc_html( number_format_i18n( intval( $cnt ) ) ) . '</strong></li>';
					}
					echo '</ul>';
				}
				echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=protocolcart-ai-shopping' ) ) . '">' . esc_html__( 'Open AI Shopping & Shield Settings', 'protocolcart-ai-shopping' ) . '</a></p>';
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
 * Admin settings, Card-Testing Shield summary, GMC Trust JSON-LD config, and local AI visit log screen.
 */
function pcart_dir_render_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'protocolcart-ai-shopping' ) );
	}

	$notice = '';
	if ( isset( $_POST['pcart_dir_save_settings'] ) ) {
		check_admin_referer( 'pcart_dir_settings_nonce' );
		$updated = array(
			'return_days'         => isset( $_POST['return_days'] ) ? max( 0, intval( wp_unslash( $_POST['return_days'] ) ) ) : 30,
			'free_ship_over'      => isset( $_POST['free_ship_over'] ) ? max( 0, intval( wp_unslash( $_POST['free_ship_over'] ) ) ) : 75,
			'handling_days'       => isset( $_POST['handling_days'] ) ? sanitize_text_field( wp_unslash( $_POST['handling_days'] ) ) : '1-2',
			'transit_days'        => isset( $_POST['transit_days'] ) ? sanitize_text_field( wp_unslash( $_POST['transit_days'] ) ) : '2-4',
			'legal_name'          => isset( $_POST['legal_name'] ) ? sanitize_text_field( wp_unslash( $_POST['legal_name'] ) ) : '',
			'business_phone'      => isset( $_POST['business_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['business_phone'] ) ) : '',
			'support_email'       => isset( $_POST['support_email'] ) ? sanitize_email( wp_unslash( $_POST['support_email'] ) ) : '',
			'support_hours'       => isset( $_POST['support_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['support_hours'] ) ) : 'Mon-Fri 9:00 AM - 5:00 PM',
			'card_shield_enabled' => ( isset( $_POST['card_shield_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['card_shield_enabled'] ) ) ) ? 'yes' : 'no',
			'max_attempts_10m'    => isset( $_POST['max_attempts_10m'] ) ? max( 2, min( 50, intval( wp_unslash( $_POST['max_attempts_10m'] ) ) ) ) : 5,
			'max_declines_30m'    => isset( $_POST['max_declines_30m'] ) ? max( 1, min( 25, intval( wp_unslash( $_POST['max_declines_30m'] ) ) ) ) : 3,
			'block_training_bots' => ( isset( $_POST['block_training_bots'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['block_training_bots'] ) ) ) ? 'yes' : 'no',
			'indexnow_enabled'    => ( isset( $_POST['indexnow_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['indexnow_enabled'] ) ) ) ? 'yes' : 'no',
			'cloud_enabled'       => ( isset( $_POST['cloud_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['cloud_enabled'] ) ) ) ? 'yes' : 'no',
			'store_id'            => isset( $_POST['store_id'] ) ? sanitize_text_field( wp_unslash( $_POST['store_id'] ) ) : '',
			'api_key'             => isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '',
		);
		update_option( 'pcart_dir_settings', $updated, false );
		delete_transient( 'pcart_dir_cache_ucp' );
		delete_transient( 'pcart_dir_cache_acp' );
		$notice = __( 'Settings saved and local AI shopping, JSON-LD, and checkout shield rules updated.', 'protocolcart-ai-shopping' );
	}

	$settings  = pcart_dir_get_settings();
	$counts    = get_option( 'pcart_dir_bot_counts', array() );
	$recent    = get_option( 'pcart_dir_recent_visits', array() );
	$ai_orders = get_option( 'pcart_dir_ai_orders_summary', array() );
	$shield    = get_option( 'pcart_dir_card_shield_stats', array() );
	$host      = wp_parse_url( home_url(), PHP_URL_HOST );

	$total_visits  = is_array( $counts ) ? array_sum( array_map( 'intval', $counts ) ) : 0;
	$ord_count     = ( is_array( $ai_orders ) && isset( $ai_orders['order_count'] ) ) ? intval( $ai_orders['order_count'] ) : 0;
	$rev_dollars   = ( is_array( $ai_orders ) && isset( $ai_orders['revenue_cents'] ) ) ? ( floatval( $ai_orders['revenue_cents'] ) / 100 ) : 0;
	$prof_dollars  = ( is_array( $ai_orders ) && isset( $ai_orders['net_profit_cents'] ) ) ? ( floatval( $ai_orders['net_profit_cents'] ) / 100 ) : 0;
	$blocked_count = ( is_array( $shield ) && isset( $shield['total_blocked'] ) ) ? intval( $shield['total_blocked'] ) : 0;
	$saved_dollars = ( is_array( $shield ) && isset( $shield['fees_saved_cents'] ) ) ? ( floatval( $shield['fees_saved_cents'] ) / 100 ) : 0;

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'ProtocolCart: AI Shopping, POAS & Checkout Shield (v1.9.0)', 'protocolcart-ai-shopping' ) . '</h1>';
	if ( ! empty( $notice ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}

	echo '<p>' . esc_html__( 'Your store is actively publishing local Google UCP (2026-08-25) and ChatGPT ACP discovery feeds, fixing variable-product Price-Mismatch & GMC OnlineStore Trust JSON-LD, and shielding WooCommerce checkout from headless card-testing bots.', 'protocolcart-ai-shopping' ) . '</p>';
	echo '<p><strong>' . esc_html__( 'Active Local Endpoints:', 'protocolcart-ai-shopping' ) . '</strong> ';
	echo '<code>' . esc_html( home_url( '/.well-known/ucp' ) ) . '</code> &middot; ';
	echo '<code>' . esc_html( home_url( '/.well-known/acp.json' ) ) . '</code> &middot; ';
	echo '<code>' . esc_html( rest_url( 'protocolcart-local/v1/products' ) ) . '</code></p>';

	echo '<div style="display:flex;flex-wrap:wrap;gap:14px;margin:18px 0 24px;">';
	echo '<div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:14px 18px;min-width:190px;"><div style="color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;">' . esc_html__( 'AI Assistant Crawls', 'protocolcart-ai-shopping' ) . '</div><div style="font-size:24px;font-weight:700;margin-top:4px;">' . esc_html( number_format_i18n( $total_visits ) ) . '</div></div>';
	echo '<div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:14px 18px;min-width:190px;"><div style="color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;">' . esc_html__( 'AI-Referred Orders', 'protocolcart-ai-shopping' ) . '</div><div style="font-size:24px;font-weight:700;margin-top:4px;">' . esc_html( number_format_i18n( $ord_count ) ) . ' (' . esc_html( '$' . number_format_i18n( $rev_dollars, 2 ) ) . ')</div></div>';
	echo '<div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:14px 18px;min-width:190px;"><div style="color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;">' . esc_html__( 'AI Net Profit (POAS)', 'protocolcart-ai-shopping' ) . '</div><div style="font-size:24px;font-weight:700;margin-top:4px;">' . esc_html( '$' . number_format_i18n( $prof_dollars, 2 ) ) . '</div></div>';
	echo '<div style="background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:14px 18px;min-width:190px;"><div style="color:#64748b;font-size:12px;font-weight:600;text-transform:uppercase;">' . esc_html__( 'Card-Testing Attacks Blocked', 'protocolcart-ai-shopping' ) . '</div><div style="font-size:24px;font-weight:700;margin-top:4px;">' . esc_html( number_format_i18n( $blocked_count ) ) . ' (' . esc_html( '$' . number_format_i18n( $saved_dollars, 2 ) ) . ' saved)</div></div>';
	echo '</div>';

	echo '<h2>' . esc_html__( 'Recorded AI Assistant Visits (Local Log)', 'protocolcart-ai-shopping' ) . '</h2>';
	if ( empty( $recent ) || ! is_array( $recent ) ) {
		echo '<p>' . esc_html__( 'Waiting for the next ChatGPT, Google Gemini, Claude, Perplexity, or Copilot crawl. Visits appear here automatically.', 'protocolcart-ai-shopping' ) . '</p>';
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
	echo '<form method="post">';
	wp_nonce_field( 'pcart_dir_settings_nonce' );

	echo '<h2>' . esc_html__( '1. Store Policy, Merchant Trust JSON-LD & AI Crawler Rules', 'protocolcart-ai-shopping' ) . '</h2>';
	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="pcart_legal_name">' . esc_html__( 'Legal Business Name', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="legal_name" id="pcart_legal_name" type="text" value="' . esc_attr( strval( $settings['legal_name'] ) ) . '" class="regular-text" placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_support_email">' . esc_html__( 'Customer Support Email', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="support_email" id="pcart_support_email" type="email" value="' . esc_attr( strval( $settings['support_email'] ) ) . '" class="regular-text" placeholder="support@yourdomain.com" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_business_phone">' . esc_html__( 'Customer Support Phone', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="business_phone" id="pcart_business_phone" type="text" value="' . esc_attr( strval( $settings['business_phone'] ) ) . '" class="regular-text" placeholder="+1-800-555-0199" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_support_hours">' . esc_html__( 'Support Hours', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="support_hours" id="pcart_support_hours" type="text" value="' . esc_attr( strval( $settings['support_hours'] ) ) . '" class="regular-text" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_return_days">' . esc_html__( 'Return Window (Days)', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="return_days" id="pcart_return_days" type="number" min="0" max="365" value="' . esc_attr( strval( $settings['return_days'] ) ) . '" class="small-text" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_free_ship">' . esc_html__( 'Free Shipping Threshold', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="free_ship_over" id="pcart_free_ship" type="number" min="0" value="' . esc_attr( strval( $settings['free_ship_over'] ) ) . '" class="small-text" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_transit_days">' . esc_html__( 'Delivery Transit Days', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="transit_days" id="pcart_transit_days" type="text" value="' . esc_attr( strval( $settings['transit_days'] ) ) . '" class="small-text" placeholder="2-4" /></td></tr>';

	echo '<tr><th scope="row">' . esc_html__( 'AI Training Scrapers', 'protocolcart-ai-shopping' ) . '</th>';
	echo '<td><label><input name="block_training_bots" type="checkbox" value="yes" ' . checked( 'yes', $settings['block_training_bots'], false ) . ' /> ' . esc_html__( 'Disallow free AI model-training crawlers (GPTBot, CCBot, Bytespider) in robots.txt while keeping AI shopping bots enabled', 'protocolcart-ai-shopping' ) . '</label></td></tr>';
	echo '</tbody></table>';

	echo '<h2>' . esc_html__( '2. WooCommerce Headless Store API Card-Testing Shield', 'protocolcart-ai-shopping' ) . '</h2>';
	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row">' . esc_html__( 'Checkout Attack Shield', 'protocolcart-ai-shopping' ) . '</th>';
	echo '<td><label><input name="card_shield_enabled" type="checkbox" value="yes" ' . checked( 'yes', $settings['card_shield_enabled'], false ) . ' /> ' . esc_html__( 'Protect /wp-json/wc/store/v1/checkout and classic checkout from automated card-testing bots (zero CAPTCHA for real shoppers)', 'protocolcart-ai-shopping' ) . '</label></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_max_att">' . esc_html__( 'Max Checkout Attempts / 10m', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="max_attempts_10m" id="pcart_max_att" type="number" min="2" max="50" value="' . esc_attr( strval( $settings['max_attempts_10m'] ) ) . '" class="small-text" /></td></tr>';

	echo '<tr><th scope="row"><label for="pcart_max_dec">' . esc_html__( 'Max Declined Cards / 30m', 'protocolcart-ai-shopping' ) . '</label></th>';
	echo '<td><input name="max_declines_30m" id="pcart_max_dec" type="number" min="1" max="25" value="' . esc_attr( strval( $settings['max_declines_30m'] ) ) . '" class="small-text" /></td></tr>';
	echo '</tbody></table>';

	echo '<h2>' . esc_html__( '3. Optional External Integrations (Opt-In Only)', 'protocolcart-ai-shopping' ) . '</h2>';
	echo '<p>' . esc_html__( 'By default, this plugin makes zero external network requests. Enable either optional integration below only if desired:', 'protocolcart-ai-shopping' ) . ' ';
	echo '<a href="' . esc_url( 'https://protocolcart.com/dashboard?onboard=' . rawurlencode( $host ? $host : '' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get a free ProtocolCart Store ID & API Key', 'protocolcart-ai-shopping' ) . '</a></p>';

	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row">' . esc_html__( 'Opt-In IndexNow Push', 'protocolcart-ai-shopping' ) . '</th>';
	echo '<td><label><input name="indexnow_enabled" type="checkbox" value="yes" ' . checked( 'yes', $settings['indexnow_enabled'], false ) . ' /> ' . esc_html__( 'Notify api.indexnow.org when public product prices or stock change (debounced 5 min per product)', 'protocolcart-ai-shopping' ) . '</label></td></tr>';

	echo '<tr><th scope="row">' . esc_html__( 'Opt-In ProtocolCart Cloud', 'protocolcart-ai-shopping' ) . '</th>';
	echo '<td><label><input name="cloud_enabled" type="checkbox" value="yes" ' . checked( 'yes', $settings['cloud_enabled'], false ) . ' /> ' . esc_html__( 'Enable opt-in cloud telemetry, 4-channel feed hosting, and multi-gateway cart bridge with ProtocolCart.com', 'protocolcart-ai-shopping' ) . '</label></td></tr>';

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
