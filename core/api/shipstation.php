<?php
/**
 * ShipStation API Helper
 *
 * @link https://docs.shipstation.com/openapi
 *
 * Carrier ID	: se-*
 * Carrier Code	: ups
 *
 * :: API Requests
 * :: Helper Methods
 */
namespace IQLRSS\Core\Api;
use \IQLRSS\Core\Traits;

if( ! defined( 'ABSPATH' ) ) {
	return;
}

class Shipstation {

	/**
	 * Inherit logger traits
	 */
	use Traits\Logger;


	/**
	 * Cache API Requests
	 *
	 * @var Boolean
	 */
	public $cache = false;


	/**
	 * Seconds to hold cache.
	 * Defaults to 1 week.
	 *
	 * @var Integer
	 */
	protected $cache_time = 604800;


	/**
	 * Key prefix
	 *
	 * @var String
	 */
	protected $prefix;


	/**
	 * WooCommerce Logger
	 *
	 * @var WC_Logger
	 */
	protected $logger = null;


	/**
	 * The API Key
	 *
	 * @var String
	 */
	private $key;


	/**
	 * Setup API
	 *
	 * @param Boolean $skip_cache
	 */
	public function __construct( $skip_cache = false ) {

		/**
		 * Version and rotate the transient namespace so legacy entries and
		 * external object-cache entries cannot suppress refreshed data.
		 */
		$this->prefix = sprintf(
			'%s_%s_%d',
			\IQLRSS\Driver::get( 'slug' ),
			str_replace( '.', '_', \IQLRSS\Driver::get( 'version' ) ),
			absint( \IQLRSS\Driver::get_opt( 'cache_generation', 0 ) )
		);
		$this->key = \IQLRSS\Driver::get_ss_opt( 'api_key', '' );


		/**
		 * Skip caching for the API.
		 *
		 * @hook filter
		 *
		 * @param Bolean FALSE
		 * @param Object $this
		 *
		 * @return Boolean
		 */
		$this->cache = (bool)apply_filters( 'iqlrss/cache/shipstation', ! $skip_cache, $this );


		/**
		 * Allow filtering the cache time.
		 *
		 * @see https://codex.wordpress.org/Easier_Expression_of_Time_Constants
		 *
		 * @hook filter
		 *
		 * @param Integer $cache_time - Week in seconds.
		 *
		 * @return Integer
		 */
		if( $this->cache ) {
			$cache_time = apply_filters( 'iqlrss/cache/shipstation_expires', $this->cache_time, $this );
			$this->cache_time = ( is_numeric( $cache_time ) ) ? absint( $cache_time ) : $this->cache_time;
		}

	}



	/**------------------------------------------------------------------------------------------------ **/
	/** :: API Requests :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Return a single carrier and all their info.
	 * This includes services and packages.
	 *
	 * @param String $carrier_code
	 *
	 * @return Array|WP_Error
	 */
	public function get_carrier( $carrier_code ) {

		$trans_key = $this->prefix_key( 'carriers' );
		$carriers = get_transient( $trans_key );

		// No carriers cached - prime cache
		if( empty( $carriers ) || ! $this->cache ) {
			$carriers = $this->get_carriers();
		}

		// Return Early - Carrierror! Skip log since that should be called in get_carriers()
		if( is_wp_error( $carriers ) ) {
			return $carriers;

		// Return Early - Something went wrong getting carriers.
		} else if( ! isset( $carriers[ $carrier_code ] ) ) {
			return $this->log( new \WP_Error( 404, esc_html__( 'Could not find carrier information.', 'live-rates-for-shipstation' ) ), 'warning' );
		}

		$service_key = sprintf( '%s_%s_services', $trans_key, $carrier_code );
		$services = get_transient( $service_key );

		$package_key = sprintf( '%s_%s_packages', $trans_key, $carrier_code );
		$packages = get_transient( $package_key );

		return array(
			'carrier'	=> $carriers[ $carrier_code ],
			'services'	=> ( ! empty( $services ) ) ? $services : array(),
			'packages'	=> ( ! empty( $packages ) ) ? $packages : array(),
		);

	}


