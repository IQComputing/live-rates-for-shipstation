<?php
/**
 * Calculate Shipping based on...
 * Cart Data
 * or Array of Product IDs
 * or Array of WC_Products
 *
 * This can be used with or without a Shipping Method.
 * See the constructor arguments to see arguments that
 * you can either override, or help create a mock cart.
 *
 * get_rates() to run setup and returns rates.
 *
 * :: Construct
 * :: Base API Request Args
 * :: Packing / Packages
 * :: Run API Requests
 * :: Return Rates
 * :: Utility
 */
namespace IQLRSS\Core\Classes;
use IQLRSS\Core\Traits;

if( ! defined( 'ABSPATH' ) ) {
	return;
}

class Shipping_Calculator {

    /**
	 * Inherit logger traits
	 */
	use Traits\Logger;


    /**
     * Calculator datatype: cart|products
     *
     * @var String
     */
    protected $datatype;


    /**
     * Array of args to augment object.
     *
     * @var Array - See __construct
     */
    protected $args = array();


    /**
     * Array of API Requests.
     *
     * @var Array
     */
    protected $requests = array(
        'base'  => array(),
        'reqs'  => array(),
    );


    /**
     * Array of packed products.
     *
     * @var Array
     */
    protected $packed = array();


    /**
     * Array of processed, probably finalized rates.
     *
     * @var Array
     */
    protected $rates = array();


    /**
     * Array of cart_contents.
     *
     * @var Array
     */
    protected $cart = array();


    /**
     * Cart extras without contents or rates.
     *
     * @var Array
     */
    protected $cart_extras = array();


    /**
     * Shipping Method Object
     *
     * @var WC_Shipping_Method
     */
    protected $method = null;


    /**
     * Set the data we need for calculations.
     *
     * @param Array $dataset - Cart Contents or an Array of Products.
     * @param Array $args - Array(
     *      'shipping_method' => WC_Shipping_Method
     *      'instance_id'=> WC_Shipping_Zone ID
     *      'weight_unit'=> 'Store Weight Unit String'
     *      'dim_unit'   => 'Store Dimensions Unit String'
     *      'cart'       => array( 'quantity' => 2 ) WC_Cart item defaults applied to every product. Quantity defaults to 1.
     *      'items'      => array() Product-specific WC_Cart item values override the global defaults.
     *          product_id => array(
     *              'quantity' => 1,
     *          )
     *      ),
     *      'customboxes' => array(),
     *      'minweight'   => '',
     *      'packing_sub' => 'weightonly',
     * )
     */
    public function __construct( $dataset, $args = array() ) {

        $this->process_args( $args );
        $this->determine_dataset( $dataset );

    }


    /**
     * Return an argument value.
     * 'shipping_method' - Returns the Shipping Method.
     * 'ssopt.$key' - Returns a ShipStation option value.
     *
     * @param String $key
     * @param Mixed $default
     *
     * @return Mixed
     */
    public function get( $key, $default = '' ) {

        // Return Only.
        switch( $key ) {
            case 'cart'             : return ( ! empty( $this->cart ) ) ? $this->cart : $default;
            case 'args'             : return ( ! empty( $this->args ) ) ? $this->args : $default;
            case 'shipping_method'  : return ( ! empty( $this->method ) ) ? $this->method : $default;
            case 'services_enabled' :

                // Return Early - No Shipping Method
                if( empty( $this->method ) ) return $default;

                $enabled  = array();
                $services = $this->get( 'services', array() );

                foreach( $services as $c => $sa ) {
                    foreach( $sa as $sk => $s ) {
                        if( ! isset( $s['enabled'] ) || ! $s['enabled'] ) continue;
                        $enabled[ $c ][ $sk ] = $s;
                    }
                }

                return ( ! empty( $enabled ) ) ? $enabled : $default;

            // Specific arg
            case isset( $this->args[ $key ] ): return $this->args[ $key ];
            case isset( $this->cart_extras[ $key ] ): return $this->cart_extras[ $key ];

            // ShipStation Option
            case ( false !== strpos( $key, 'ssopt.' ) ): return \IQLRSS\Driver::get_ss_opt( str_replace( 'ssopt.', '', $key ), $default );
        }

        // Shipping Method if it exists, otherwise default.
        return ( $this->method ) ? $this->method->get_option( $key, $default ) : $default;

    }



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Construct :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Process and set the calculator args.
     * Set the Shipping Method if it exists
     * and remove it from args to save on [debug] space.
     *
     * @param Array $args
     *
     * @return void
     */
    protected function process_args( $args ) {

        // Maybe set the shipping method object.
        if( isset( $args['shipping_method'] ) && is_a( $args['shipping_method'], 'WC_Shipping_Method' ) ) {
            $this->method = $args['shipping_method'];
        } else if( isset( $args['instance_id'] ) ) {
            $this->method = \WC_Shipping_Zones::get_shipping_method( $args['instance_id'] );
        }

        $args = array_diff_key( $args, array(
            'shipping_method' => '',
            'instance_id'     => '',
        ) );

        $this->args = array_merge( array(
            'weight_unit'   => get_option( 'woocommerce_weight_unit', '' ),
            'dim_unit'      => get_option( 'woocommerce_dimension_unit', '' ),
            'cart'          => array(),
            'items'         => array(),
        ), (array)$args );

    }


    /**
     * Determine the calculator type by given dataset.
     * Associate the cart contents.
     * Otherwise, get the product objects.
     *
     * @param Array $dataset
     *
     * @return void
     */
    protected function determine_dataset( $dataset ) {

        // Return Early - Not an Array
        if( ! is_array( $dataset ) ) return;

        // Return Early - Dataset is a full Cart Array (probably)
        if( is_array( $dataset ) && isset( $dataset['contents'], $dataset['destination'] ) ) {

            $this->datatype     = 'cart';
            $this->cart         = $dataset['contents'];
            $this->cart_extras  = array_diff_key( $dataset, array(
                'contents'  => array(),
                'rates'     => array(),
            ) );
            return; //!

        }

        // Dataset is [hopefully] an Array of Products.
        $this->datatype = 'products';
        $dataval    = reset( $dataset );
        $products   = array();

        // Array of Product IDs.
        if( is_numeric( $dataval ) ) {

            $products = wc_get_products( array(
                'include' => array_map( 'absint', $dataset ),
            ) );

        // Array of WC_Products.
        } else if( is_a( $dataval, '\WC_Product' ) ) {
            $products = array_filter( $dataset, fn( $obj ) => is_a( $obj, '\WC_Product' ) );
        }

        // Build synthetic cart items from global defaults and per-product overrides.
        $global_item = ( isset( $this->args['cart'] ) && is_array( $this->args['cart'] ) ) ? $this->args['cart'] : array();
        $items       = (array)$this->get( 'items', array() );

        if( ! empty( $products ) ) {
            foreach( $products as $product ) {

                $product_id = $product->get_id();
                $item = $items[ $product_id ] ?? array();

                // Maintain compatibility with scalar quantity overrides.
                if( ! is_array( $item ) ) {
                    $item = array( 'quantity' => $item );
                }

                $cart_item = array_merge( array( 'quantity' => 1 ), $global_item, $item );
                $cart_item['quantity'] = ( is_numeric( $cart_item['quantity'] ) && $cart_item['quantity'] > 0 ) ? (int)$cart_item['quantity'] : 1;
                $cart_item['data'] = $product;

                $this->cart[ $product_id ] = $cart_item;
            }
        }

    }



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Base API Request Args :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Setup Array of API requests.
     * This will bring in warehouses and
     * any other globals or defaults.
     *
     * @return void
     */
    public function setup_base() {

        $to_arr   = $this->get_ship_to();
        $from_arr = $this->get_ship_from();

        // Log - Did not have all the necessary fields to run an API request on. This may trigger often on cart, so skip it.
        if( empty( $to_arr['to_country_code'] ) || empty( $to_arr['to_postal_code'] ) ) {
            $this->log( esc_html__( 'Request missing a To Country Code and/or To Postal Code.', 'live-rates-for-shipstation' ), 'error' );

        // Log - Did not have all the necessary fields to run an API request on.
        } else if( empty( $from_arr['from_country_code'] ) || 'WCBaseUnknown' === $from_arr['from_country_code'] || empty( $from_arr['from_postal_code'] ) || 'WCBasePostcode' === $from_arr['from_postal_code'] ) {
			$this->log( esc_html__( 'Request missing a From Country Code and/or From Postal Code.', 'live-rates-for-shipstation' ), 'error' );
		}

        $this->requests['base'] = array_merge(
            $to_arr,
            $from_arr,
            array( 'address_residential_indicator' => $this->get_destination_address_type() ),
        );

    }


    /**
     * Return the configured ShipStation destination address type.
     * Shipping Zone settings override the global integration setting.
     *
     * @return String
     */
    protected function get_destination_address_type() {

        $global = $this->get( 'ssopt.destination_address_type', 'unknown' );
        $type   = $this->get( 'destination_address_type', '' );
        $type   = ( '' === $type ) ? $global : $type;

        return in_array( $type, array( 'unknown', 'yes', 'no' ), true ) ? $type : 'unknown';

    }


