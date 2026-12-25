<?php

namespace Marvelic\BeamCheckout\Entities;

use WC_Order;


class BeamCheckoutEntity
{

    /**
     * Beam payment link id. The key keeps its V0 name ("purchase id") so existing orders still match.
     */
    const ORDER_META_BEAM_CHECKOUT_PURCHASE_ID = '_beam_checkout_purchase_id';
    /**
     *
     */
    const ORDER_META_BEAM_CHECKOUT_PAYMENT_LINK = '_is_beam_checkout_payment_link';
    /**
     *
     */
    const ORDER_META_BEAM_CHECKOUT_STATUS = '_is_beam_checkout_status';


    /**
     * @var WC_Order|null
     */
    protected ?WC_Order $order = null;


    /**
     * @param $order
     * @return BeamCheckoutEntity
     */
    public static function by_order($order): BeamCheckoutEntity
    {
        $instance = new self();
        $instance->order = wc_get_order($order);
        return $instance;
    }

    /**
     * @param string $purchase_id
     *
     * @return false|BeamCheckoutEntity
     */
    public static function get_order_by_purchase_id(string $purchase_id)
    {
        // $orders = wc_get_orders([
        //     'purchase_id' => $purchase_id,
        //     'type' => wc_get_order_types()
        // ]);
        $orders = wc_get_orders([
            'meta_key' => '_beam_checkout_purchase_id',
            'meta_value' => $purchase_id,
            'type' => wc_get_order_types()
        ]);

        if ($orders) {
            return self::by_order($orders[0]);
        }

        return false;
    }

    /**
     * @return WC_Order|null
     */
    public function order(): ?WC_Order
    {
        return $this->order;
    }


    /**
     * @return string|null
     */
    public function get_purchase_id(): ?string
    {
        return $this->order->get_meta(self::ORDER_META_BEAM_CHECKOUT_PURCHASE_ID);
    }

    /**
     * @return string|null
     */
    public function get_payment_link(): ?string
    {
        return $this->order->get_meta(self::ORDER_META_BEAM_CHECKOUT_PAYMENT_LINK);
    }

    /**
     * @return string|null
     */
    public function get_status(): ?string
    {
        return $this->order->get_meta(self::ORDER_META_BEAM_CHECKOUT_STATUS);
    }


    /**
     * @param $purchase_id
     * @return mixed
     */
    public function set_purchase_id($purchase_id)
    {
        $this->order->update_meta_data(self::ORDER_META_BEAM_CHECKOUT_PURCHASE_ID, sanitize_text_field(wp_unslash($purchase_id)));
        return $this->order->save();
    }

    /**
     * @param $payment_link
     * @return int
     */
    public function set_payment_link(string $payment_link): int
    {
        $this->order->update_meta_data(self::ORDER_META_BEAM_CHECKOUT_PAYMENT_LINK, esc_url_raw($payment_link));

        return  $this->order->save();
    }

    /**
     * @param string $status
     * @return int
     */
    public function set_status(string $status): int
    {
        $this->order->update_meta_data(self::ORDER_META_BEAM_CHECKOUT_STATUS, sanitize_text_field(wp_unslash($status)));

        return  $this->order->save();
    }

    /**
     * Order total in satang, the unit Beam API V1 uses for every amount.
     *
     * @return int
     */
    public function get_net_amount(): int
    {
        return (int) round((float) $this->order->get_total() * 100);
    }

    /**
     * Request body for POST /api/v1/payment-links.
     *
     * @return array
     */
    public function get_payment_link_request(): array
    {
        $order_items = array();
        $names = array();

        foreach ($this->order->get_items(array('line_item', 'shipping', 'fee')) as $item) {
            $total = (float) $item->get_total();
            $quantity = max(1, (int) $item->get_quantity());
            $name = wp_strip_all_tags($item->get_name());

            // Free shipping and free items are only noise on the payment page.
            if ($total <= 0) {
                continue;
            }

            $order_item = array(
                'itemName' => mb_substr($name, 0, 255),
                'price' => (int) round($total / $quantity * 100),
                'quantity' => $quantity,
            );

            $product = $item->is_type('line_item') ? $item->get_product() : null;

            if ($product && $sku = $product->get_sku()) {
                $order_item['sku'] = mb_substr((string) $sku, 0, 255);
            }

            $order_items[] = $order_item;
            $names[] = $item->is_type('line_item') ? $name . '(' . $quantity . ')' : $name;
        }

        $request = array(
            'order' => array(
                'currency' => $this->order->get_currency(),
                'netAmount' => $this->get_net_amount(),
                'referenceId' => (string) $this->order->get_id(),
                'description' => mb_substr(implode(', ', $names), 0, 490),
                'internalNote' => mb_substr((string) beamcheckout()->get_option('channel'), 0, 490),
            ),
            'linkSettings' => $this->get_link_settings(),
            'redirectUrl' => $this->order->get_checkout_order_received_url(),
            // WooCommerce already asked for these. Beam's default for the phone number is true.
            'collectPhoneNumber' => false,
            'collectDeliveryAddress' => false,
        );

        if ($order_items) {
            $request['order']['orderItems'] = $order_items;
        }

        return $request;
    }

    /**
     * Turn the "Supported Payment Methods" setting (V0 names, kept so saved settings still work) into V1
     * linkSettings. Beam turns off every group that is not listed.
     *
     * @return array
     */
    protected function get_link_settings(): array
    {
        $on = array('isEnabled' => true);

        $groups = array(
            'creditCard' => array('card' => $on),
            'eWallet' => array('eWallets' => $on),
            'internetBanking' => array('mobileBanking' => $on),
            'installmentsCc' => array(
                'cardInstallments' => array(
                    'isEnabled' => true,
                    'installments3m' => $on,
                    'installments4m' => $on,
                    'installments6m' => $on,
                    'installments10m' => $on,
                ),
            ),
            'bnpl' => array('buyNowPayLater' => $on),
            'qrThb' => array('qrPromptPay' => $on),
        );

        $methods = beamcheckout()->get_option('supported_payment_methods') ?: array('creditCard', 'eWallet', 'internetBanking', 'qrThb');

        return array_merge(array(), ...array_values(array_intersect_key($groups, array_flip((array) $methods))));
    }
}
