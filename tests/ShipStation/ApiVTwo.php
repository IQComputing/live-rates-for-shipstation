<?php
/**
 * ShipStation v2 Tests
 *
 * @todo Update api cache / trans tests.
 * @todo Consider the helpfulness of the "No API Key" tests. Just one test should suffice?
 *
 * :: Mock API Tests
 * :: No API Key
 * :: Utility Tests
 */
namespace IQLRSS\Tests\ShipStation;
use PHPUnit\Framework as PHPUnit;

class ApiVTwo extends PHPUnit\TestCase {

	/**
	 * API Url
	 *
	 * @var String
	 */
	public $api_url = 'https://api.shipstation.com';


	/**
	 * Mock ShipStation API
	 *
	 * @var \IQLRSS\Tests\Mockeries\MockShipStationApi
	 */
	protected $api;


	/**
	 * Setup the test case.
	 *
	 * @return void
	 */
	protected function setUp(): void {

		$this->api = make_mockery( 'ShipStationApi' );

	}



	/**------------------------------------------------------------------------------------------------ **/
	/** :: Mock API Tests :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Ensure get_carriers() sets the proper transients.
	 */
	public function test_getCarrier() {

		$data = $this->api->get_carrier( 'se-shipstation' );
		$this->assertTrue( ! empty( $data['carrier'] ), 'Carrier empty.' );

	}


	/**
	 * Ensure get_carriers() sets the proper transients.
	 */
	public function test_getCarriers() {

		$data = $this->api->get_carriers();
		$this->assertTrue( ! empty( $data ), 'Carriers empty.' );
		$this->assertTrue( ! empty( $data['se-shipstation'] ), 'Carriers Carrier empty.' );

	}



	/**------------------------------------------------------------------------------------------------ **/
	/** :: No API Key :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Ensure that the API returns a 400 WP_Error when no API Key is found.
	 */
	public function test_apiGetCarrierNoKey() {

		$this->api->key = '';
		$result = $this->api->get_carrier( 'foo' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 401, $result->get_error_code() );

		$this->api->set_defaults();

	}


	/**
	 * Ensure that the API returns a 400 WP_Error when no API Key is found.
	 */
	public function test_apiGetCarriersNoKey() {

		$this->api->key = '';
		$result = $this->api->get_carriers();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 401, $result->get_error_code() );

		$this->api->set_defaults();

	}


	/**
	 * Ensure that the API returns a 400 WP_Error when no API Key is found.
	 */
	public function test_apiShippingEstimates() {

		$this->api->key = '';
		$result = $this->api->get_shipping_estimates( array() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 401, $result->get_error_code() );

		$this->api->set_defaults();

	}


	/**------------------------------------------------------------------------------------------------ **/
	/** :: Rate Normalization :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Malformed, failed, free, and incompatible package quotes are excluded.
	 */
	public function test_normalize_rates_rejects_unusable_quotes() {

		$valid = $this->get_rate_fixture();
		$incompatible = array_merge( $valid, array( 'package_type' => 'flat_rate_box' ) );
		$failed = array_merge( $valid, array( 'error_messages' => array( 'Unavailable' ) ) );
		$free = $valid;
		$free['shipping_amount']['amount'] = 0;

		$rates = $this->api->normalize_rates( array(
			array(),
			'malformed',
			$incompatible,
			$failed,
			$free,
			$valid,
		), array( 'package_code' => 'custom_box' ) );

		$this->assertCount( 1, $rates );
		$this->assertSame( 'ups_ground', $rates[0]['code'] );
		$this->assertSame( 12.5, $rates[0]['cost'] );
	}

	/**
	 * Quick Rates retain all ShipStation charges without adding them to estimates.
	 */
	public function test_normalize_quick_rate_charges() {

		$rate = $this->get_rate_fixture();
		$rate['other_amount'] = array( 'amount' => 2.0, 'currency' => 'usd' );
		$rate['insurance_amount'] = array( 'amount' => 3.0, 'currency' => 'usd' );
		$rate['confirmation_amount'] = array( 'amount' => 4.0, 'currency' => 'usd' );

		$estimate_rates = $this->api->normalize_rates( array( $rate ) );
		$quick_rates = $this->api->normalize_rates( array( $rate ), array(), true );
		$estimate = reset( $estimate_rates );
		$quick = reset( $quick_rates );

		$this->assertSame( array( 'service_other' ), array_keys( $estimate['other_costs'] ) );
		$this->assertSame(
			array( 'service_other', 'insurance_amount', 'confirmation_amount' ),
			array_keys( $quick['other_costs'] )
		);
	}



	/**------------------------------------------------------------------------------------------------ **/
	/** :: Utility Tests :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Ensure unit conversions convert.
	 */
	public function test_converUnitTerm() {

		$terms = array(
			'kg'	=> 'kilogram',
			'g'		=> 'gram',
			'lbs'	=> 'pound',
			'oz'	=> 'ounce',
			'cm'	=> 'centimeter',
			'in'	=> 'inch',
		);

		foreach( $terms as $unit => $expected ) {
			$this->assertSame( $expected, $this->api->convert_unit_term( $unit ) );
		}

	}


	/**
	 * Ensure the Endpoint URL is what we know it currently to be.
	 */
	public function test_getEndpointUrl() {
		$this->assertStringContainsString( $this->api_url, $this->api->get_endpoint_url( 'foo' ) );
	}


	/**
	 * Ensure that the prefix is mock and non-mock.
	 */
	public function test_prefixKey() {

		$this->assertSame( 'mockiqlrss_foo', $this->api->prefix_key( 'foo' ) );
		$this->assertSame( 'mockiqlrss-foo', $this->api->prefix_key( 'foo', '-' ) );

		$coreApi = new \IQLRSS\Core\Api\Shipstation();
		$mirrorMock = new \ReflectionMethod( $coreApi, 'prefix_key' );
		$prefix = sprintf(
			'%s_%s_%d',
			\IQLRSS\Driver::get( 'slug' ),
			str_replace( '.', '_', \IQLRSS\Driver::get( 'version' ) ),
			absint( \IQLRSS\Driver::get_opt( 'cache_generation', 0 ) )
		);
		$this->assertSame( "{$prefix}_foo", $mirrorMock->invoke( $coreApi, 'foo' ) );
		$this->assertSame( "{$prefix}-foo", $mirrorMock->invoke( $coreApi, 'foo', '-' ) );

	}


	/**
	 * Return a valid ShipStation v2 rate fixture.
	 */
	protected function get_rate_fixture() {
		return array(
			'service_type'         => 'UPS Ground',
			'service_code'         => 'ups_ground',
			'carrier_id'           => 'se-ups',
			'carrier_code'         => 'ups',
			'carrier_friendly_name'=> 'UPS',
			'package_type'         => 'package',
			'shipping_amount'      => array(
				'amount'   => 12.5,
				'currency' => 'usd',
			),
		);
	}

}