    /**
     * Return an array of where to ship to.
     *
     * @return Array(
     *   'to_country_code' => '',
     *   'to_postal_code' => '',
     *   'to_city_locality' => '',
     *   'to_state_province' => '',
     * )
     */
    public function get_ship_to() {

        // 'destination' may come from WC_Cart data
        // 'to' may come from instance $args
        $to = $this->get( 'to', $this->get( 'destination', array() ) );
        $to_arr = array_map( 'trim', array(
            'to_country_code'	=> ( isset( $to['country'] ) )  ? $to['country']  : '',
            'to_postal_code'	=> ( isset( $to['postcode'] ) ) ? $to['postcode'] : '',
            'to_city_locality'	=> ( isset( $to['city'] ) )     ? $to['city']     : '',
            'to_state_province'	=> ( isset( $to['state'] ) )    ? $to['state']    : '',
        ) );

        // US Territories should be treated as States for API purposes.
        $ust_countries = $this->get_usterritory_countries();
        if( in_array( strtoupper( $to_arr['to_country_code'] ), $ust_countries ) ) {
            $to_arr['to_state_province'] = $to_arr['to_country_code'];
            $to_arr['to_country_code']   = 'US';
        }

        // Maybe a country where postcodes are not required.
        $pce_countries = $this->get_postcode_exempt_countries();
        if( in_array( strtoupper( $to_arr['to_country_code'] ), $pce_countries ) ) {
            $to_arr['to_postal_code'] = '00000';
        }

        return $to_arr;

    }


    /**
     * Return an array of where to ship from.
     * This will also check against global warehouse.
     * Then it will check against Zone warehouse.
     *
     * Zone > Global > WooCommer Store
     *
     * @return Array(
     *   'from_country_code' => '',
     *   'from_postal_code' => '',
     *   'from_city_locality' => '',
     *   'from_state_province' => '',
     * )
     */
    public function get_ship_from() {

        // 'from' come from instance $args
        $from = $this->get( 'from', array() );
        $from_arr = array_map( 'trim', array(
            'from_country_code'	 => ( isset( $from['country'] ) )  ? $from['country']  : WC()->countries->get_base_country(),
            'from_postal_code'	 => ( isset( $from['postcode'] ) ) ? $from['postcode'] : WC()->countries->get_base_postcode(),
            'from_city_locality' => ( isset( $from['city'] ) )     ? $from['city']     : WC()->countries->get_base_city(),
            'from_state_province'=> ( isset( $from['state'] ) )    ? $from['state']    : WC()->countries->get_base_state(),
        ) );

        // Maybe a country where postcodes are not required.
        $countries = $this->get_postcode_exempt_countries();
        if( in_array( strtoupper( $from_arr['from_country_code'] ), $countries ) ) {
            $from_arr['from_postal_code'] = '00000';
        }

        // Maybe a warehouse?
        $warehouse = $this->get_apival( 'warehouse', array() );
        if( ! empty( $warehouse ) && is_array( $warehouse ) && count( array_intersect_key( $from_arr, $warehouse ) ) <= 3 ) {
            $this->log( esc_html__( 'Warehosue found, but was missing a required API parameter.', 'live-rates-for-shipstation' ), 'warning', array(
                'warehouse' => $warehouse,
            ) );
        } else if( ! empty( $warehouse ) && is_array( $warehouse ) ) {
            $from_arr = $warehouse;
        }

        return $from_arr;

    }



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Packing / Packages :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Pack items into the custom packages.
     *
     * @return void
     */
    public function setup_packages() {

        // Call the packing method
		$requests = array();
        $packtype = $this->get( 'packing', 'individual' );
        switch( $packtype ) {
            case 'individual'   : $requests = $this->get_requestsby_individual(); break;
            case 'onebox'       : $requests = $this->get_requestsby_onebox(); break;
            case 'wc-box-packer': $requests = $this->get_requestsby_wc_box_packer(); break;
        }


        /**
		 * Allow filtering the packages before requesting estimates.
		 *
		 * The returned array should follow this format:
		 * Multi-dimensional Array
		 *
		 * $requests = Array( Array(
		 * ~ Required Fields:
		 * 		'_name' => '$productID|$productName', - This format makes it easy to show the Shop Manager what's packed into the box.
         *      'quantity' => 1,
		 * 		'dimensions' => array(
		 * 			'length => 123,
		 * 			'width' => 123,
		 * 			'height' => 123,
		 * 			'unit' => 'in', - ShipStation expects a specific string. See \IQLRSS\Core\Api\Shipstation::convert_unit_term( $unit )
		 * 		),
		 * 		'weight' => array(
		 * 			'value' => 123,
		 * 			'unit' => 'pound',  - ShipStation expects a specific string. See \IQLRSS\Core\Api\Shipstation::convert_unit_term( $unit )
		 * 		),
		 *
		 * ~ Entirely optional, but the system will try to read them if available.
		 * 		'packed' => Array( '$productID|$productName', '$productID|$productName' ),
		 *		'price'	 => 123,
		 *		'nickname' => 'String' - Displayed to the Shop Owner on the Edit Order page.
		 *		'box_weight' => 123,
		 *		'box_max_weight'=> 123,
		 *		'package_code' => 'ups_ground',
		 *		'carrier_code' => 'ups', - Carrier Code should match what ShipStation expects. I.E. fedex_walleted. This is to group packages with carriers for discounts.
		 * ) )
		 *
		 * @hook filter
		 *
		 * @param Array $requests - Array of Package dimensions that the API will use to get rates on. Multidimensional Array.
         * @param Array $cart - Array of cart_contents (or a mock of). Always check isset().
		 * @param Array $packtype - The packaging type used.
		 * @param \IQLRSS\Core\Classes\Shipping_Calculator $this
		 *
		 * @return Array $settings
		 */
		$filtered_requests = apply_filters( 'iqlrss/shipping/packages', $requests, $this->cart, $packtype, $this );

        // Return Early - No packed items?
        if( empty( $filtered_requests ) ) return;

        // IF the hash doesn't match what was given to the filter, note it in the logs so the store owner will know.
		if( $filtered_requests !== $requests ) {
			$this->log( esc_html__( 'The Shipping packages were modified by a 3rd party using the `iqlrss/shipping/packages` filter hook.', 'live-rates-for-shipstation' ), 'notice' );
		}

        $this->packed = $filtered_requests;

    }


    /**
	 * Return an array of API requests for individual products.
	 *
	 * @return Array $requests
	 */
	public function get_requestsby_individual() {

		$requests = array();
        $products = $this->get_products();
        $default_weight = $this->get( 'minweight', '' );

        foreach( $products as $carthash => $product ) {

			// Continue - No shipping needed for product.
			if( ! $product->needs_shipping() ) continue;

			$request = array(
				'_name' => sprintf( '%s|%s',
					$product->get_id(),
					$product->get_name(),
				),
				'weight' => ( ! empty( $product->get_weight() ) ) ? $product->get_weight() : $default_weight,
                'quantity' => $this->get_cartitem_val( $carthash, 'quantity', 1 ),
			);
			$physicals = array_filter( array(
				'length'	=> $product->get_length(),
				'width'		=> $product->get_width(),
				'height'	=> $product->get_height(),
			) );

			// Return Early - Weight is a minimum, but report back all missing dimensions.
			if( empty( $request['weight'] ) ) {
				$this->log( sprintf(

					/* translators: %1$d is the Product ID. %2$s is the Product Dimensions separated by a comma. */
					esc_html__( 'Product ID #%1$d missing (%2$s) dimensions. Weight is a minimum requirement. Shipping calculations terminated.', 'live-rates-for-shipstation' ),
					$product->get_id(),
					implode( ', ',
                        array_diff_key( array(
                            'length'	=> 'length',
                            'width'		=> 'width',
                            'height'	=> 'height',
                            'weight'	=> 'weight',
					    ), array_filter( $physicals + array( 'weight' => $request['weight'] ) ) )
                    )
				), 'error' );

				return array();
			}

			// Set rate request dimensions.
			sort( $physicals );
			if( 3 == count( $physicals ) ) {
				$request['dimensions'] = array(
					'length'	=> round( wc_get_dimension( $physicals[2], $this->get( 'dim_unit' ) ), 2 ),
					'width'		=> round( wc_get_dimension( $physicals[1], $this->get( 'dim_unit' ) ), 2 ),
					'height'	=> round( wc_get_dimension( $physicals[0], $this->get( 'dim_unit' ) ), 2 ),
					'unit'		=> $this->api()->convert_unit_term( $this->get( 'dim_unit' ) ),
				);
			}

			// Set rate request weight.
			if( ! empty( $request['weight'] ) ) {
				$request['weight'] = array(
					'value' => (float)round( wc_get_weight( $request['weight'], $this->get( 'weight_unit' ) ), 2 ),
					'unit'	=> $this->api()->convert_unit_term( $this->get( 'weight_unit' ) ),
				);
			}

			$requests[ $carthash ] = $request;

		}

		return $requests;

	}