	/**
	 * Return an array of carriers.
	 * While getting carriers, set services and packages.
	 *
	 * @link https://docs.shipstation.com/openapi/carriers
	 *
	 * @param String $carrier_code
	 * @param Array $unused - Only used in [v1] but here for compatibility purposes. May be used in the future?
	 *
	 * @return Array|WP_Error
	 */
	public function get_carriers( $carrier_code = '', $unused = array() ) {

		if( ! empty( $carrier_code ) ) {
			return $this->get_carrier( $carrier_code );
		}

		$trans_key = $this->prefix_key( 'carriers' );
		$carriers = get_transient( $trans_key );
		$data = array(
			'carriers' => ( ! empty( $carriers ) && $this->cache ) ? $carriers : array(),
			'services' => array(),
			'packages' => array(),
		);

		if( empty( $data['carriers'] ) || ! $this->cache ) {

			$body = $this->make_request( 'get', 'carriers' );

			// Return Early - API Request error - see logs.
			if( is_wp_error( $body ) ) {
				return $body;
			}

			// Return Early - No carriers to work with.
			if( empty( $body['carriers'] ) ) {
				return array();
			}

			// We don't need all carrier data
			foreach( $body['carriers'] as $carrier_data ) {

				$carrier = array_intersect_key( $carrier_data, array_flip( array(
					'carrier_id',
					'carrier_code',
					'account_number',
					'nickname',
					'friendly_name',
				) ) );

				$carrier['is_shipstation'] 	= $carrier_data['requires_funded_amount'];
				$carrier['name'] 			= $carrier['friendly_name'];

				// Denote Manual Connected Carrier.
				if( ! $carrier['is_shipstation'] ) {
					$carrier['name'] .= ' ' . esc_html__( '(Personal)', 'live-rates-for-shipstation' );
				}

				$data['carriers'][ $carrier['carrier_id'] ] = $carrier;

				if( isset( $carrier_data['services'] ) ) {
					foreach( $carrier_data['services'] as $service ) {
						$data['services'][ $carrier['carrier_id'] ][] = array_intersect_key( $service, array_flip( array(
							'carrier_id',
							'carrier_code',
							'service_code',
							'name',
							'domestic',
							'international',
							'is_multi_package_supported',
						) ) );
					}
				}

				if( isset( $carrier_data['packages'] ) ) {
					$data['packages'][ $carrier['carrier_id'] ] = $carrier_data['packages'];
				}
			}

			// Cache Carriers
			if( ! empty( $data['carriers'] ) ) {
				set_transient( $trans_key, $data['carriers'], $this->cache_time );
			}

			// Cache Services individually
			if( ! empty( $data['services'] ) ) {
				foreach( $data['services'] as $carrier_id => $service_arr ) {
					$service_key = sprintf( '%s_%s_services', $trans_key, $carrier_id );
					set_transient( $service_key, $service_arr, $this->cache_time );
				}
			}

			// Cache Packages individually
			if( ! empty( $data['packages'] ) ) {
				foreach( $data['packages'] as $carrier_id => $package_arr ) {
					$package_key = sprintf( '%s_%s_packages', $trans_key, $carrier_id );
					set_transient( $package_key, $package_arr, $this->cache_time );
				}
			}
		}

		return $data['carriers'];

	}


	/**
	 * Return an array of avaialble rates by a carrier.
	 *
	 * Estimates remain available when a complete shipment address is not known.
	 *
	 * @todo Look into `delivery_days` field. UPS has, is it carrier consistent?
	 *
	 * @link https://docs.shipstation.com/openapi/rates/calculate_rates
	 * @link https://docs.shipstation.com/openapi/rates/estimate_rates
	 *
	 * @param Array $api_args - See ShipStation API docs for required fields.
	 *
	 * @return Array|WP_Error
	 */
	public function get_shipping_estimates( $api_args ) {
		$body = $this->make_request( 'post', 'rates/estimate', $api_args );
		return is_wp_error( $body ) ? $body : $this->normalize_rates( $body, $api_args );
	}


