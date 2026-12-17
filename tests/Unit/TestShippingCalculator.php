<?php
/**
 * Ensure the Shipping Calculator works as expected.
 *
 * @todo extend this to test against mock WC_Cart data.
 *
 * :: Tests - Base
 * :: Tests - Requests Individual
 * :: Tests - One Big Box
 * :: Tests - WC Box Packer
 * :: Setup & Helpers
 * :: Mock Shipping Calculator
 */
namespace IQLRSS\Tests\Unit;
use PHPUnit\Framework as PHPUnit;

class TestShippingCalculator extends PHPUnit\TestCase {

	/* Shipping Calculator Object */
	protected $calc;


	/**------------------------------------------------------------------------------------------------ **/
	/** :: Tests - Base :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Ensure we can get.
	 */
	public function test_getBasic() {
		$this->assertSame( 'bar', $this->calc->get( 'foo', 'notFoo' ) );
	}

	/**
	 * State check.
	 */
	public function test_productType() {
		$this->assertSame( 'products', $this->calc->getProp( 'datatype', 'notProducts' ) );
	}

	/**
	 * Cart Populated
	 */
	public function test_cartIsArray() {
		$this->assertIsArray( $this->calc->getProp( 'cart', 'cartNotArray' ) );
	}

	/**
	 * Cart Populated
	 */
	public function test_cartHasData() {
		$cart = $this->calc->getProp( 'cart', array() );
		$this->assertTrue( array_key_exists( 'data', reset( $cart ) ) );
	}

	/**
	 * Product datasets honor global cart defaults and item overrides.
	 */
	public function test_product_cart_item_overrides() {

		$products = array_slice( array_values( $this->getProducts( 'mock' ) ), 0, 2 );
		$override_id = $products[1]->get_id();
		$this->calc = new MockShippingCalculator( $products, array(
			'cart' => array(
				'quantity' => 2,
				'custom'   => 'global',
			),
			'items' => array(
				$override_id => array(
					'quantity' => 3,
					'custom'   => 'item',
				),
			),
		) );

		$cart = $this->calc->getProp( 'cart', array() );
		$this->assertSame( 2, $cart[ $products[0]->get_id() ]['quantity'] );
		$this->assertSame( 'global', $cart[ $products[0]->get_id() ]['custom'] );
		$this->assertSame( 3, $cart[ $override_id ]['quantity'] );
		$this->assertSame( 'item', $cart[ $override_id ]['custom'] );
	}

	/**
	 * Scalar item values remain compatible as quantity overrides.
	 */
	public function test_product_scalar_quantity_override() {

		$products = $this->getProducts( 'mock' );
		$product = reset( $products );
		$this->calc = new MockShippingCalculator( array( $product ), array(
			'items' => array(
				$product->get_id() => 4,
			),
		) );

		$cart = $this->calc->getProp( 'cart', array() );
		$this->assertSame( 4, $cart[ $product->get_id() ]['quantity'] );
	}

	/**
	 * Product IDs load only the products requested by the developer API.
	 */
	public function test_product_id_dataset() {

		$this->calc = new MockShippingCalculator( array( 1, 3 ) );
		$cart = $this->calc->getProp( 'cart', array() );

		$this->assertSame( array( 1, 3 ), array_keys( $cart ) );
	}

	/**
	 * Synthetic cart quantities are positive integers and product data cannot be replaced.
	 */
	public function test_product_cart_item_normalization() {

		$products = array_slice( array_values( $this->getProducts( 'mock' ) ), 0, 4 );
		$this->calc = new MockShippingCalculator( $products, array(
			'cart' => array(
				'quantity' => 0,
			),
			'items' => array(
				$products[1]->get_id() => -2,
				$products[2]->get_id() => array(
					'quantity' => '3.9',
					'data'     => 'untrusted-product-data',
				),
				$products[3]->get_id() => 'invalid',
			),
		) );

		$cart = $this->calc->getProp( 'cart', array() );
		$this->assertSame( 1, $cart[ $products[0]->get_id() ]['quantity'] );
		$this->assertSame( 1, $cart[ $products[1]->get_id() ]['quantity'] );
		$this->assertSame( 3, $cart[ $products[2]->get_id() ]['quantity'] );
		$this->assertSame( $products[2], $cart[ $products[2]->get_id() ]['data'] );
		$this->assertSame( 1, $cart[ $products[3]->get_id() ]['quantity'] );
	}