	/**
	 * One Big Box
	 * Group all the products by weight and get rates by total weight.
	 *
	 * @return Array $requests
	 */
	public function get_requestsby_onebox() {

        $products       = $this->get_products();
		$default_weight = $this->get( 'minweight', 0 );
		$subtype 		= $this->get( 'packing_sub', 'weightonly' );
		$dimensions = array(
			'running' => array_combine( array( 'length', 'width', 'height', 'weight' ), array_fill( 0, 4, 0 ) ),
			'largest' => array_combine( array( 'length', 'width', 'height', 'weight' ), array_fill( 0, 4, 0 ) ),
		);

		foreach( $products as $carthash => $product ) {

			// Continue - No shipping needed for product.
			if( ! $product->needs_shipping() ) continue;

			$request = array(
				'_name' => sprintf( '%s|%s',
					$product->get_id(),
					$product->get_name(),
				),
				'weight' => ( ! empty( $product->get_weight() ) ) ? $product->get_weight() : $default_weight,
			);

			// Return Early - Missing minimum requirement: weight.
			if( empty( $request['weight'] ) ) {

				$this->log( sprintf(

					/* translators: %1$d is the Product ID. */
					esc_html__( 'Product ID #%1$d missing weight. Shipping Zone weight fallback could not be used. Shipping calculations terminated.', 'live-rates-for-shipstation' ),
					$product->get_id()
				), 'error' );

				return array();

			}

			$dimensions['running']['weight'] = $dimensions['running']['weight'] + ( floatval( $request['weight'] ) * $this->get_cartitem_val( $carthash, 'quantity', 1 ) );
			$dimensions['running']['height'] = $dimensions['running']['height'] + ( floatval( $product->get_height() ) * $this->get_cartitem_val( $carthash, 'quantity', 1 ) );
			$dimensions['largest'] = array(
				'length'	=> ( $dimensions['largest']['length'] < $product->get_length() ) ? $product->get_length() : $dimensions['largest']['length'],
				'width'		=> ( $dimensions['largest']['width'] < $product->get_width() )   ? $product->get_width()  : $dimensions['largest']['width'],
				'height'	=> ( $dimensions['largest']['height'] < $product->get_height() ) ? $product->get_height() : $dimensions['largest']['height'],
				'weight'	=> ( $dimensions['largest']['weight'] < $request['weight'] )     ? $request['weight']	  : $dimensions['largest']['weight'],
			);

		}

        $physicals = array(
			'length'	=> $dimensions['largest']['length'],
			'width'		=> $dimensions['largest']['width'],
			'height'	=> $dimensions['running']['height'],
			'weight'	=> $dimensions['running']['weight'],
		);

        // Return Early - Weight is required.
        if( empty( $physicals['weight'] ) ) {

            $this->log( sprintf(

				/* translators: %1$s is the Product Dimensions separated by a comma. */
				esc_html__( 'OneBox rate request missing (%1$s) dimensions. Weight is a minimum requirement. Shipping calculations terminated.', 'live-rates-for-shipstation' ),
				implode( ', ', array_diff_key( array(
					'length'	=> 'length',
					'width'		=> 'width',
					'height'	=> 'height',
					'weight'	=> 'weight',
				), $physicals ) )
			), 'error' );

			return array();
        }

        // Not weight only, ensure we have dimensions.
		if( 'weightonly' !== $subtype ) {

            // Log missing dimensions but fallback to weight only.
            if( ( count( array_filter( $physicals ) ) - 1 ) < 3 ) {
                $this->log( sprintf(

                    /* translators: %1$s is the Product Dimensions separated by a comma. */
                    esc_html__( 'OneBox rate request missing (%1$s) dimensions. Rate request falling back to Weight only.', 'live-rates-for-shipstation' ),
                    implode( ', ', array_diff_key( array(
                        'length'	=> 'length',
                        'width'		=> 'width',
                        'height'	=> 'height',
                        'weight'	=> 'weight',
                    ), array_filter( $physicals ) ) )
                ), 'warning' );

            // Return Early - We have dimensions to work with.
            } else {
                return array( array(
                    'quantity' => 1,
                    'weight' => array(
                        'unit'	=> $this->api()->convert_unit_term( $this->get( 'weight_unit' ) ),
                        'value' => (float)round( wc_get_weight( $physicals['weight'], $this->get( 'weight_unit' ) ), 2 ),
                    ),
                    'dimensions' => array(
                        'unit'		=> $this->api()->convert_unit_term( $this->get( 'dim_unit' ) ),

                        // Largest
                        'length'	=> round( wc_get_dimension( $physicals['length'], $this->get( 'dim_unit' ) ), 2 ),
                        'width'		=> round( wc_get_dimension( $physicals['width'], $this->get( 'dim_unit' ) ), 2 ),

                        // Running
                        'height'	=> round( wc_get_dimension( $physicals['height'], $this->get( 'dim_unit' ) ), 2 ),
                    ),
                ) );
            }

		}

        return array( array(
            'quantity' => 1,
            'weight' => array(
                'value' => (float)round( wc_get_weight( $physicals['weight'], $this->get( 'weight_unit' ) ), 2 ),
                'unit'	=> $this->api()->convert_unit_term( $this->get( 'weight_unit' ) ),
            ),
        ) );

	}