	/**
	 * Retrieve estimates or Quick Rates in bounded concurrent batches.
	 * Identical payloads share a request within this call. Every original package
	 * key still receives a result so the calculator charges for every carton.
	 *
	 * @param Array $requests Keyed API payloads.
	 * @param Boolean $quick Use /rates with rate_type=quick.
	 *
	 * @return Array Each value is a normalized rate list or WP_Error.
	 */
	public function get_shipping_rates_batch( $requests, $quick = false ) {

		$started			= microtime( true );
		$endpoint			= $quick ? 'rates' : 'rates/estimate';
		$limit				= max( 1, min( 6, (int)apply_filters( 'iqlrss/api/rate_concurrency', 3, $this ) ) );
		$unique_requests	= array();
		$request_keys		= array();
		$fingerprints		= array();

		foreach( $requests as $key => $args ) {

			if( $quick ) {
				$args['rate_options']['rate_type'] = 'quick';
			}

			/**
			 * Compare the entire payload, including extension-provided options.
			 * Do not share results across separate calculations or API instances.
			 */
			$fingerprint = hash( 'sha256', serialize( $args ) );
			if( ! array_key_exists( $fingerprint, $fingerprints ) ) {
				$fingerprints[ $fingerprint ] = $key;
				$unique_requests[ $key ] = $args;
			}
			$request_keys[ $key ] = $fingerprints[ $fingerprint ];
		}

		$results		= array();
		$batch_times	= array();
		$dispatched	= 0;

		foreach( array_chunk( $unique_requests, $limit, true ) as $batch ) {

			$pending = array();
			foreach( $batch as $key => $args ) {
				$error = $this->request_error();
				if( $error ) {
					$results[ $key ] = $error;
					continue;
				}
				$pending[ $key ] = array(
					'url' => $this->get_endpoint_url( $endpoint ),
					'args' => $this->request_args( $args ),
				);
			}

			if( empty( $pending ) ) {
				continue;
			}

			$batch_started = microtime( true );
			$responses     = Rate_Transport::post_multiple( $pending );
			$batch_times[] = round( ( microtime( true ) - $batch_started ) * 1000, 2 );
			$dispatched   += count( $pending );

			foreach( $pending as $key => $request ) {
				$body = $this->parse_response( $responses[ $key ], $endpoint, $batch[ $key ] );
				if( is_wp_error( $body ) ) {
					$results[ $key ] = $body;
					continue;
				}

				if( $quick ) {
					$rate_response	= $body['rate_response'] ?? array();
					$packages		= $batch[ $key ]['shipment']['packages'] ?? array();
					$package_args	= count( $packages ) === 1 ? reset( $packages ) : array();
					$results[ $key ] = $this->normalize_rates( (array)( $rate_response['rates'] ?? array() ), $package_args, true );

					if( empty( $results[ $key ] ) ) {
						$results[ $key ] = new \WP_Error( 'iqlrss_quick_unavailable', esc_html__( 'Quick Rates did not return usable rates.', 'live-rates-for-shipstation' ), array( 'fallback' => true ) );
					}
				} else {
					$results[ $key ] = $this->normalize_rates( $body, $batch[ $key ] );
				}
			}
		}

		/**
		 * Restore the caller's keys and order, including packages whose shared
		 * request failed. Arrays retain PHP's copy-on-write isolation; errors are
		 * cloned so handling one package cannot mutate another package's result.
		 */
		$package_results = array();
		foreach( $request_keys as $key => $unique_key ) {
			$result = $results[ $unique_key ];
			$package_results[ $key ] = is_wp_error( $result ) ? clone $result : $result;
		}

		$this->log( esc_html__( 'ShipStation rate retrieval timing', 'live-rates-for-shipstation' ), 'debug', array(
			'endpoint' => $endpoint,
			'rate_type' => $quick ? 'quick' : 'estimate',
			'request_count' => count( $requests ),
			'unique_request_count' => count( $unique_requests ),
			'reused_requests' => count( $requests ) - count( $unique_requests ),
			'dispatched_requests' => $dispatched,
			'concurrency_limit' => $limit,
			'parallel_available' => Rate_Transport::supports_parallel(),
			'batch_count' => count( $batch_times ),
			'batch_times_ms' => $batch_times,
			'elapsed_ms' => round( ( microtime( true ) - $started ) * 1000, 2 ),
			'error_count' => count( array_filter( $package_results, 'is_wp_error' ) ),
		) );

		return $package_results;

	}