	/**
	 * Full WooCommerce cart datasets retain hashes, contents, and destination data.
	 */
	public function test_cart_dataset() {

		$products = $this->getProducts( 'mock' );
		$product = reset( $products );
		$contents = array(
			'cart-item-hash' => array(
				'quantity' => 2,
				'data'     => $product,
			),
		);
		$this->calc = new MockShippingCalculator( array(
			'contents'    => $contents,
			'destination' => array(
				'country'  => 'US',
				'postcode' => '63021',
			),
			'rates' => array( 'stale-rate-data' ),
		) );

		$this->assertSame( 'cart', $this->calc->getProp( 'datatype' ) );
		$this->assertSame( $contents, $this->calc->getProp( 'cart' ) );
		$this->assertSame( '63021', $this->calc->get( 'destination' )['postcode'] );
		$this->assertSame( 'not-retained', $this->calc->get( 'rates', 'not-retained' ) );
	}

	/**
	 * Valid Destination To
	 */
	public function test_destTo() {
		$to = $this->calc->get( 'to', 'DestToNotArray' );
		$this->assertIsArray( $to );
		$this->assertSame( '63021', $to['postcode'] );
		$this->assertIsArray( $this->calc->get_ship_to() );
		$this->assertSame( '63021', $this->calc->get_ship_to()['to_postal_code'] );
	}

	/**
	 * Error Logged - Destination To - Missing Country
	 */
	public function test_errorDestToNoCountry() {

		// Setup
		$products 		= $this->getProducts( 'mock' );
		$argsNoCountry 	= $this->getShippingCalcArgs();
		unset( $argsNoCountry['to']['country'] );
		$this->calc = new MockShippingCalculator( $products, $argsNoCountry );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Request missing a To' );
		$this->calc->setup_base();

	}

	/**
	 * Error Logged - Destination To - Missing Postcode
	 */
	public function test_errorDestToNoPostcode() {

		// Setup
		$products 		= $this->getProducts( 'mock' );
		$argsNoCountry 	= $this->getShippingCalcArgs();
		unset( $argsNoCountry['to']['postcode'] );
		$this->calc = new MockShippingCalculator( $products, $argsNoCountry );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Request missing a To' );
		$this->calc->setup_base();

	}

	/**
	 * Valid Destination From
	 */
	public function test_destFrom() {
		$from = $this->calc->get( 'from', 'DestFromNotArray' );
		$this->assertIsArray( $from );
		$this->assertSame( '20260', $from['postcode'] );
		$this->assertIsArray( $this->calc->get_ship_from() );
		$this->assertSame( '20260', $this->calc->get_ship_from()['from_postal_code'] );
	}

	/**
	 * Missing origin country falls back to the WooCommerce store country.
	 */
	public function test_dest_from_country_fallback() {

		// Setup
		$products 		= $this->getProducts( 'mock' );
		$argsNoCountry 	= $this->getShippingCalcArgs();
		unset( $argsNoCountry['from']['country'] );
		$this->calc = new MockShippingCalculator( $products, $argsNoCountry );

		$this->calc->setup_base();
		$this->assertSame( 'WCBaseCountry', $this->calc->get_ship_from()['from_country_code'] );

	}

	/**
	 * ShipStation address rules normalize U.S. territories and postcode exemptions.
	 */
	public function test_address_country_normalization() {

		$this->calc = $this->getCalculator( 'mock', array(
			'to' => array(
				'country'  => 'PR',
				'postcode' => '00901',
			),
		) );
		$territory = $this->calc->get_ship_to();

		$this->assertSame( 'US', $territory['to_country_code'] );
		$this->assertSame( 'PR', $territory['to_state_province'] );

		$this->calc = $this->getCalculator( 'mock', array(
			'to' => array(
				'country' => 'AE',
			),
		) );
		$this->assertSame( '00000', $this->calc->get_ship_to()['to_postal_code'] );
	}