	/**
	 * Return an array of API requests for custom packed boxes.
	 * Shoutout to Mike Jolly & Co.
	 *
	 * @return Array $requests
	 */
	public function get_requestsby_wc_box_packer() {

		$requests 	    = array();
		$boxes 			= $this->get( 'customboxes', array() );
		$default_weight = $this->get( 'minweight', '' );

		/* Return Early - No custom boxes found. */
		if( empty( $boxes ) ) {
			$this->log( esc_html__( 'Custom Boxes selected, but no boxes found. Items packed individually.', 'live-rates-for-shipstation' ), 'warning' );
			return $this->get_requestsby_individual();
		}

        $wc_boxpack = new \IQLRSS\Core\WC_Box_Packer\WC_Boxpack();
		foreach( $boxes as $box ) {
			if( empty( $box['active'] ) ) continue;
			$wc_boxpack->add_box( $box );
		}

		// Loop the items, grabs their dimensions, and associates them with WC_Boxpack for future packing.
		foreach( $this->cart as $carthash => $cart_item ) {

            if( ! isset( $cart_item['data'] ) || ! is_a( $cart_item['data'], 'WC_Product' ) ) continue;
			if( ! $cart_item['data']->needs_shipping() ) continue;

            $product = $cart_item['data'];
			$weight	 = ( ! empty( $product->get_weight() ) ) ? $product->get_weight() : $default_weight;
			$data	 = array(
				'weight' => (float)round( wc_get_weight( $weight, $this->get( 'weight_unit' ) ), 2 ),
			);
			$physicals = array_filter( array(
				'length'	=> $product->get_length(),
				'width'		=> $product->get_width(),
				'height'	=> $product->get_height(),
			) );

			// Return Early - Missing minimum requirement: weight.
			if( empty( $data['weight'] ) ) {
				$this->log( sprintf(

					/* translators: %1$d is the Product ID. %2$s is the Product Dimensions separated by a comma. */
					esc_html__( 'Product ID #%1$d missing (%2$s) dimensions. Weight is a minimum requirement. Shipping calculations terminated.', 'live-rates-for-shipstation' ),
					$product->get_id(),
					implode( ', ', array_diff_key( array(
						'width'		=> 'width',
						'height'	=> 'height',
						'length'	=> 'length',
                        'weight'    => 'weight',
					), $physicals ) )
				), 'error' );
				return array();

            // Log any issues with product dimensions.
			} else if( count( $physicals ) < 3 ) {
                $this->log( sprintf(

					/* translators: %1$d is the Product ID. %2$s is the Product Dimensions separated by a comma. */
					esc_html__( 'Product ID #%1$d missing (%2$s) dimensions which may lead to packaging inconsistencies.', 'live-rates-for-shipstation' ),
					$product->get_id(),
					implode( ', ', array_diff_key( array(
						'width'		=> 'width',
						'height'	=> 'height',
						'length'	=> 'length',
					), $physicals ) )
				), 'warning' );
            }

            $physicals = array_merge( array(
                'length' => 0,
				'width'	 => 0,
				'height' => 0,
            ), $physicals );
			sort( $physicals );
			$data = array(
				'length'	=> round( wc_get_dimension( $physicals[2], $this->get( 'dim_unit' ) ), 2 ),
				'width'		=> round( wc_get_dimension( $physicals[1], $this->get( 'dim_unit' ) ), 2 ),
				'height'	=> round( wc_get_dimension( $physicals[0], $this->get( 'dim_unit' ) ), 2 ),
				'weight'	=> round( wc_get_weight( $data['weight'], $this->get( 'weight_unit' ) ), 2 ),
			);

			// Pack Products
			for( $i = 0; $i < $cart_item['quantity']; $i++ ) {
				$wc_boxpack->add_item(
					$data['length'],
					$data['width'],
					$data['height'],
					$data['weight'],
					$product->get_price(),
					array(
						'_name' => sprintf( '%s|%s',
							$product->get_id(),
							$product->get_name(),
						),
					),
				);
			}
		}

		// Pack it up, missions over.
		$wc_boxpack->pack();
		$wc_box_packages = $wc_boxpack->get_packages();
		$box_log = array();

		// Delivery!
		foreach( $wc_box_packages as $package ) {

			$packed_items = ( is_array( $package->packed ) ) ? array_map( function( $item ) { return $item->meta['_name']; }, $package->packed ) : array();
			$requests[] = array(
                'quantity' => 1,
				'weight' => array(
					'value' => round( $package->weight, 2 ),
					'unit'	=> $this->api()->convert_unit_term( $this->get( 'weight_unit' ) ),
				),
				'dimensions' => array(
					'length'	=> round( $package->length, 2 ),
					'width'		=> round( $package->width, 2 ),
					'height'	=> round( $package->height, 2 ),
					'unit'		=> $this->api()->convert_unit_term( $this->get( 'dim_unit' ) ),
				),
				'packed' => $packed_items,
				'price'	 => ( ! empty( $package->data ) ) ? $package->data['price'] : 0,
				'nickname'		=> ( ! empty( $package->data ) ) ? $package->data['nickname'] : esc_html__( 'Individually Packed', 'live-rates-for-shipstation' ),
				'box_weight'	=> ( ! empty( $package->data ) ) ? $package->data['weight'] : 0,
				'box_max_weight'=> ( ! empty( $package->data ) ) ? $package->data['weight_max'] : 0,
				'box_max_volume'=> ( ! empty( $package->data ) ) ? absint( $package->data['volume_max'] ?? 100 ) : 100,
				'package_code'	=> ( ! empty( $package->data ) ) ? $package->data['preset'] : '',
				'carrier_code'	=> ( ! empty( $package->data ) ) ? $package->data['carrier_code'] : '',
			);

			$box_log[] = array(
				'is_packed'		 => boolval( empty( $package->unpacked ) ),
				'item_count'	 => count( $package->packed ),
				'items'			 => $packed_items,
				'box_dimensions' => sprintf( '%s x %s x %s | %s | %s', $package->length, $package->width, $package->height, $package->weight, $package->volume ),
				'box_dim_key'	 => sprintf( '%s x %s x %s | %s | %s',
					esc_html__( 'Length', 'live-rates-for-shipstation' ),
					esc_html__( 'Width', 'live-rates-for-shipstation' ),
					esc_html__( 'Height', 'live-rates-for-shipstation' ),
					esc_html__( 'Weight', 'live-rates-for-shipstation' ),
					esc_html__( 'Volume', 'live-rates-for-shipstation' ),
				),
				'max_volume' => floatval( $package->width * $package->height * $package->length ),
				'data' => ( ! empty( $package->data ) ) ? $package->data : array(),
			);

		}

		if( ! empty( $box_log ) ) {
			$this->log( esc_html__( 'Custom Boxes Packed.', 'live-rates-for-shipstation' ), 'debug', $box_log );
		}

		return $requests;

	}



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Run API Requests :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Pack items into the custom packages.
     *
     * @return void
     */
    public function setup_rates() {

        // Return Early - No items to work with.
        if( empty( $this->packed ) ) {
            $this->log( esc_html__( 'Setup Rates tried to run with no packed items to work with.', 'live-rates-for-shipstation' ), 'warning' );
            return;

        // Return Early - No base API arguments.
        } else if( empty( $this->requests['base'] ) || ! isset( $this->requests['base']['to_country_code'] ) ) {
            $this->log( esc_html__( 'Setup Rates tried to run with no base API args set.', 'live-rates-for-shipstation' ), 'warning' );
            return;
        }

        // Return Early - No enabled carriers.
        $carrier_ids = $this->get_apival( 'carrier_ids', array() );
        if( empty( $carrier_ids ) ) {
            $this->log( esc_html__( 'Setup Rates tried to run but could not determine enabled carriers.', 'live-rates-for-shipstation' ), 'warning' );
            return;
        }

        // Build independent jobs before issuing any rate requests.
        $this->requests['reqs'] = array();
        foreach( $this->packed as $idx => $package ) {
            $this->requests['reqs'][ $idx ] = array_merge(
                $package,
                $this->requests['base'],
                array( 'carrier_ids' => $carrier_ids ),
            );
        }
        $cart_rates = array();
        $responses = $this->get_package_rate_responses( $carrier_ids, $cart_rates );
        $unmatched_services = array();
        foreach( $this->packed as $idx => $package ) {
            if( ! array_key_exists( $idx, $responses ) ) continue;
            $available_rates = $responses[ $idx ];

            // Continue - Something's wrong with rates.
            if( is_wp_error( $available_rates ) || empty( $available_rates ) ) {
                $this->log( sprintf( '%s [%s]',
                    esc_html__( 'Could not retrieve rates for packed item while processing rates.', 'live-rates-for-shipstation' ),
                    $idx,
                ), 'warning' );
                continue;
            }

            // Build one rate per service for this package. ShipStation can return
            // duplicate rows for the same carrier/service, and counting those as
            // separate boxes causes the completed rate to be discarded below.
            $package_rates = array();
            foreach( $available_rates as $shiprate ) {

                $hash = $this->get_rate_hash( array( 'shiprate' => $shiprate ) );
                $rate = $this->process_available_rate( $shiprate, array( $idx => $package ) );

                if( empty( $rate ) ) {
                    $unmatched_services[] = sprintf(
                        '%s | %s | %s',
                        $shiprate['carrier_id'] ?? '',
                        $shiprate['carrier_code'] ?? '',
                        $shiprate['code'] ?? ''
                    );
                    continue;
                }

                if( ! isset( $rate['id'] ) ) {
                    $shipping_method = $this->get( 'shipping_method' );
                    $rate['id'] = ( is_object( $shipping_method ) && is_callable( array( $shipping_method, 'get_rate_id' ) ) )
                        ? $shipping_method->get_rate_id( $hash )
                        : $hash;
                }

                if(
                    ! isset( $package_rates[ $hash ] )
                    || array_sum( (array)$rate['cost'] ) < array_sum( (array)$package_rates[ $hash ]['cost'] )
                ) {
                    $package_rates[ $hash ] = $rate;
                }
            }

            // Combine the selected service rate across all packed packages.
            foreach( $package_rates as $hash => $rate ) {
                if( ! isset( $cart_rates[ $hash ] ) ) {
                    $cart_rates[ $hash ] = $rate;
                    continue;
                }

                $cart_rates[ $hash ]['cost'] = array_merge( $cart_rates[ $hash ]['cost'], (array)$rate['cost'] );
                $cart_rates[ $hash ]['meta_data']['rates'] = array_merge(
                    (array)$rate['meta_data']['rates'],
                    (array)$cart_rates[ $hash ]['meta_data']['rates'],
                );
                $cart_rates[ $hash ]['meta_data']['boxes'] = array_merge(
                    (array)$cart_rates[ $hash ]['meta_data']['boxes'],
                    (array)$rate['meta_data']['boxes']
                );
            }
        }

        $enabled_services = array();
        if( ! empty( $unmatched_services ) ) {
            foreach( $this->get( 'services_enabled', array() ) as $carrier_id => $carrier_services ) {
                foreach( (array)$carrier_services as $service_code => $service_arr ) {
                    $enabled_services[] = sprintf(
                        '%s | %s | %s',
                        $service_arr['carrier_id'] ?? $carrier_id,
                        $service_arr['carrier_code'] ?? '',
                        $service_arr['service_code'] ?? $service_code
                    );
                }
            }
        }

        if( empty( $cart_rates ) && ! empty( $unmatched_services ) ) {
            $this->log( esc_html__( 'ShipStation returned rates, but none matched an enabled service in this shipping zone.', 'live-rates-for-shipstation' ), 'warning', array(
                'returned_services' => array_values( array_unique( $unmatched_services ) ),
                'enabled_services'  => array_values( array_unique( $enabled_services ) ),
            ) );
        }

        // Ensure we only set rates that encompass all our boxes.
        $this->rates = array_filter( $cart_rates, fn( $arr ) => count( $arr['meta_data']['boxes'] ) === count( $this->packed ) );

        if( empty( $this->rates ) && ! empty( $cart_rates ) ) {
            $this->log( esc_html__( 'ShipStation returned rates, but no enabled service covered every packed package.', 'live-rates-for-shipstation' ), 'warning', array(
                'packed_packages' => count( $this->packed ),
                'service_package_counts' => array_map( fn( $rate ) => count( $rate['meta_data']['boxes'] ), $cart_rates ),
                'unmatched_services' => array_values( array_unique( $unmatched_services ) ),
                'enabled_services'   => array_values( array_unique( $enabled_services ) ),
            ) );
        }

    }