	/**
	 * Map both response shapes to the calculator's rate format.
	 *
	 * @param Array $body
	 * @param Array $api_args
	 * @param Boolean $quick
	 *
	 * @return Array
	 */
	protected function normalize_rates( $body, $api_args = array(), $quick = false ) {

		$data = array();
		$requested_package_type = $api_args['package_code'] ?? '';
		$allowed_package_types	= array_filter( array( 'package', $requested_package_type ) );

		foreach( $body as $rate ) {

			if( ! is_array( $rate ) || empty( $rate['service_code'] ) || empty( $rate['carrier_id'] ) || ! isset( $rate['shipping_amount']['amount'] ) ) {
				continue;
			}

			if( ! empty( $rate['error_messages'] ) || ! is_numeric( $rate['shipping_amount']['amount'] ) || $rate['shipping_amount']['amount'] <= 0 ) {
				continue;
			}

			if(
				! empty( $requested_package_type )
				&& ! empty( $rate['package_type'] )
				&& ! in_array( $rate['package_type'], $allowed_package_types, true )
			) {
				continue;
			}

			$est = array(
				'name' => $rate['service_type'] ?? $rate['service_code'],
				'code' => $rate['service_code'],
				'cost' => $rate['shipping_amount']['amount'],
				'currency' => $rate['shipping_amount']['currency'] ?? '',
				'carrier_id' => $rate['carrier_id'],
				'carrier_code' => $rate['carrier_code'] ?? '',
				'carrier_nickname' => $rate['carrier_nickname'] ?? '',
				'carrier_friendly_name' => $rate['carrier_friendly_name'] ?? '',
				'carrier_name' => $rate['carrier_friendly_name'] ?? $rate['carrier_code'] ?? '',
				'other_costs' => array(),
			);
			if( ! empty( $rate['other_amount']['amount'] ) ) {
				$est['other_costs']['service_other'] = $rate['other_amount'];
			}

			if( $quick ) {
				foreach( array( 'insurance_amount', 'confirmation_amount' ) as $charge ) {
					if( ! empty( $rate[ $charge ]['amount'] ) ) {
						$est['other_costs'][ $charge ] = $rate[ $charge ];
					}
				}
			}
			$data[] = $est;
		}

		return $data;

	}


	/**
	 * Return a single warehouse as a flat array of key value pairs.
	 *
	 * @param String $warehouse_id - Shipstation specific reference code.
	 *
	 * @return Array|WP_Error
	 */
	public function get_warehouse( $warehouse_id ) {

		$warehouses = $this->get_warehouses();
		if( is_wp_error( $warehouses ) || empty( $warehouses ) ) {
			return $warehouses;
		}

		return ( isset( $warehouses[ $warehouse_id ] ) ) ? $warehouses[ $warehouse_id ] : array();

	}


	/**
	 * Return an array of Warehouses.
	 *
	 * @link https://docs.shipstation.com/openapi/warehouses/list_warehouses
	 *
	 * @return Array|WP_Error
	 */
	public function get_warehouses() {

		$trans_key  = $this->prefix_key( 'warehouses' );
		$warehouses = get_transient( $trans_key );

		if( false === $warehouses || ! $this->cache ) {

			$warehouses = array();
			$body = $this->make_request( 'get', 'warehouses' );

			// Return Early - API Request error - see logs.
			if( is_wp_error( $body ) ) {
				return $body;
			}

			// Return Early - No Warehouses to work with.
			if( ! empty( $body['warehouses'] ) ) {

				// We do need most the Warehouse data, but not all.
				foreach( $body['warehouses'] as $warehouse_data ) {

					$warehouse = array_intersect_key( $warehouse_data, array_flip( array(
						'warehouse_id',
						'is_default',
						'name',
						'origin_address',
						'return_address',
					) ) );

					if( $warehouse['is_default'] ) {
						$warehouse['name'] .= ' (' . esc_html__( 'ShipStation Default', 'live-rates-for-shipstation' ) . ')';
					}

					$warehouses[ $warehouse['warehouse_id'] ] = $warehouse;

				}
			}

			// Cache Warehouse data.
			set_transient( $trans_key, $warehouses, $this->cache_time );

		}

		return ( ! empty( $warehouses ) ) ? $warehouses : array();

	}


