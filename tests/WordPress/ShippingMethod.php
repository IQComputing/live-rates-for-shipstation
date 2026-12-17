<?php
/**
 * Ensure the shipping method works as expected.
 */
namespace IQLRSS\Tests\WordPress;
use PHPUnit\Framework as PHPUnit;

class ShippingMethod extends PHPUnit\TestCase {

	/**
	 * Core Shipping Method
	 *
	 * @var \IQLRSS\Core\Shipping_Method_Shipstation
	 */
	protected $coreMethod;


	/**
	 * The shipping method initializes its current WooCommerce identity.
	 */
	public function test_method_properties() {
		$this->assertSame( 'iqlrss_shipstation', $this->coreMethod->id );
		$this->assertSame( 'Live Rates for ShipStation', $this->coreMethod->method_title );
		$this->assertContains( 'shipping-zones', $this->coreMethod->supports );
		$this->assertArrayHasKey( 'services', $this->coreMethod->instance_form_fields );
	}


	/**
	 * Setup the test case.
	 *
	 * @return void
	 */
	protected function setUp(): void {

		$this->coreMethod = new \IQLRSS\Core\Shipping_Method_Shipstation();

	}

}