    /**
     * Retrieve all estimates before combining them. Quick Rates uses full domestic
     * addresses; partial addresses and unsupported custom API options use estimates.
     *
     * @param Array $carrier_ids
     * @param Array $shipment_rates
     *
     * @return Array
     */
    protected function get_package_rate_responses( $carrier_ids, &$shipment_rates ) {

        $quick = $this->build_quick_rate_requests( $carrier_ids );
        if( empty( $quick ) ) {
            return $this->api()->get_shipping_rates_batch( $this->requests['reqs'] );
        }

        $combined = count( $quick ) === 1 && count( $this->packed ) > 1 && isset( $quick['shipment'] );
        $responses = $this->api()->get_shipping_rates_batch( $quick, true );

        if( $combined ) {

            $result = $responses['shipment'];
            if( is_wp_error( $result ) ) {
                return $this->can_fallback_quick_rate( $result )
                    ? $this->api()->get_shipping_rates_batch( $this->requests['reqs'] )
                    : array_fill_keys( array_keys( $this->packed ), $result );
            }

            $covered_carriers = array();
            foreach( $result as $shiprate ) {

                $rate = $this->process_shipment_rate( $shiprate );
                if( empty( $rate ) ) {
                    continue;
                }

                $hash = $this->get_rate_hash( array( 'shiprate' => $shiprate ) );
                $method = $this->get( 'shipping_method' );
                $rate['id'] = is_object( $method ) && is_callable( array( $method, 'get_rate_id' ) ) ? $method->get_rate_id( $hash ) : $hash;

                if( ! isset( $shipment_rates[ $hash ] ) || array_sum( $rate['cost'] ) < array_sum( $shipment_rates[ $hash ]['cost'] ) ) {
                    $shipment_rates[ $hash ] = $rate;
                }

                $covered_carriers[] = $shiprate['carrier_id'];
            }

            // A carrier may not support this shipment even though others returned
            // quotes. Preserve their successful shipment totals and estimate only
            // the carriers that returned no usable enabled service.
            $missing = array_values( array_udiff( $carrier_ids, $covered_carriers, 'strcasecmp' ) );
            if( empty( $missing ) ) {
                return array();
            }

            $fallback = $this->requests['reqs'];
            foreach( $fallback as &$request ) {
                $request['carrier_ids'] = $missing;
            }

            unset( $request );
            return $this->api()->get_shipping_rates_batch( $fallback );
        }

        $fallback        = array();
        $shared_services = null;
        foreach( $responses as $key => $result ) {

            if( is_wp_error( $result ) ) {
                $shared_services = array();
            }

            if( $this->can_fallback_quick_rate( $result ) ) {
                $fallback[ $key ] = $this->requests['reqs'][ $key ];
            } else if( ! is_wp_error( $result ) ) {

                $package_services = array();
                foreach( $result as $shiprate ) {
                    if( $this->resolve_enabled_service( $shiprate ) ) {
                        $carrier = strtolower( $shiprate['carrier_id'] );
                        $hash    = $this->get_rate_hash( array( 'shiprate' => $shiprate ) );
                        $package_services[ $carrier ][ $hash ] = true;
                    }
                }

                if( null === $shared_services ) {
                    $shared_services = $package_services;
                } else {
                    $shared_services = array_intersect_key( $shared_services, $package_services );
                    foreach( $shared_services as $carrier => $services ) {
                        $shared_services[ $carrier ] = array_intersect_key( $services, $package_services[ $carrier ] );
                    }
                }

                $missing = array_values( array_udiff( $carrier_ids, array_keys( $package_services ), 'strcasecmp' ) );
                if( ! empty( $missing ) ) {
                    $fallback[ $key ] = $this->requests['reqs'][ $key ];
                    $fallback[ $key ]['carrier_ids'] = $missing;
                }
            }
        }

        // A carrier can quote every box without offering one service for the whole cart.
        $estimate_carriers = array_filter( $shared_services ?? array(), fn( $services ) => empty( $services ) );
        $retry_ids         = array_uintersect( $carrier_ids, array_keys( $estimate_carriers ), 'strcasecmp' );
        if( ! empty( $retry_ids ) ) {

            $retry_carriers = array_fill_keys( array_map( 'strtolower', $retry_ids ), true );
            foreach( $responses as $key => $result ) {
                $fallback_ids    = $fallback[ $key ]['carrier_ids'] ?? array();
                $fallback[ $key ] = $fallback[ $key ] ?? $this->requests['reqs'][ $key ];
                $fallback[ $key ]['carrier_ids'] = array_values( array_unique( array_merge( $fallback_ids, $retry_ids ) ) );

                // Use estimates for every box from these carriers so each service has a consistent quote source.
                $responses[ $key ] = array_filter( $result, fn( $rate ) => ! isset( $retry_carriers[ strtolower( $rate['carrier_id'] ) ] ) );
            }

        }

        if( ! empty( $fallback ) ) {
            foreach( $this->api()->get_shipping_rates_batch( $fallback ) as $key => $result ) {
                if( is_wp_error( $responses[ $key ] ) ) {
                    $responses[ $key ] = $result;
                } else if( ! is_wp_error( $result ) ) {
                    $responses[ $key ] = array_merge( $responses[ $key ], $result );
                }
            }
        }

        return $responses;

    }


    /**
     * Determine whether a failed Quick Rates request can use an estimate.
     *
     * @param Mixed $result
     *
     * @return Boolean
     */
    protected function can_fallback_quick_rate( $result ) {

        if( ! is_wp_error( $result ) ) {
            return false;
        }

        $data = $result->get_error_data();
        return is_array( $data ) && ! empty( $data['fallback'] );

    }


    /**
     * Build service-filtered Quick Rates payloads without local packing metadata.
     *
     * @param Array $carrier_ids
     *
     * @return Array
     */
    protected function build_quick_rate_requests( $carrier_ids ) {

        if( ! apply_filters( 'iqlrss/api/quick_rates', true, $this ) ) {
            return array();
        }

        $to   = $this->get_quick_address( 'to' );
        $from = $this->get_quick_address( 'from' );

        // International shipments need customs information this calculator does
        // not collect. Retain estimates rather than inventing customs declarations.
        if( empty( $to ) || empty( $from ) || $to['country_code'] !== $from['country_code'] ) {
            return array();
        }

        $services = array();
        foreach( $this->get( 'services_enabled', array() ) as $carrier_services ) {
            foreach( $carrier_services as $code => $service ) {
                $code = trim( (string)( $service['service_code'] ?? $code ) );
                if( '' !== $code ) {
                    $services[] = $code;
                }
            }
        }

        $services = array_values( array_unique( $services ) );
        if( empty( $services ) ) {
            return array();
        }

        $base = array(
            'rate_options' => array(
                'carrier_ids'  => $carrier_ids,
                'service_codes' => $services,
                'rate_type'    => 'quick',
            ),
            'shipment' => array(
                'validate_address' => 'no_validation',
                'ship_to'          => $to,
                'ship_from'        => $from,
            ),
        );

        $known = array_flip( array(
            'carrier_ids', 'from_country_code', 'from_postal_code', 'from_city_locality', 'from_state_province',
            'to_country_code', 'to_postal_code', 'to_city_locality', 'to_state_province', 'address_residential_indicator',
            'weight', 'dimensions', 'package_code', 'confirmation', '_name', 'quantity', 'packed', 'price',
            'nickname', 'box_weight', 'box_max_weight', 'box_max_volume', 'carrier_code',
        ) );

        $requests      = array();
        $packages      = array();
        $confirmations = array();

        foreach( $this->requests['reqs'] as $key => $request ) {

            // Keep extension-provided options intact on the estimate path until
            // there is an explicit mapping to the full shipment schema.
            if( array_diff_key( $request, $known ) ) {
                return array();
            }

            $package = array_intersect_key( $request, array_flip( array( 'weight', 'dimensions', 'package_code' ) ) );

            if( empty( $package['package_code'] ) ) {
                unset( $package['package_code'] );
            }

            if( empty( $package['weight']['value'] ) ) {
                return array();
            }

            $requests[ $key ] = $base;
            $requests[ $key ]['shipment']['packages'] = array( $package );
            $confirmation = $request['confirmation'] ?? 'none';
            $requests[ $key ]['shipment']['confirmation'] = $confirmation;
            $confirmations[] = $confirmation;
            $packages[] = $package;

        }

        // Return Early - Shipments Confirmed.
        if( count( array_unique( $confirmations ) ) === 1 && $this->can_combine_quick_packages( $carrier_ids ) ) {
            $base['shipment']['packages'] = $packages;
            $base['shipment']['confirmation'] = reset( $confirmations );
            return array( 'shipment' => $base );
        }

        return $requests;

    }


    /**
     * Determine whether every enabled service supports multi-package shipments.
     *
     * @param Array $carrier_ids
     *
     * @return Boolean
     */
    protected function can_combine_quick_packages( $carrier_ids ) {

        if( count( $this->packed ) < 2 || count( $this->packed ) > 20 ) {
            return false;
        }

        /**
         * Individual packing represents repeated boxes with a quantity and
         * applies some adjustments once per group. Keep that existing behavior.
         */
        foreach( $this->packed as $package ) {
            if( 1.0 !== (float)( $package['quantity'] ?? 1 ) ) {
                return false;
            }
        }

        foreach( $carrier_ids as $carrier_id ) {

            $carrier = $this->api()->get_carrier( $carrier_id );
            if( is_wp_error( $carrier ) || empty( $carrier['services'] ) ) {
                return false;
            }

            $found = false;
            foreach( $carrier['services'] as $service ) {

                $enabled = $this->resolve_enabled_service( array(
                    'code'         => $service['service_code'] ?? '',
                    'carrier_id'   => $carrier_id,
                    'carrier_code' => $carrier['carrier']['carrier_code'] ?? '',
                ) );

                if( empty( $enabled ) ) {
                    continue;
                }

                $found = true;
                if( empty( $service['is_multi_package_supported'] ) ) {
                    return false;
                }
            }

            if( ! $found ) {
                return false;
            }
        }

        return true;

    }


    /**
     * Preserve per-package fixed adjustments and box fees on a shipment total.
     *
     * @param Array $shiprate
     *
     * @return Array
     */
    protected function process_shipment_rate( $shiprate ) {

        $package = array(
            /* translators: %d is the number of packages in the shipment. */
            '_name'    => sprintf( esc_html__( 'Shipment (%d packages)', 'live-rates-for-shipstation' ), count( $this->packed ) ),
            'quantity' => 1,
            'price'    => array_sum( array_column( $this->packed, 'price' ) ),
        );

        $rate = $this->process_available_rate( $shiprate, array( $package ) );

        if( empty( $rate ) ) {
            return array();
        }

        $adjustment = $rate['meta_data']['rates'][0]['adjustment'] ?? array();
        if( ! empty( $adjustment ) && 'percentage' !== $adjustment['type'] ) {
            $extra = $adjustment['cost'] * ( count( $this->packed ) - 1 );
            $rate['cost'][] = $extra;
            $rate['meta_data']['rates'][0]['adjustment']['cost'] += $extra;
        }

        // The API returned one shipment quote, not invented per-box prices.
        $rate['meta_data']['boxes'] = array_values( $this->packed );

        return $rate;

    }