	/**
	 * Return a single package by ID.
	 *
	 * @param String $package_id - Shipstation specific reference code.
	 *
	 * @return Array|WP_Error
	 */
	public function get_package( $package_id ) {

		$packages = $this->get_packages();
		if( is_wp_error( $packages ) || empty( $packages ) ) {
			return $packages;
		}

		return ( isset( $packages[ $package_id ] ) ) ? $packages[ $package_id ] : array();

	}


	/**
	 * Return an array of Packages
	 *
	 * @link https://docs.shipstation.com/openapi/package_types/list_package_types
	 *
	 * @return Array|WP_Error
	 */
	public function get_packages() {

		$trans_key  = $this->prefix_key( 'packages' );
		$packages = get_transient( $trans_key );

		if( empty( $packages ) || ! $this->cache ) {

			$body = $this->make_request( 'get', 'packages' );

			// Return Early - API Request error - see logs.
			if( is_wp_error( $body ) ) {
				return $body;
			}

			// Return Early - No Custom Packages to work with.
			if( empty( $body['packages'] ) ) {
				return array();
			}

			// We do need most the Package data, just id, name, dimensions - ezpz.
			$packages = array();
			foreach( $body['packages'] as $package_data ) {

				$package = array_intersect_key( $package_data, array_flip( array(
					'package_id',
					'name',
					'dimensions',
				) ) );

				$packages[ $package['package_id'] ] = $package;

			}

			// Cache Warehouse data.
			if( ! empty( $packages ) ) {
				set_transient( $trans_key, $packages, $this->cache_time );
			}
		}

		return $packages;

	}


	/**
	 * Purchase a shipping label by a carrier.
	 *
	 * @link https://docs.shipstation.com/openapi/labels/create_label
	 *
	 * @param Array $api_args - See ShipStation API docs for required fields.
	 * @param Boolean $test_label - Whether or not to create a test label.
	 *
	 * @return Array|WP_Error
	 */
	public function purchase_shipping_label( $api_args, $test_label = false ) {

		if( $test_label ) $api_args['test_label'] = true;
		$body = $this->make_request( 'post', 'labels', $api_args );

		// Return Early - API Request error - see logs.
		if( is_wp_error( $body ) ) {
			return $body;
		}

		$data = array();

		return $data;

	}


