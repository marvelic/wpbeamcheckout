<?php
/**
 * Payment link API class
 *
 * @package Marvelic\BeamCheckout
 */

namespace Marvelic\BeamCheckout\Api;

use Exception;
use Marvelic\BeamCheckout\Entities\BeamCheckoutEntity;

defined('ABSPATH') || exit();

/**
 * Beam API V1 payment links (the successor of the V0 "purchase").
 *
 * @see https://docs.beamcheckout.com/payment-links/payment-links-api
 *
 * @package Marvelic\BeamCheckout
 * @since   1.0.0
 */
class BeamCheckoutPurchaseApi extends Base
{

    /**
     * Create a payment link for the order and remember its id.
     *
     * @param BeamCheckoutEntity $order
     * @return string Payment link URL.
     * @throws Exception
     */
    public function create(BeamCheckoutEntity $order): string
    {
        $body = $order->get_payment_link_request();

        // Same order + same content = same key, so pressing "Place order" again after a timeout returns
        // the link Beam already made instead of a second payable one. The previous link id is part of the
        // key because a replaced (disabled/expired) link must not be handed back.
        $idempotency_key = hash(
            'sha256',
            $order->order()->get_order_key() . '|' . $order->get_purchase_id() . '|' . wp_json_encode($body)
        );

        $response = $this->request('payment-links', 'POST', $body, $idempotency_key);

        if (empty($response['id']) || empty($response['url'])) {
            throw new Exception(__('Beam did not return a payment link', 'woocommerce-gateway-beamcheckout'));
        }

        $order->set_purchase_id($response['id']);
        $order->set_payment_link($response['url']);

        return esc_url_raw($response['url']);
    }

    /**
     * Read the payment link of the order.
     *
     * The exception code is the HTTP status (0 when there was no response), so the
     * caller can back off on 429 / 5xx / timeouts as Beam's docs require.
     *
     * @param BeamCheckoutEntity $order
     * @return array
     * @throws Exception
     */
    public function fetch(BeamCheckoutEntity $order): array
    {
        if (!$payment_link_id = $order->get_purchase_id()) {
            throw new Exception('No payment link id', 404);
        }

        return $this->request('payment-links/' . rawurlencode($payment_link_id));
    }

    /**
     * Disable the payment link of the order so it can no longer be paid.
     *
     * @param BeamCheckoutEntity $order
     * @throws Exception
     */
    public function disable(BeamCheckoutEntity $order)
    {
        $this->request('payment-links/' . rawurlencode($order->get_purchase_id()) . '/disable', 'PATCH');
    }
}