    /**
     * Return the actual full checkout, store, or warehouse address.
     *
     * @param String $direction
     *
     * @return Array
     */
    protected function get_quick_address( $direction ) {

        $base = $this->requests['base'];

        if( 'to' === $direction ) {

            $raw = $this->get( 'to', $this->get( 'destination', array() ) );
            if( 'cart' === $this->datatype && isset( WC()->customer ) ) {

                $customer = WC()->customer;
                if( empty( $raw['name'] ) && empty( $raw['first_name'] ) && is_callable( array( $customer, 'get_shipping_first_name' ) ) ) {
                    $raw['name'] = trim( $customer->get_shipping_first_name() . ' ' . $customer->get_shipping_last_name() );
                }
                if( empty( $raw['phone'] ) && is_callable( array( $customer, 'get_shipping_phone' ) ) ) {
                    $raw['phone'] = $customer->get_shipping_phone();
                }
                if( empty( $raw['phone'] ) && is_callable( array( $customer, 'get_billing_phone' ) ) ) {
                    $raw['phone'] = $customer->get_billing_phone();
                }
            }

        } else {

            $raw = $this->get( 'from', array() );
            $warehouse_id = $this->get( 'warehouse', $this->get( 'ssopt.global_warehouse' ) );

            if( ! empty( $warehouse_id ) && '_woo_default' !== $warehouse_id ) {

                if( ! is_string( $warehouse_id ) ) {
                    return array();
                }

                $warehouse = $this->api()->get_warehouse( $warehouse_id );
                if( is_wp_error( $warehouse ) || empty( $warehouse['origin_address'] ) ) {
                    return array();
                }

                $raw = $warehouse['origin_address'];

                // Do not pair a warehouse street with a different fallback origin.
                foreach( array( 'country_code', 'postal_code', 'city_locality', 'state_province' ) as $field ) {
                    if( ! isset( $raw[ $field ] ) || (string)$raw[ $field ] !== (string)( $base[ 'from_' . $field ] ?? '' ) ) {
                        return array();
                    }
                }
            } else if( empty( $raw ) ) {
                $raw = array(
                    'name' => get_bloginfo( 'name' ),
                    'phone' => $this->get( 'ssopt.store_phone', '' ),
                    'address_line1' => get_option( 'woocommerce_store_address', '' ),
                    'address_line2' => get_option( 'woocommerce_store_address_2', '' ),
                );
            }
        }

        $address = array(
            'name'           => trim( (string)( $raw['name'] ?? ( ( $raw['first_name'] ?? '' ) . ' ' . ( $raw['last_name'] ?? '' ) ) ) ),
            'company_name'   => trim( (string)( $raw['company_name'] ?? $raw['company'] ?? '' ) ),
            'phone'          => trim( (string)( $raw['phone'] ?? '' ) ),
            'address_line1'  => trim( (string)( $raw['address_line1'] ?? $raw['address_1'] ?? $raw['address'] ?? '' ) ),
            'address_line2'  => trim( (string)( $raw['address_line2'] ?? $raw['address_2'] ?? '' ) ),
            'city_locality'  => $base[ $direction . '_city_locality' ] ?? '',
            'state_province' => $base[ $direction . '_state_province' ] ?? '',
            'postal_code'    => $base[ $direction . '_postal_code' ] ?? '',
            'country_code'   => $base[ $direction . '_country_code' ] ?? '',
            'address_residential_indicator' => 'to' === $direction ? ( $base['address_residential_indicator'] ?? 'unknown' ) : ( $raw['address_residential_indicator'] ?? 'unknown' ),
        );

        if( empty( $address['name'] ) && empty( $address['company_name'] ) ) {
            return array();
        }

        foreach( array( 'phone', 'address_line1', 'city_locality', 'postal_code', 'country_code' ) as $field ) {
            if( empty( $address[ $field ] ) ) {
                return array();
            }
        }

        if( in_array( $address['country_code'], array( 'US', 'CA' ), true ) && empty( $address['state_province'] ) ) {
            return array();
        }

        return $address;

    }


    /**
     * Loop Method
     * Process the available rates and return the WC Rate metadata.
     *
     * @see Shipping_Calculator::setup_rates()
     *
     * @param Array $shiprate     - ShipStation API Result
     * @param Array $package_arr  - Array( $idx => $package )
     *
     * @param Array $wc_rate - WC_Cart compatible rate.
     */
    protected function process_available_rate( $shiprate, $package_arr ) {

        /**
         * Resolve the returned service against the zone configuration. Carrier
         * account IDs can change when an account is reconnected, so use the
         * stored carrier/service metadata as a safe, unique fallback.
         */
        $service_arr = $this->resolve_enabled_service( $shiprate );
        if( empty( $service_arr ) ) {
            return array();
        }

        $package     = reset( $package_arr );
        $rate_name	 = $package['nickname'] ?? '';
        $rate_name   = $rate_name ?: $package['_name'] ?? $shiprate['_name'] ?? '';
        $rate_label  = $service_arr['nickname'] ?? '';
        $rate_label  = $rate_label ?: $shiprate['name'] ?? $service_arr['service_name'] ?? $shiprate['code'] ?? '';
        $rate_label  = $rate_label ?: esc_html__( 'Shipping', 'live-rates-for-shipstation' );

        $wc_rate = array(
            'label'		=> $rate_label,
            'cost'		=> array_fill( 0, $package['quantity'] ?? 1, floatval( $shiprate['cost'] ) ),
            'meta_data' => array(
                'carrier' => $shiprate['carrier_name'],
                'service' => $shiprate['name'],
                'rates'   => array( array(
                    '_name'=> $rate_name, // Item products(ID|Name) or box nickname.
					'rate' => floatval( $shiprate['cost'] ),
                    'quantity' => $package['quantity'] ?? 1,
                ) ),
                'boxes'   => array( $package ),
                sprintf( '_%s', \IQLRSS\Driver::plugin_prefix( 'carrier_id' ) )   => $shiprate['carrier_id'],
                sprintf( '_%s', \IQLRSS\Driver::plugin_prefix( 'carrier_code' ) ) => $shiprate['carrier_code'],
                sprintf( '_%s', \IQLRSS\Driver::plugin_prefix( 'service_code' ) ) => $shiprate['code'],
            )
        );

        // Add the Service Adjustment.
        $this->process_service_adjustments( $wc_rate, $shiprate, $package_arr, $service_arr );

        // Add any Other Costs.
        $this->process_other_adjustments( $wc_rate, $shiprate, $package_arr );

        return $wc_rate;

    }


    /**
     * Normalize an identifier returned by ShipStation or stored in zone settings.
     *
     * @param Mixed $value
     *
     * @return String
     */
    protected function normalize_service_identifier( $value ) {
        return strtolower( trim( (string)$value ) );
    }


    /**
     * Find the enabled zone service represented by a ShipStation rate.
     *
     * Exact carrier account IDs remain authoritative. If ShipStation has
     * refreshed an account ID, fall back to carrier code only when the match is
     * unique. A service-code-only fallback is likewise allowed only when it is
     * unambiguous across every enabled carrier.
     *
     * @param Array $shiprate ShipStation API rate.
     *
     * @return Array
     */
    protected function resolve_enabled_service( $shiprate ) {

        $returned_service_code = $this->normalize_service_identifier( $shiprate['code'] ?? '' );
        $returned_carrier_id   = $this->normalize_service_identifier( $shiprate['carrier_id'] ?? '' );
        $returned_carrier_code = $this->normalize_service_identifier( $shiprate['carrier_code'] ?? '' );

        if( empty( $returned_service_code ) ) {
            return array();
        }

        $candidates = array();
        foreach( $this->get( 'services_enabled', array() ) as $carrier_id => $carrier_services ) {
            foreach( (array)$carrier_services as $service_code => $service_arr ) {

                if( ! is_array( $service_arr ) ) continue;

                $service_codes = array_unique( array_filter( array(
                    $this->normalize_service_identifier( $service_code ),
                    $this->normalize_service_identifier( $service_arr['service_code'] ?? '' ),
                ) ) );

                if( ! in_array( $returned_service_code, $service_codes, true ) ) continue;

                $candidates[] = array(
                    'service' => $service_arr,
                    'carrier_ids' => array_unique( array_filter( array(
                        $this->normalize_service_identifier( $carrier_id ),
                        $this->normalize_service_identifier( $service_arr['carrier_id'] ?? '' ),
                    ) ) ),
                    'carrier_code' => $this->normalize_service_identifier( $service_arr['carrier_code'] ?? '' ),
                );
            }
        }

        if( empty( $candidates ) ) {
            return array();
        }

        if( ! empty( $returned_carrier_id ) ) {
            $id_matches = array_values( array_filter( $candidates, fn( $candidate ) => in_array( $returned_carrier_id, $candidate['carrier_ids'], true ) ) );

            if( 1 === count( $id_matches ) ) {
                return $id_matches[0]['service'];
            }

            if( count( $id_matches ) > 1 ) {
                if( ! empty( $returned_carrier_code ) ) {
                    $code_matches = array_values( array_filter( $id_matches, fn( $candidate ) => $returned_carrier_code === $candidate['carrier_code'] ) );
                    if( 1 === count( $code_matches ) ) {
                        return $code_matches[0]['service'];
                    }
                }

                return array();
            }
        }

        if( ! empty( $returned_carrier_code ) ) {
            $code_matches = array_values( array_filter( $candidates, fn( $candidate ) => $returned_carrier_code === $candidate['carrier_code'] ) );

            if( 1 === count( $code_matches ) ) {
                return $code_matches[0]['service'];
            }

            if( count( $code_matches ) > 1 ) {
                return array();
            }
        }

        /**
         * A service-code-only match is safe only when ShipStation omitted both
         * carrier identifiers. Explicitly conflicting identifiers must not be
         * allowed to select a different carrier account.
         */
        if( ! empty( $returned_carrier_id ) || ! empty( $returned_carrier_code ) ) {
            return array();
        }

        return ( 1 === count( $candidates ) ) ? $candidates[0]['service'] : array();

    }