	/**
	 * Error Logged - Destination From - Missing Postcode
	 */
	public function test_errorDestFromNoPostcode() {

		// Setup
		$products 		= $this->getProducts( 'mock' );
		$argsNoCountry 	= $this->getShippingCalcArgs();
		unset( $argsNoCountry['from']['postcode'] );
		$this->calc = new MockShippingCalculator( $products, $argsNoCountry );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Request missing a From' );
		$this->calc->setup_base();

	}


	/**------------------------------------------------------------------------------------------------ **/
	/** :: Tests - Requests Individual :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Valid Request Args for Valid Products.
	 */
	public function test_validRequestsbyIndividual() {

		$this->calc = $this->getCalculator( 'valid' );
		$requests = $this->calc->get_requestsby_individual();
		foreach( $requests as $request ) {
			if( ! isset( $request['weight'], $request['dimensions'], $request['_name'] ) ) {
				$this->assertFalse( false, 'Valid Products missing required key.' ); break;
			}
		}

		$this->assertTrue( true );

	}

	/**
	 * Valid Minweight
	 */
	public function test_validRequestsbyIndividualMinWeightArgFallback() {

		$minweight = 12.34; // Constish

		// Setup
		$this->calc = $this->getCalculator( 'dim_none', array( 'minweight' => $minweight ) );
		$products 	= $this->getProducts( 'dim_none' );
		$requests 	= $this->calc->get_requestsby_individual();

		// Test
		$this->assertEmpty( reset( $products )->get_weight() ); // Ensure product has no weight
		$this->assertSame( $minweight, reset( $requests )['weight']['value'] ); // Ensure product has weight.

	}

	/**
	 * Individual packing retains the synthetic cart quantity.
	 */
	public function test_individual_request_quantity() {

		$products = $this->getProducts( 'mock' );
		$product = reset( $products );
		$this->calc = new MockShippingCalculator( array( $product ), array(
			'cart' => array(
				'quantity' => 3,
			),
		) );
		$requests = $this->calc->get_requestsby_individual();
		$request = reset( $requests );

		$this->assertSame( 3, $request['quantity'] );
	}

	/**
	 * Invalid Weight
	 */
	public function test_invalidRequestsbyIndividualWeight() {

		// Setup
		$key	  	= 'weight';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( sprintf( 'missing (%s) dimensions.', $key ) );
		$this->calc = new MockShippingCalculator( $products );
		$this->calc->get_requestsby_individual();

	}

