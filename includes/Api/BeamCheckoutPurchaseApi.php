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

        // Beam refuses the whole link when one payment method is not enabled for the merchant or the total is
        // below that method's minimum. Leave that method out so the customer can still pay with the others.
        while (true) {
            // Same order + same content = same key, so pressing "Place order" again after a timeout returns
            // the link Beam already made instead of a second payable one. The previous link id is part of the
            // key because a replaced (disabled/expired) link must not be handed back.
            $idempotency_key = hash(
                'sha256',
                $order->order()->get_order_key() . '|' . $order->get_purchase_id() . '|' . wp_json_encode($body)
            );

            try {
                $response = $this->request('payment-links', 'POST', $body, $idempotency_key);
                break;
            } catch (Exception $e) {
                $link_settings = 400 === $e->getCode() ? $this->without_refused_method($body['linkSettings'], $e->getMessage()) : array();

                if (!$link_settings) {
                    throw $e;
                }

                $body['linkSettings'] = $link_settings;
            }
        }

        if (empty($response['id']) || empty($response['url'])) {
            throw new Exception(__('Beam did not return a payment link', 'woocommerce-gateway-beamcheckout'));
        }

        $order->set_purchase_id($response['id']);
        $order->set_payment_link($response['url']);

        return esc_url_raw($response['url']);
    }

    /**
     * Remove the payment method that Beam names in its error message.
     *
     * ponytail: Beam has no error code per method, only text. An unknown text changes nothing and the error is
     * reported as before; use a code here if Beam adds one.
     *
     * @param array $link_settings
     * @param string $error Response body of the refused request.
     * @return array The remaining settings, empty when there is nothing (left) to try.
     */
    protected function without_refused_method(array $link_settings, string $error): array
    {
        $message = json_decode($error, true)['message'] ?? '';

        if (!is_string($message)) {
            return array();
        }

        if (preg_match('/installments? \(period=(\d+)\)/i', $message, $match)) {
            $period = "installments{$match[1]}m";

            if (!isset($link_settings['cardInstallments'][$period])) {
                return array();
            }

            unset($link_settings['cardInstallments'][$period]);

            // Only "isEnabled" is left: no installment plan fits this total.
            if (count($link_settings['cardInstallments']) < 2) {
                unset($link_settings['cardInstallments']);
            }

            return $link_settings;
        }

        $names = array(
            'cardInstallments' => '/installment/i',
            'card' => '/\bcard\b/i',
            'buyNowPayLater' => '/bnpl|buy ?now/i',
            'eWallets' => '/wallet/i',
            'mobileBanking' => '/(mobile|internet) ?banking/i',
            'qrPromptPay' => '/prompt ?pay|\bqr\b/i',
        );

        foreach ($names as $method => $pattern) {
            if (preg_match($pattern, $message)) {
                if (!isset($link_settings[$method])) {
                    return array();
                }

                unset($link_settings[$method]);

                return $link_settings;
            }
        }

        return array();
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