    /**
     * Process any service specific rate adjustments.
     *
     * @param Array $wc_rate     - WC compatible rate array.
     * @param Array $shiprate    - ShipStation API rate.
     * @param Array $package_arr - Array( $idx => $package )
     * @param Array $service_arr - Resolved enabled service settings.
     *
     * @return void
     */
    protected function process_service_adjustments( &$wc_rate, $shiprate, $package_arr, $service_arr = array() ) {

		$package_count = count( (array)$wc_rate['cost'] );
		$base_cost     = array_sum( (array)$wc_rate['cost'] );

        // Service Specific Adjustments
        if( ! empty( $service_arr['adjustment_type'] ) ) {

            $adjustment = floatval( $service_arr['adjustment'] ?? 0 );
            $adjustment_type = ( isset( $service_arr['adjustment_type'] ) ) ? $service_arr['adjustment_type'] : 'percentage';

            if( $adjustment >= 0 ) {

                $adjustment_cost = ( 'percentage' == $adjustment_type ) ? ( $base_cost * ( floatval( $adjustment ) / 100 ) ) : ( floatval( $adjustment ) * $package_count );
                $wc_rate['cost'][] = $adjustment_cost;
                $wc_rate['meta_data']['rates'][0]['adjustment'] = array(
                    'type' => $adjustment_type,
                    'rate' => $adjustment,
                    'cost' => $adjustment_cost,
                    'global'=> false,
                );
            }

        // Global
        } else if( $this->get( 'ssopt.global_adjustment_type' ) ) {

            $global_adjustment 		= floatval( $this->get( 'ssopt.global_adjustment', 0 ) );
            $global_adjustment_type = $this->get( 'ssopt.global_adjustment_type' );

            if( $global_adjustment > 0 ) {

                $adjustment_cost = ( 'percentage' === $global_adjustment_type ) ? ( $base_cost * ( floatval( $global_adjustment ) / 100 ) ) : ( floatval( $global_adjustment ) * $package_count );
                $wc_rate['cost'][] = $adjustment_cost;
                $wc_rate['meta_data']['rates'][0]['adjustment'] = array(
                    'type' => $global_adjustment_type,
                    'rate' => $global_adjustment,
                    'cost' => $adjustment_cost,
                    'global'=> true,
                );
            }
        }

    }


    /**
     * Process any other adjustments.
     *
     * @param Array $wc_rate     - WC compatible rate array.
     * @param Array $shiprate    - ShipStation API rate.
     * @param Array $package_arr - Array( $idx => $package )
     *
     * @return void
     */
    protected function process_other_adjustments( &$wc_rate, $shiprate, $package_arr ) {

        $other = array();
        $package = reset( $package_arr );

        // Loop and add any other shipment amounts.
        if( ! empty( $shiprate['other_costs'] ) ) {
            foreach( $shiprate['other_costs'] as $slug => $cost_arr ) {
                if( empty( $cost_arr['amount'] ) ) continue;

                $other[ $slug ]  = $cost_arr['amount'];
                $wc_rate['cost'] = array_merge(
                    (array)$wc_rate['cost'],
                    array_fill( 0, $package['quantity'] ?? 1, floatval( $cost_arr['amount'] ) )
                );
            }
        }

        // Maybe a package price
        if( 'wc-box-packer' === $this->get( 'packing', 'individual' ) && isset( $package['price'] ) && ! empty( $package['price'] ) ) {
            $wc_rate['cost'][] = floatval( $package['price'] );
            $other['box_price'] = $package['price'];
        }

        // Set metadata in rates.
        if( ! empty( $other ) && isset( $wc_rate['meta_data']['rates'] ) ) {
            $wc_rate['meta_data']['rates'][0]['other_costs'] = $other;
        }

    }


    /**
     * Create an easy reference object to pass around.
     *
     * @param Array $props
     *
     * @return Object
     */
    protected function create_rate_reference( $props ) {

        $rateObj = new \stdClass();
        foreach( $props as $p => $v ) {
            if( ! is_string( $p ) ) continue;
            $rateObj->$p = $v;
        }

        return $rateObj;

    }



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Return Rates :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Return an array of rates
     *
     * @return Array
     */
    public function get_rates() {

		// Return Early - No enabled services.
		$services_enabled = $this->get( 'services_enabled' );
		if( empty( $services_enabled ) ) {
			$this->log( esc_html__( 'No enabled carrier services found. Please enable carrier services within the shipping zone. Please ensure carriers are selected within the integration settings.', 'live-rates-for-shipstation' ), 'error' );
			return;
		}

        $started = microtime( true );
        $this->setup_base();
        $base_finished = microtime( true );
        $this->setup_packages();
        $packing_finished = microtime( true );
        $this->setup_rates();
        $rates_finished = microtime( true );

        // Log processed rates
		$this->log( esc_html__( 'Calcualtor Processed Rates', 'live-rates-for-shipstation' ), 'debug', array(
			'rates' => $this->rates,
		) );

        $rates = $this->prepare_rates( $this->rates );
        $this->log( esc_html__( 'Shipping calculation timing', 'live-rates-for-shipstation' ), 'debug', array(
            'version' => \IQLRSS\Driver::get( 'version' ),
            'packing_mode' => $this->get( 'packing' ),
            'packed_packages' => count( $this->packed ),
            'returned_services' => count( $rates ),
            'base_ms' => round( ( $base_finished - $started ) * 1000, 2 ),
            'packing_ms' => round( ( $packing_finished - $base_finished ) * 1000, 2 ),
            'rates_ms' => round( ( $rates_finished - $packing_finished ) * 1000, 2 ),
            'total_ms' => round( ( microtime( true ) - $started ) * 1000, 2 ),
        ) );
        return $rates;

    }


    /**
     * Prepare rates for return.
     *
     * @param Array $rates
     *
     * @return void
     */
    protected function prepare_rates( $rates ) {

        if( empty( $rates ) ) {
            return array();
        }

        // Maybe process the single lowest rates.
        if( 'yes' === $this->get( 'ssopt.return_lowest', 'no' ) ) {
            $rates = $this->prepare_single_lowest_rate( $rates );

            // Log lowest rate
            $this->log( esc_html__( 'Lowest Rate', 'live-rates-for-shipstation' ), 'debug', array(
                'rates' => $rates,
            ) );

        // Sort and remove anything but the cheapest rates.
        } else {
            $rates = $this->prepare_sorted_rates( $rates );
        }

        // WooCommerce skips serialized data when outputting order item meta, this is a workaround. Thanks JSON!
        foreach( $rates as $k => $rate ) {
            if( empty( $rate['meta_data'] ) || ! is_array( $rate['meta_data'] ) ) continue;
            foreach( $rate['meta_data'] as $mk => $val ) {
                if( ! is_array( $val ) ) continue;
                $rates[ $k ]['meta_data'][ $mk ] = wp_json_encode( $rate['meta_data'][ $mk ] );
            }
        }

        return $rates;

    }


    /**
     * Reprocess the known rates to only set the single lowest rates.
     *
     * @param Array $rates
     *
     * @return Array $rates
     */
    protected function prepare_single_lowest_rate( $rates ) {

        $lowest = 0;
        $label  = $this->get( 'ssopt.return_lowest_label' );
        $lowest_service = array_key_first( $rates );

        foreach( $rates as $service_id => $rate_arr ) {

            $total = array_sum( $rate_arr['cost'] );
            if( 0 == $lowest || $total < $lowest ) {
                $lowest = $total;
                $lowest_service = $service_id;
            }
        }

        return array( $lowest_service => array_merge(
            (array)$rates[ $lowest_service ],
            array( 'label' => ( ! empty( $label ) ) ? $label : $rates[ $lowest_service ]['label'] ),
        ) );

    }


    /**
     * Prepare the rates array to sort and
     * remove anything than the cheapest.
     *
     * @param Array $rates
     *
     * @return Array $rates
     */
    protected function prepare_sorted_rates( $rates ) {

        usort( $rates, function( $r1, $r2 ) {
            return array_sum( (array)$r1['cost'] ) < array_sum( (array)$r2['cost'] ) ? -1 : 1;
        } );

        return $rates;

    }