	/**
	 * Create Shipments from given WC_Orders.
	 *
	 * @param Array $wc_orders - Array of WC_Order objects.
	 *
	 * @return Array|WP_Error
	 */
	public function shipment_args_from_wc_orders( $wc_orders ) {

		$data = array();
		if( empty( $wc_orders ) ) {
			return $data;
		}

		$shipments = array();
		foreach( (array)$wc_orders as $wc_order ) {

			// Skip
			if( ! is_a( $wc_order, 'WC_Order' ) ) continue;

			$shipstation_order_arr = $wc_order->get_meta( '_shipstation_order', true );

			// Skip - No ShipStation Order data to work with.
			if( empty( $shipstation_order_arr ) ) continue;

			$order_items     = $wc_order->get_items();
			$order_item_ship = $wc_order->get_items( 'shipping' );
			$shipmentItem = ( ! empty( $order_item_ship ) ) ? $order_item_ship[ array_key_first( $order_item_ship ) ] : null;

			// Return Early - No shipping item found.
			if( null === $shipmentItem ) {
				return new \WP_Error( 400, esc_html__( 'No shipping item found in order.', 'live-rates-for-shipstation' ) );
			}

			// Shipment args I'll eventually need
			$others = array(
				'hold_until_date'	=> 'Y-m-d UTC',	// ShipStation will hold the shipment until this date. Maybe leave blank, but could impact preorder items?
				'ship_by_date'		=> 'Y-m-d UTC', // Purely informational - useful for store owners collecting additional data.
				'ship_date'			=> 'Y-m-d UTC', // The date the shipment is actually shipped. Defaults to current date.
				'requested_shipment_service' => 'carrier_service_code', // ex. ups_ground
				'warehouse_id'		=> 'se-*', // ShipStation warehouse association: WC_Order Label Override > Shipping Zone > Global. We can skip ship_from if we have this.
				'return_to'			=> array(), // Return to address info - need settings for this.
				'advanced_options'	=> array(), // Advanced options - might need settings for this.
			);

			// Default ShipStation Shipment Array
			$shipment = array(
				'external_order_id' => $wc_order->get_id(),
				'order_source_code'=> 'woocommerce',
				'carrier_id'        => $shipmentItem->get_meta( '_iqlrss_carrier_id', true ),
				'service_code'      => $shipmentItem->get_meta( '_iqlrss_service_code', true ),
				'shipping_paid'     => array(
					'currency'  => $wc_order->get_currency(),
					'amount'    => $wc_order->get_shipping_total(),
				),
				'ship_from' => array(
					'name'      => get_option( 'woocommerce_email_from_name' ),
					'phone'     => '000-000-0000', // Phone Number is required.
					'email'     => get_option( 'woocommerce_email_from_address' ),
					'company'   => get_bloginfo( 'name' ),
					'address_line1' => WC()->countries->get_base_address(),
					'address_line2' => WC()->countries->get_base_address_2(),
					'city_locality' => WC()->countries->get_base_city(),
					'state_province'=> WC()->countries->get_base_state(),
					'postal_code'   => WC()->countries->get_base_postcode(),
					'country_code'  => WC()->countries->get_base_country(),
					'address_residential_indicator' => 'unknown',
				),
				'ship_to' => array(
					'name'      => $wc_order->get_formatted_shipping_full_name(),
					'phone'     => ( ! empty( $wc_order->get_shipping_phone() ) ) ? $wc_order->get_shipping_phone() : '000-000-0000',
					'email'     => $wc_order->get_billing_email(),
					'company'   => $wc_order->get_shipping_company(),
					'address_line1' => $wc_order->get_shipping_address_1(),
					'address_line2' => $wc_order->get_shipping_address_2(),
					'city_locality' => $wc_order->get_shipping_city(),
					'state_province'=> $wc_order->get_shipping_state(),
					'postal_code'   => $wc_order->get_shipping_postcode(),
					'country_code'  => $wc_order->get_shipping_country(),
					'address_residential_indicator' => 'unknown',
				),
				'items'     => array(),
				'packages'  => array(),
			);

			// Add Packages
			// $packages = $shipmentItem->get_meta( 'boxes', true );
			// if( ! empty( $packages ) && is_array( $packages ) ) {
			// 	foreach( $packages as $package ) {

			// 		$shipment['packages'][] = array(
			// 			'package_code'  => $ship_package['packageCode'],
			// 			'package_name'  => $ship_package['packageName'],
			// 			'weight'        => array(
			// 				'value' => $ship_package['weight']['value'],
			// 				'unit'  => $ship_package['weight']['unit'],
			// 			),
			// 			'dimensions' => array(
			// 				'length'	=> $ship_package['dimensions']['length'],
			// 				'width'		=> $ship_package['dimensions']['width'],
			// 				'height'	=> $ship_package['dimensions']['height'],
			// 				'unit'		=> $ship_package['dimensions']['unit'],
			// 			),
			// 		);

			// 	}
			// }

			// Add Order Items
			foreach( $shipstation_order_arr['items'] as $ship_item ) {

				// Skip any items that don't exist in our orders
				if( ! isset( $order_items[ $ship_item['lineItemKey'] ] ) ) continue;

				$wc_order_item = $order_items[ $ship_item['lineItemKey'] ];
				$shipment['items'][] = array(
					'external_order_id'     => $wc_order->get_id(),
					'external_order_item_id'=> $ship_item['lineItemKey'],
					'order_source_code'     => 'woocommerce',
					'name'                  => $ship_item['name'],
					'sku'                   => $ship_item['sku'],
					'quantity'              => $ship_item['quantity'],
					'image_url'             => $ship_item['imageUrl'],
					'unit_price'            => $wc_order_item->get_product()->get_price(),
					'weight'                => array(
						'value' => $wc_order_item->get_product()->get_weight(),
						'unit'  => $this->convert_unit_term( get_option( 'woocommerce_weight_unit', 'lbs' ) ),
					),
				);

				$shipment['packages'][] = array(
					'package_code'  => 'package',
					'package_name'  => 'Foo Bar',
					'weight'        => array(
						'value' => $wc_order_item->get_product()->get_weight(),
						'unit'  => $this->convert_unit_term( get_option( 'woocommerce_weight_unit', 'lbs' ) ),
					),
					'dimensions' => array(
						'length'	=> round( wc_get_dimension( $wc_order_item->get_product()->get_length(), get_option( 'woocommerce_dimension_unit', 'in' ) ), 2 ),
						'width'		=> round( wc_get_dimension( $wc_order_item->get_product()->get_width(), get_option( 'woocommerce_dimension_unit', 'in' ) ), 2 ),
						'height'	=> round( wc_get_dimension( $wc_order_item->get_product()->get_height(), get_option( 'woocommerce_dimension_unit', 'in' ) ), 2 ),
						'unit'		=> $this->convert_unit_term( get_option( 'woocommerce_dimension_unit', 'in' ) ),
					),
					'products' => array( array(
						'description'   => $wc_order_item->get_product()->get_name(),
						'sku'           => $ship_item['sku'],
						'quantity'      => $ship_item['quantity'],
						'product_url'   => get_permalink( $wc_order_item->get_product()->get_id() ),
						'value'         => array(
							'currency'  => $wc_order->get_currency(),
							'amount'    => $wc_order_item->get_product()->get_price(),
						),
						'weight' => array(
							'value' => $wc_order_item->get_product()->get_weight(),
							'unit'  => $this->convert_unit_term( get_option( 'woocommerce_weight_unit', 'lbs' ) ),
						),
						'unit_of_measure' => get_option( 'woocommerce_dimension_unit', 'in' ),
					) ),
				);
			}

			$shipments[] = $shipment;

		}

	}