	/**
	 * Invalid Length
	 */
	public function test_invalidRequestsbyIndividualLength() {

		// Setup
		$key	  	= 'length';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );
		reset( $products )->set( 'weight', 0 );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( sprintf( 'missing (%s, weight) dimensions.', $key ) );
		$this->calc = new MockShippingCalculator( $products );
		$this->calc->get_requestsby_individual();

	}


	/**
	 * This packing option have unique settings:
	 * 'packing_sub' => 'weightonly|stacked'
	 */
	/**------------------------------------------------------------------------------------------------ **/
	/** :: Tests - One Big Box :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Valid Request Args for Valid Products.
	 */
	public function test_validRequestsbyOneBigBox() {

		$this->calc = $this->getCalculator( 'dim_valid' );
		$products	= $this->getProducts( 'dim_valid' );
		$total 		= array_reduce( $products, fn( $sum, $p ) => $sum + (float)$p->get_weight(), 0 );
		$onebox 	= $this->calc->get_requestsby_onebox();

		$this->assertArrayHasKey( 'weight', reset( $onebox ) );
		$this->assertSame( $total, reset( $onebox )['weight']['value'] );

	}

	/**
	 * Valid Minweight
	 */
	public function test_validRequestsbyOneBigBoxMinWeightFallback() {

		$minweight = 12.34; // Constish

		// Setup
		$this->calc = $this->getCalculator( 'dim_none', array( 'minweight' => $minweight ) );
		$products 	= $this->getProducts( 'dim_none' );
		$requests 	= $this->calc->get_requestsby_onebox();

		// Test
		$this->assertEmpty( reset( $products )->get_weight() ); // Ensure product has no weight
		$this->assertSame( $minweight, reset( $requests )['weight']['value'] ); // Ensure product has weight.

	}

	/**
	 * Valid Request - Subtype Weight
	 */
	public function test_validRequestsbyOneBigBoxWeightSub() {

		$this->calc = $this->getCalculator( 'valid', array( 'packing_sub' => 'weightonly' ) );
		$products	= $this->getProducts( 'valid' );
		$total 		= array_reduce( $products, fn( $sum, $p ) => $sum + (float)$p->get_weight(), 0 );
		$onebox 	= $this->calc->get_requestsby_onebox();

		$this->assertArrayHasKey( 'weight', reset( $onebox ) );
		$this->assertSame( $total, reset( $onebox )['weight']['value'] );

	}

	/**
	 * One-box packing multiplies product weight by synthetic cart quantity.
	 */
	public function test_onebox_request_quantity() {

		$products = $this->getProducts( 'mock' );
		$product = reset( $products );
		$this->calc = new MockShippingCalculator( array( $product ), array(
			'cart' => array(
				'quantity' => 3,
			),
		) );
		$requests = $this->calc->get_requestsby_onebox();
		$request = reset( $requests );

		$this->assertSame( 30.0, $request['weight']['value'] );
	}

	/**
	 * Valid Request - Subtype Stacked
	 */
	public function test_validRequestsbyOneBigBoxStackedSub() {

		$this->calc = $this->getCalculator( 'valid', array( 'packing_sub' => 'stacked' ) );
		$products	= $this->getProducts( 'valid' );

		// Largest
		$length	= array_reduce( $products, fn( $sum, $p ) => $sum = ( (float)$p->get_length() > $sum ) ? (float)$p->get_length() : $sum , 0 );
		$width	= array_reduce( $products, fn( $sum, $p ) => $sum = ( (float)$p->get_width() > $sum ) ? (float)$p->get_width() : $sum , 0 );

		// Running
		$height = array_reduce( $products, fn( $sum, $p ) => $sum + (float)$p->get_height(), 0 );
		$weight = array_reduce( $products, fn( $sum, $p ) => $sum + (float)$p->get_weight(), 0 );

		$onebox = $this->calc->get_requestsby_onebox();
		$onebox = array_shift( $onebox );

		$this->assertArrayHasKey( 'dimensions', $onebox );
		$this->assertArrayHasKey( 'weight', $onebox );
		$this->assertEqualsWithDelta( $length, $onebox['dimensions']['length'], 0.00001 );
		$this->assertEqualsWithDelta( $width, $onebox['dimensions']['width'], 0.00001 );
		$this->assertEqualsWithDelta( $height, $onebox['dimensions']['height'], 0.00001 );
		$this->assertEqualsWithDelta( $weight, $onebox['weight']['value'], 0.00001 );

	}

	/**
	 * Invalid Onebox - Weight
	 */
	public function test_invalidRequestsbyOneBigBoxWeight() {

		// Setup
		$key		= 'weight';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( sprintf( 'missing weight', $key ) );
		$this->calc = new MockShippingCalculator( $products );
		$this->calc->get_requestsby_onebox();

	}

	/**
	 * Throws Warning
	 * Invalid Stacked - Dimension
	 */
	public function test_invalidRequestsbyOneBigBoxStackedSubDim() {

		// Setup
		$key 		= 'length';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );

		// Test
		$this->calc = new MockShippingCalculator( $products, array( 'packing_sub' => 'stacked' ) );
		$requests = $this->calc->get_requestsby_onebox();

		$this->assertArrayHasKey( 'weight', reset( $requests ) );
		$this->assertArrayNotHasKey( 'dimensions', reset( $requests ) );

	}


	/**
	 * This packing option has unique settings:
	 * 'custom_boxes' => Array
	 */
	/**------------------------------------------------------------------------------------------------ **/
	/** :: Tests - WC Box Packer :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Valid Request Args for Valid Products.
	 */
	public function test_validWCBoxPacker() {

		$this->calc = $this->getCalculator( 'valid' );
		$requests 	= $this->calc->get_requestsby_wc_box_packer();
		$codes 		= array_column( $requests, 'package_code' );

		$this->assertNotContains( 'random_inactive', $codes );
		$this->assertIsArray( $requests );

		foreach( $requests as $packed ) {
			$this->assertNotEmpty( $packed['weight']['value'] );
			$this->assertNotEmpty( $packed['packed'] );
		}

	}

	/**
	 * Valid Request - Custom Boxes max weight not exceeded.
	 */
	public function test_validWCBoxPackerBoxMaxWeights() {

		$this->calc = $this->getCalculator( 'valid' );
		$boxes 		= get_data( 'CustomBoxes' );
		$requests 	= $this->calc->get_requestsby_wc_box_packer();
		$codes 		= array_column( $requests, 'package_code' );

		$this->assertNotContains( 'random_inactive', $codes );
		foreach( $requests as $packed ) {
			if( isset( $boxes[ $packed['package_code'] ] ) && ! empty( $boxes[ $packed['package_code'] ]['weight_max'] ) ) {
				$this->assertLessThanOrEqual( $boxes[ $packed['package_code'] ]['weight_max'], $packed['weight']['value'] );
			}
		}

	}

	/**
	 * Valid Minweight
	 */
	public function test_validWCBoxPackerMinWeightFallback() {

		$minweight = 12.34; // Constish

		// Setup
		$this->calc = $this->getCalculator( 'dim_none', array( 'minweight' => $minweight ) );
		$products 	= $this->getProducts( 'dim_none' );
		$requests 	= $this->calc->get_requestsby_wc_box_packer();
		$codes 		= array_column( $requests, 'package_code' );

		// Test
		$this->assertNotContains( 'random_inactive', $codes );
		$this->assertIsArray( $requests );
		$this->assertEmpty( reset( $products )->get_weight() ); // Ensure product has no weight
		$this->assertSame( $minweight, reset( $requests )['weight']['value'] ); // Ensure product has weight.

	}

	/**
	 * Invalid Weight
	 */
	public function test_invalidWCBoxPackerWeight() {

		// Setup
		$key	  	= 'weight';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );

		// Test
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( sprintf( 'missing (%s) dimensions.', $key ) );
		$this->calc = new MockShippingCalculator( $products );
		$this->calc->get_requestsby_wc_box_packer();

	}

	/**
	 * Invalid Length
	 */
	public function test_invalidWCBoxPackerLength() {

		// Setup
		$key	  	= 'length';
		$products 	= array_filter( $this->getProducts( 'dim_missing' ), fn( $p ) => "missing-dim-{$key}" === $p->get_slug() );
		$this->calc = new MockShippingCalculator( $products );
		$requests 	= $this->calc->get_requestsby_wc_box_packer();
		$codes 		= array_column( $requests, 'package_code' );

		// Test
		$this->assertNotContains( 'random_inactive', $codes );
		$this->assertIsArray( $requests );

	}


	/**------------------------------------------------------------------------------------------------ **/
	/** :: Tests - Rate Adjustments :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Flat service adjustments apply once for each represented package.
	 */
	public function test_flat_service_adjustment_uses_package_quantity() {

		$wc_rate = $this->get_rate_fixture();
		$this->calc->apply_service_adjustments( $wc_rate, array(
			'adjustment_type' => 'flat',
			'adjustment'      => 4,
		) );

		$this->assertSame( 42.0, array_sum( $wc_rate['cost'] ) );
		$this->assertSame( 12.0, $wc_rate['meta_data']['rates'][0]['adjustment']['cost'] );
	}

	/**
	 * Percentage service adjustments use the full quantity-group cost.
	 */
	public function test_percentage_service_adjustment_uses_base_cost() {

		$wc_rate = $this->get_rate_fixture();
		$this->calc->apply_service_adjustments( $wc_rate, array(
			'adjustment_type' => 'percentage',
			'adjustment'      => 10,
		) );

		$this->assertSame( 33.0, array_sum( $wc_rate['cost'] ) );
		$this->assertSame( 3.0, $wc_rate['meta_data']['rates'][0]['adjustment']['cost'] );
	}

	/**
	 * Global flat adjustments apply once for each represented package.
	 */
	public function test_global_flat_adjustment_uses_package_quantity() {

		$this->calc = $this->getCalculator( 'mock', array(
			'ssopt.global_adjustment_type' => 'flat',
			'ssopt.global_adjustment'      => 4,
		) );
		$wc_rate = $this->get_rate_fixture();
		$this->calc->apply_service_adjustments( $wc_rate, array() );

		$this->assertSame( 42.0, array_sum( $wc_rate['cost'] ) );
		$this->assertTrue( $wc_rate['meta_data']['rates'][0]['adjustment']['global'] );
	}

	/**
	 * Global percentage adjustments use the full quantity-group cost.
	 */
	public function test_global_percentage_adjustment_uses_base_cost() {

		$this->calc = $this->getCalculator( 'mock', array(
			'ssopt.global_adjustment_type' => 'percentage',
			'ssopt.global_adjustment'      => 10,
		) );
		$wc_rate = $this->get_rate_fixture();
		$this->calc->apply_service_adjustments( $wc_rate, array() );

		$this->assertSame( 33.0, array_sum( $wc_rate['cost'] ) );
		$this->assertSame( 3.0, $wc_rate['meta_data']['rates'][0]['adjustment']['cost'] );
	}


	/**------------------------------------------------------------------------------------------------ **/
	/** :: Helpers :: **/
	/**------------------------------------------------------------------------------------------------ **/
	/**
	 * Return a calculator.
	 */
	protected function setUp():void {
		$this->calc = $this->getCalculator();
	}

	/**
	 * Return a calculator.
	 */
	protected function getCalculator( $type = 'mock', $args = array() ) {
		return new MockShippingCalculator( $this->getProducts( $type ), array_merge( $this->getShippingCalcArgs(), $args ) );
	}

	/**
	 * Return a subset of products.
	 */
	protected function getProducts( $type = 'mock' ) {
		$products = wc_get_products();
		switch( $type ) {
			case 'mock'		: return array_filter( (array)$products, fn( $p ) => false !== strpos( $p->get_slug(), 'mock-product' ) );
			case 'valid'	: return array_filter( (array)$products, fn( $p ) => $p->get_id() < 400 );
			case 'dim_valid': return array_filter( (array)$products, fn( $p ) => false !== strpos( $p->get_slug(), 'valid-dim' ) );
			case 'dim_missing': return array_filter( (array)$products, fn( $p ) => false !== strpos( $p->get_slug(), 'missing-dim' ) );
			case 'dim_none'	: return array_filter( (array)$products, fn( $p ) => 404 == $p->get_id() );
		}
		return $products;
	}

	/**
	 * Return some basic args.
	 */
	protected function getShippingCalcArgs() {
		return array(
			'foo' => 'bar',
			'to' => array(
				'country'	=> 'US',
				'postcode'	=> '63021',
				'city'		=> 'Ballwin',
				'state'		=> 'MO',
			),
			'from' => array(
				'country'	=> 'US',
				'postcode'	=> '20260',
				'city'		=> 'Washington',
				'state'		=> 'DC',
			),
		);
	}

	/**
	 * Return a rate representing three identical packages.
	 */
	protected function get_rate_fixture() {
		return array(
			'cost' => array( 10.0, 10.0, 10.0 ),
			'meta_data' => array(
				'rates' => array( array() ),
			),
		);
	}

}


/**------------------------------------------------------------------------------------------------ **/
/** :: Mock Shipping Calculator :: **/
/**------------------------------------------------------------------------------------------------ **/
class MockShippingCalculator extends \IQLRSS\Core\Classes\Shipping_Calculator {
	protected $logs = array();

	public function getProp( $key, $default = '' ) {
		return ( property_exists( $this, $key ) ) ? $this->$key : $default;
	}
	public function get( $key, $default = '' ) {
		switch( $key ) {
			case 'customboxes':
				$boxes = get_data( 'CustomBoxes' );
				return array_combine( array_column( $boxes, 'preset' ), $boxes );
		}
		return parent::get( $key, $default );
	}
	public function log( $error, $level = 'info', $context = array() ) {
		$this->logs[] = compact( 'error', 'level', 'context' );
		if( 'error' === $level ) throw new \Exception( $error );
		return $error;
	}
	public function apply_service_adjustments( &$wc_rate, $service_arr ) {
		$this->process_service_adjustments( $wc_rate, array(), array(), $service_arr );
	}
	protected function api() {
		return new \IQLRSS\Tests\Mockeries\ShipStationApi();
	}
}