    /**------------------------------------------------------------------------------------------------ **/
	/** :: Utility :: **/
	/**------------------------------------------------------------------------------------------------ **/
    /**
     * Return a hashed rate key.
     *
     * @param Array $args - Helps determine keyvals.
     *
     * @return String
     */
    public function get_rate_hash( $args = array() ) {
        return md5( sprintf( '%s%s', $args['shiprate']['code'], $args['shiprate']['carrier_id'] ) );
    }


    /**
     * Return an array of Products in the cart.
     *
     * @return Array
     */
    public function get_products() {
        if( empty( $this->cart ) ) return array();
        return array_combine( array_keys( $this->cart ), array_column( $this->cart, 'data' ) );
    }


    /**
     * Return a cart item value by key.
     *
     * @param Mixed $id (hash or product_id)
     * @param String $slug
     * @param Mixed $default
     *
     * @return Mixed
     */
    public function get_cartitem_val( $id, $slug, $default = '' ) {

        // Neat.
        if( empty( $this->cart ) ) return $default;
        if( ! isset( $this->cart[ $id ] ) ) return $default;
        if( ! isset( $this->cart[ $id ][ $slug ] ) ) return $default;
        return $this->cart[ $id ][ $slug ];

    }


    /**
     * Return an array of countries that are considered U.S. Territories.
     * WooCommerce treats these as Countries, but the API should treat them
     * as States within the U.S. country.
     *
     * @return Array
     */
    public function get_usterritory_countries() {

        $territories = array(
            'PR' => 'Purero Rico',
            'VI' => 'U.S. Virgin Islands',
            'GU' => 'Guam',
            'AS' => 'American Samoa',
            'MP' => 'Nothern Marinana Islands',
        );

        return array_keys( $territories );

    }


    /**
     * Return an array of country codes which do not require postcodes.
     *
     * @return Array
     */
    public function get_postcode_exempt_countries() {
	    return array_keys( array_filter(
            WC()->countries->get_country_locale(),
            fn( $c ) => isset( $c['postcode']['required'] ) && ! $c['postcode']['required']
        ) );
    }


    /**
     * This should return ShipStation API compatible values.
     *
     * @param String $key
     * @param Mixed $default
     *
     * @return Mixed
     */
    public function get_apival( $key, $default = '' ) {

        /* Maybe return from an instance $arg */
        $found = $this->get( $key, null );
        if( $found && ( 'warehouse' !== $key || is_array( $found ) ) ) return $found;

        /* Otherwise request it from the API */
        $value = $default;
        switch( $key ) {

            // Warehouse
            case 'warehouse':

                $global_warehouse = $this->get( 'ssopt.global_warehouse' );
                $zone_warehouse   = $this->get( 'warehouse', $global_warehouse );

                // Maybe grab it from a ShipStation known address.
                if( ! empty( $zone_warehouse ) && '_woo_default' !== $zone_warehouse ) {

                    $warehouse = $this->api()->get_warehouse( $zone_warehouse );
                    if( ! is_wp_error( $warehouse ) && isset( $warehouse['origin_address'] ) ) {
                        $value = array(
                            'from_country_code'	 => $warehouse['origin_address']['country_code'],
                            'from_postal_code'	 => $warehouse['origin_address']['postal_code'],
                            'from_city_locality' => $warehouse['origin_address']['city_locality'],
                            'from_state_province'=> $warehouse['origin_address']['state_province'],
                            'address_residential_indicator' => $warehouse['origin_address']['address_residential_indicator'],
                        );
                    }
                }
            break;

            // Carriers
            case 'carrier_ids':

                $enabled  = array();
                $carriers = array_values( array_filter( (array)$this->get( 'ssopt.carriers', array() ) ) );
                $saved_services = $this->get( 'services', array() );

                if( ! empty( $saved_services ) && ! empty( $carriers ) ) {

                    // Keep the original selected ID for the API request, while
                    // comparing IDs case-insensitively.
                    $selected_ids = array();
                    foreach( $carriers as $carrier_id ) {
                        $normalized_id = $this->normalize_service_identifier( $carrier_id );
                        if( ! empty( $normalized_id ) ) {
                            $selected_ids[ $normalized_id ] = $carrier_id;
                        }
                    }

                    // Group enabled services by their saved carrier. Reconnected
                    // accounts can retain the old account ID in zone settings.
                    $carrier_groups = array();
                    foreach( $saved_services as $carrier_id => $carrier_services ) {
                        foreach( (array)$carrier_services as $service_arr ) {
                            if( ! is_array( $service_arr ) || empty( $service_arr['enabled'] ) ) continue;

                            $group_key = $this->normalize_service_identifier( $carrier_id );
                            if( empty( $group_key ) ) {
                                $group_key = $this->normalize_service_identifier( $service_arr['carrier_id'] ?? '' );
                            }
                            if( empty( $group_key ) ) continue;

                            if( ! isset( $carrier_groups[ $group_key ] ) ) {
                                $carrier_groups[ $group_key ] = array(
                                    'carrier_ids'   => array(),
                                    'carrier_codes' => array(),
                                );
                            }

                            foreach( array( $carrier_id, $service_arr['carrier_id'] ?? '' ) as $saved_carrier_id ) {
                                $saved_carrier_id = $this->normalize_service_identifier( $saved_carrier_id );
                                if( ! empty( $saved_carrier_id ) ) {
                                    $carrier_groups[ $group_key ]['carrier_ids'][] = $saved_carrier_id;
                                }
                            }

                            $saved_carrier_code = $this->normalize_service_identifier( $service_arr['carrier_code'] ?? '' );
                            if( ! empty( $saved_carrier_code ) ) {
                                $carrier_groups[ $group_key ]['carrier_codes'][] = $saved_carrier_code;
                            }
                        }
                    }

                    $unresolved_groups = array();
                    foreach( $carrier_groups as $group_key => $carrier_group ) {
                        $carrier_group['carrier_ids'] = array_values( array_unique( $carrier_group['carrier_ids'] ) );
                        $carrier_group['carrier_codes'] = array_values( array_unique( $carrier_group['carrier_codes'] ) );

                        $exact_matches = array_intersect_key( $selected_ids, array_flip( $carrier_group['carrier_ids'] ) );
                        if( 1 === count( $exact_matches ) ) {
                            $enabled[] = reset( $exact_matches );
                        } else if( empty( $exact_matches ) ) {
                            $unresolved_groups[ $group_key ] = $carrier_group;
                        } else {
                            $this->log( esc_html__( 'An enabled shipping-zone carrier matched more than one selected ShipStation carrier ID.', 'live-rates-for-shipstation' ), 'warning', array(
                                'configured_carrier_ids' => $carrier_group['carrier_ids'],
                                'selected_carrier_ids'   => array_values( $exact_matches ),
                            ) );
                        }
                    }

                    // If ShipStation refreshed an account ID, map the saved
                    // carrier code only when exactly one selected current
                    // carrier has that code. Never guess between accounts.
                    if( ! empty( $unresolved_groups ) ) {
                        $current_carriers = $this->api()->get_carriers();

                        if( ! is_wp_error( $current_carriers ) && is_array( $current_carriers ) ) {
                            $selected_carrier_data = array();
                            foreach( $current_carriers as $current_key => $current_carrier ) {
                                if( ! is_array( $current_carrier ) ) continue;

                                $current_id = $this->normalize_service_identifier( $current_carrier['carrier_id'] ?? $current_key );
                                if( empty( $current_id ) || ! isset( $selected_ids[ $current_id ] ) ) continue;

                                $selected_carrier_data[] = array(
                                    'carrier_id'   => $selected_ids[ $current_id ],
                                    'carrier_code' => $this->normalize_service_identifier( $current_carrier['carrier_code'] ?? '' ),
                                );
                            }

                            foreach( $unresolved_groups as $carrier_group ) {
                                $code_matches = array();
                                if( 1 === count( $carrier_group['carrier_codes'] ) ) {
                                    $saved_carrier_code = reset( $carrier_group['carrier_codes'] );
                                    $code_matches = array_values( array_filter(
                                        $selected_carrier_data,
                                        fn( $current_carrier ) => $saved_carrier_code === $current_carrier['carrier_code']
                                    ) );
                                }

                                if( 1 === count( $code_matches ) ) {
                                    $enabled[] = $code_matches[0]['carrier_id'];
                                    continue;
                                }

                                $this->log( esc_html__( 'Could not safely map an enabled shipping-zone carrier to a selected ShipStation account.', 'live-rates-for-shipstation' ), 'warning', array(
                                    'configured_carrier_ids' => $carrier_group['carrier_ids'],
                                    'carrier_codes'          => $carrier_group['carrier_codes'],
                                    'matching_accounts'      => array_column( $code_matches, 'carrier_id' ),
                                ) );
                            }
                        }
                    }

                    $value = array_values( array_unique( $enabled ) );
                }

            break;
        }

        return $value;

    }


    /**
     * Return an instance of the ShipStation API.
     *
     * @return \IQLRSS\Core\Api\Shipstation
     */
    protected function api() {

        $api = wp_cache_get( 'iqlrss_api', 'iqlrss' );
        if( empty( $api ) ) {
            $api = new \IQLRSS\Core\Api\Shipstation();
            wp_cache_set( 'iqlrss_api', $api, 'iqlrss' );
        }

        return $api;
    }

}
