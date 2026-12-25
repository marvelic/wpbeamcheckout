<?php
/**
 * Ajax class
 *
 * @package Marvelic\BeamCheckout
 */

namespace Marvelic\BeamCheckout\Ajax;

defined( 'ABSPATH' ) || exit();

/**
 * Class Ajax
 *
 * @package Marvelic\BeamCheckout
 * @since   1.0.0
 */
class Main {
	/**
	 * Ajax constructor.
	 *
	 * @param \Marvelic\BeamCheckout\Actions\Reconcile $reconcile Completes paid orders.
	 */
	public function __construct( \Marvelic\BeamCheckout\Actions\Reconcile $reconcile ) {
		new Order( $reconcile );
	}
}