	/**------------------------------------------------------------------------------------------------ **/
	/** :: Helper Methods :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Convert a WooCommerce unit term to a
	 * ShipStation unit term.
	 *
	 * @param String $unit
	 *
	 * @return String $term
	 */
	public function convert_unit_term( $unit ) {

		$known = array(
			'kg'	=> 'kilogram',
			'g'		=> 'gram',
			'lbs'	=> 'pound',
			'oz'	=> 'ounce',
			'cm'	=> 'centimeter',
			'in'	=> 'inch',
		);

		return ( isset( $known[ $unit ] ) ) ? $known[ $unit ] : $unit;

	}


	/**
	 * Make an API Request
	 *
	 * @param String $method
	 * @param String $endpoint
	 * @param Array $args
	 *
	 * @return Array|WP_Error $response
	 */
	protected function make_request( $method, $endpoint, $args = array() ) {

		$error = $this->request_error();
		if( $error ) {
			return $this->log( $error, 'warning' );
		}

		$endpoint_url = $this->get_endpoint_url( $endpoint );
		$callback = ( 'post' === $method ) ? 'wp_remote_post' : 'wp_remote_get';
		$req_args = $this->request_args( 'post' === $method ? $args : null );

		if( 'get' === $method && ! empty( $args ) ) {
			$endpoint_url = add_query_arg( $args, $endpoint_url );
		}

		$request = call_user_func( $callback, esc_url( $endpoint_url ), $req_args );
		return $this->parse_response( $request, $endpoint, $args );

	}


	/**
	 * Return request options shared by the WordPress and concurrent transports.
	 *
	 * @param Array|null $args
	 *
	 * @return Array
	 */
	protected function request_args( $args = null ) {

		$request = array(
			'timeout'		=> 20,
			'httpversion'	=> '1.1',
			'redirection'	=> 0,
			'headers'		=> array( 'API-Key' => $this->key, 'Content-Type' => 'application/json' ),
		);

		if( null !== $args ) {
			$request['body'] = wp_json_encode( $args );
		}

		return $request;

	}


	/**
	 * Return an error when requests should stop before another batch.
	 *
	 * @return WP_Error|null
	 */
	protected function request_error() {

		if( empty( $this->key ) ) {
			return new \WP_Error( 401, esc_html__( 'No ShipStation REST API Key found.', 'live-rates-for-shipstation' ) );
		}

		$until = (int)get_transient( $this->backoff_key() );
		if( $until > time() ) {
			return new \WP_Error( 429, esc_html__( 'ShipStation rate limit reached. Please try again shortly.', 'live-rates-for-shipstation' ), array( 'status' => 429, 'retry_after' => $until - time() ) );
		}

		return null;

	}


	/**
	 * Return the transient key for this API key's request backoff.
	 *
	 * @return String
	 */
	protected function backoff_key() {
		return 'iqlrss_backoff_' . md5( (string)$this->key );
	}


	/**
	 * Decode responses consistently, including concurrent transport failures.
	 *
	 * @param Array|WP_Error $request
	 * @param String $endpoint
	 * @param Array $args
	 *
	 * @return Array|WP_Error
	 */
	protected function parse_response( $request, $endpoint, $args ) {

		if( is_wp_error( $request ) ) {
			return $this->log( $request, 'error' );
		}

		$code	= (int)wp_remote_retrieve_response_code( $request );
		$body	= json_decode( wp_remote_retrieve_body( $request ), true );

		if( 429 === $code ) {

			$retry   = wp_remote_retrieve_header( $request, 'retry-after' );
			$seconds = is_numeric( $retry ) ? (int)$retry : ( strtotime( (string)$retry ) - time() );
			$seconds = max( 1, $seconds > 0 ? $seconds : 60 );
			$until   = max( time() + $seconds, (int)get_transient( $this->backoff_key() ) );

			set_transient( $this->backoff_key(), $until, $until - time() );
			return $this->log( new \WP_Error( 429, esc_html__( 'ShipStation rate limit reached. Please try again shortly.', 'live-rates-for-shipstation' ), array( 'status' => 429, 'retry_after' => $until - time() ) ), 'warning' );
		}

		/**
		 * Carrier throttling can be embedded in a successful HTTP response.
		 * Keep any successful rates, but do not immediately retry the failures.
		 */
		foreach( (array)( $body['rate_response']['errors'] ?? array() ) as $error ) {
			$error_code = strtolower( (string)( $error['error_code'] ?? '' ) );
			if( false !== strpos( $error_code, 'rate_limit' ) || false !== strpos( $error_code, 'throttl' ) ) {
				$until = max( time() + 60, (int)get_transient( $this->backoff_key() ) );
				set_transient( $this->backoff_key(), $until, $until - time() );

				if( empty( $body['rate_response']['rates'] ) ) {
					return $this->request_error();
				}

				break;
			}
		}

		if( 200 !== $code || ! is_array( $body ) ) {

			$err_code	= $code;
			$err_msg	= esc_html__( 'Error encountered during request.', 'live-rates-for-shipstation' );

			if( ! empty( $body['errors'] ) && is_array( $body['errors'] ) ) {

				$error    = reset( $body['errors'] );
				$err_code = ! empty( $error['error_code'] ) && 'unspecified' !== $error['error_code'] ? $error['error_code'] : $err_code;
				$err_msg  = $error['message'] ?? $err_msg;

				if( 'unauthorized' === $err_code ) {
					$err_msg .= ' ' . esc_html__( '(API Key may be invalid)', 'live-rates-for-shipstation' );
				}
			}

			return $this->log( new \WP_Error( $err_code ?: 'iqlrss_invalid_response', $err_msg, array(
				'status' => $code,
				'fallback' => in_array( $code, array( 400, 404, 422 ), true ),
			) ), 'error' );
		}

		/* translators: %s is the API endpoint (example: rates/estimate). */
		$this->log( sprintf( esc_html__( 'ShipStation API Request to %s', 'live-rates-for-shipstation' ), $endpoint ), 'info', array(
			'args' => $args,
			'code' => $code,
			'response' => $body,
		) );

		return $body;

	}


	/**
	 * Return a ShipStation API Endpoint URL
	 *
	 * @param String $endpoint
	 *
	 * @return String $url
	 */
	protected function get_endpoint_url( $endpoint ) {
		return sprintf( '%s/v2/%s/',
			'https://api.shipstation.com',
			$endpoint
		);
	}


	/**
	 * Prefix a string with the plugin slug.
	 *
	 * @param String $key
	 * @param String $sep
	 *
	 * @return String
	 */
	protected function prefix_key( $key, $sep = '_' ) {
		return sprintf( '%s%s%s',
			$this->prefix, // Plugin slug
			preg_replace( '/[^-_]/', '', $sep ),
			$key
		);
	}

}
