<?php
/**
 * Payment reconciliation.
 *
 * Webhooks can fail to arrive (hosting firewall, CDN, bot protection, ...).
 * This class asks the Beam API - an authenticated outbound request made with
 * the merchant's own credentials - whether an unpaid order has actually been
 * paid, and completes the order if (and only if) every check passes.
 * The webhook handler completes orders through the same complete_if_paid().
 *
 * @package Marvelic\BeamCheckout
 */

namespace Marvelic\BeamCheckout\Actions;

use Marvelic\BeamCheckout\Entities\BeamCheckoutEntity;
use WC_Order;

defined('ABSPATH') || exit();

/**
 * Class Reconcile
 *
 * @package Marvelic\BeamCheckout
 */
class Reconcile
{
    /**
     * Action Scheduler hook / group.
     */
    const SCHEDULE_HOOK  = 'beamcheckout_reconcile_orders';
    const SCHEDULE_GROUP = 'beamcheckout';

    /**
     * Run the batch every 5 minutes.
     */
    const INTERVAL = 300;

    /**
     * Statuses in which an order may still be waiting for a payment result.
     * "cancelled" is included on purpose: a customer can pay a QR code after
     * WooCommerce auto-cancelled the order.
     */
    const UNPAID_STATUSES = array('pending', 'on-hold', 'failed', 'cancelled');

    /**
     * Only look at orders created within this window.
     */
    const MAX_ORDER_AGE = 2 * DAY_IN_SECONDS;

    /**
     * Orders older than this are polled less often.
     */
    const FRESH_ORDER_AGE = 2 * HOUR_IN_SECONDS;
    const STALE_RECHECK   = HOUR_IN_SECONDS;

    /**
     * Max orders processed (= max Beam API calls) per batch.
     */
    const BATCH_LIMIT = 25;

    /**
     * Order meta: last time we asked Beam about this order.
     */
    const META_LAST_CHECK = '_beam_checkout_last_reconcile';

    /**
     * Payment link status meaning "paid". REFUNDED and VOIDED links are deliberately not paid.
     */
    const PAID_STATUS = 'PAID';

    /**
     * Back-off when Beam answers 429 / 5xx or does not answer (Beam docs: exponential back-off with jitter).
     */
    const BACKOFF_UNTIL = 'beam_reconcile_backoff_until';
    const BACKOFF_STEP  = 'beam_reconcile_backoff_step';
    const BACKOFF_BASE  = 60;
    const BACKOFF_MAX   = 1800;

    /**
     * Constructor.
     */
    public function __construct()
    {
        // 1. Before WooCommerce auto-cancels an unpaid order, ask Beam first.
        add_filter('woocommerce_cancel_unpaid_order', array($this, 'filter_cancel_unpaid_order'), 10, 2);

        // 2. When the customer comes back to the order-received page.
        add_action('template_redirect', array($this, 'maybe_reconcile_on_return'), 5);

        // 3. Background safety net.
        add_action('init', array($this, 'schedule'), 20);
        add_action(self::SCHEDULE_HOOK, array($this, 'run_batch'));
    }

    /**
     * Don't cancel an unpaid order that Beam reports as paid, or that we could not check right now
     * (WooCommerce asks again at its next run).
     *
     * @param bool     $cancel Whether WooCommerce is about to cancel.
     * @param WC_Order $order  Order.
     *
     * @return bool
     */
    public function filter_cancel_unpaid_order($cancel, $order)
    {
        if (!$cancel || !$order instanceof WC_Order || !$this->is_beam_order($order)) {
            return $cancel;
        }

        return false === $this->reconcile($order, 'before-auto-cancel');
    }

    /**
     * Customer returned from Beam: confirm the payment before the page renders.
     * The order key from the URL must match, exactly like WooCommerce requires.
     */
    public function maybe_reconcile_on_return()
    {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-received')) {
            return;
        }

        global $wp;

        $order_id = absint($wp->query_vars['order-received'] ?? 0);
        $key      = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification

        if (!$order_id || !is_string($key) || '' === $key) {
            return;
        }

        $order = wc_get_order($order_id);

        if (!$order || !hash_equals((string) $order->get_order_key(), $key) || !$this->is_beam_order($order)) {
            return;
        }

        $this->reconcile($order, 'order-received');
    }

    /**
     * Register the recurring job with Action Scheduler (bundled with WooCommerce).
     */
    public function schedule()
    {
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }

        if (!as_has_scheduled_action(self::SCHEDULE_HOOK, array(), self::SCHEDULE_GROUP)) {
            as_schedule_recurring_action(time() + 60, self::INTERVAL, self::SCHEDULE_HOOK, array(), self::SCHEDULE_GROUP);
        }
    }

    /**
     * Check recent unpaid Beam orders against the Beam API.
     */
    public function run_batch()
    {
        if (!beamcheckout()->get_option('enabled')) {
            return;
        }

        $order_ids = wc_get_orders(
            array(
                'status'         => self::UNPAID_STATUSES,
                'payment_method' => beamcheckout()->get_option('plugin_id'),
                'date_created'   => '>' . (time() - self::MAX_ORDER_AGE),
                'meta_key'       => BeamCheckoutEntity::ORDER_META_BEAM_CHECKOUT_PURCHASE_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
                'orderby'        => 'date',
                'order'          => 'DESC',
                // ponytail: an order behind 500 newer unpaid ones is not seen; page through them if a store gets there.
                'limit'          => 500,
                'return'         => 'ids',
            )
        );

        // Least recently checked first, so a burst of new unpaid orders cannot starve the older ones.
        $due = array();

        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);

            if ($order && $this->is_due($order)) {
                $due[$order_id] = (int) $order->get_meta(self::META_LAST_CHECK);
            }
        }

        asort($due);

        foreach (array_keys(array_slice($due, 0, self::BATCH_LIMIT, true)) as $order_id) {
            if ($this->in_backoff()) {
                break;
            }

            $this->reconcile(wc_get_order($order_id), 'scheduler');
        }
    }

    /**
     * Ask Beam whether the order is paid and complete it if all checks pass.
     *
     * @param WC_Order $order  Order.
     * @param string   $source Who triggered the check (for the order note/log).
     *
     * @return bool|null True: the order is paid. False: it is not. Null: could not find out, try again later.
     */
    public function reconcile(WC_Order $order, string $source): ?bool
    {
        if (!$this->is_beam_order($order)) {
            return false;
        }

        if ($order->get_date_paid()) {
            return true;
        }

        $entity = BeamCheckoutEntity::by_order($order);

        if (!$order->has_status(self::UNPAID_STATUSES) || !$entity->get_purchase_id()) {
            return false;
        }

        // Cheap lock: stops page refreshes / overlapping jobs from hammering the API.
        $lock = 'beam_reconcile_' . $order->get_id();

        if ($this->in_backoff() || get_transient($lock)) {
            return null;
        }

        set_transient($lock, 1, 30);

        $order->update_meta_data(self::META_LAST_CHECK, time());
        $order->save_meta_data();

        try {
            $link = beamcheckout()->api('order')->fetch($entity);
        } catch (\Exception $e) {
            $code = (int) $e->getCode();

            // 0 = no response (timeout / DNS / TLS), 429 = rate limited, 5xx = Beam problem: slow down.
            $temporary = 0 === $code || 429 === $code || $code >= 500;

            if ($temporary) {
                $this->register_failure();
            }

            beamcheckout()->log(
                array(
                    'order_id' => $order->get_id(),
                    'source'   => $source,
                    'result'   => 'Beam API check failed',
                    'status'   => $code,
                )
            );

            return $temporary ? null : false;
        }

        $this->reset_backoff();

        return $this->complete_if_paid($order->get_id(), $link, $source);
    }

    /**
     * Complete the order if this payment link proves it was paid. The only place that marks an order as paid.
     *
     * @param int    $order_id Order id.
     * @param array  $link     Payment link, from the Beam API or from a webhook with a verified signature.
     * @param string $source   Who triggered the check (for the order note/log).
     *
     * @return bool|null True: the order is paid. False: it is not. Null: busy, try again later.
     */
    public function complete_if_paid(int $order_id, array $link, string $source): ?bool
    {
        global $wpdb;

        // The webhook, the returning customer and the scheduler can all get here at the same moment.
        $lock = 'beam_' . md5(DB_NAME . $wpdb->prefix . $order_id);

        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock))) {
            return null;
        }

        try {
            $order = $this->read_fresh_order($order_id);

            if (!$order) {
                return false;
            }

            // An order is completed once. If the merchant cancelled or held it after the payment, that stands.
            if ($order->get_date_paid() || $order->is_paid()) {
                return true;
            }

            if (!$order->has_status(self::UNPAID_STATUSES) || !$this->is_valid_paid_link($link, $order)) {
                return false;
            }

            $was_cancelled = $order->has_status('cancelled');

            if (!$order->payment_complete($link['paymentLinkId'])) {
                return null;
            }

            BeamCheckoutEntity::by_order($order)->set_status(self::PAID_STATUS);

            $order->add_order_note(
                sprintf(
                    /* translators: 1: trigger source */
                    __('Beam payment confirmed (%s).', 'woocommerce-gateway-beamcheckout'),
                    $source
                )
            );

            if ($was_cancelled) {
                $order->add_order_note(
                    __('This order had been cancelled before the payment was detected. Please check stock levels.', 'woocommerce-gateway-beamcheckout')
                );
            }

            beamcheckout()->log(
                array(
                    'order_id' => $order_id,
                    'source'   => $source,
                    'result'   => 'completed',
                )
            );

            return true;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Read the order from the database, not from this request's caches: another request may have
     * completed it while we were waiting for Beam.
     *
     * @param int $order_id Order id.
     *
     * @return WC_Order|false
     */
    protected function read_fresh_order(int $order_id)
    {
        clean_post_cache($order_id);

        $order_cache = 'Automattic\WooCommerce\Caches\OrderCache';

        if (class_exists($order_cache)) {
            wc_get_container()->get($order_cache)->remove($order_id);
        }

        // Only exists on the custom order tables data store; WC_Data_Store ignores the call elsewhere.
        \WC_Data_Store::load('order')->clear_cached_data(array($order_id));

        return wc_get_order($order_id);
    }

    /**
     * Verify the payment link is paid and belongs to this order.
     *
     * @param array    $link  Payment link.
     * @param WC_Order $order Order.
     *
     * @return bool
     */
    protected function is_valid_paid_link(array $link, WC_Order $order): bool
    {
        if (self::PAID_STATUS !== ($link['status'] ?? '')) {
            return false;
        }

        $entity = BeamCheckoutEntity::by_order($order);

        $checks = array(
            'merchantId'    => (string) beamcheckout()->get_option('merchant_id') === ($link['merchantId'] ?? null),
            'paymentLinkId' => (string) $entity->get_purchase_id() === ($link['paymentLinkId'] ?? null),
            'referenceId'   => (string) $order->get_id() === ($link['order']['referenceId'] ?? null),
            'netAmount'     => $entity->get_net_amount() === ($link['order']['netAmount'] ?? null),
            'currency'      => $order->get_currency() === ($link['order']['currency'] ?? null),
        );

        $failed = array_keys($checks, false, true);

        if ($failed) {
            beamcheckout()->log(
                array(
                    'order_id' => $order->get_id(),
                    'result'   => 'Beam reports paid but validation failed - order NOT changed',
                    'failed'   => $failed,
                )
            );

            return false;
        }

        return true;
    }

    /**
     * Is this order due for a check in the scheduled batch?
     *
     * @param WC_Order $order Order.
     *
     * @return bool
     */
    protected function is_due(WC_Order $order): bool
    {
        $created = $order->get_date_created();

        if (!$created || (time() - $created->getTimestamp()) < self::FRESH_ORDER_AGE) {
            return true;
        }

        $last = (int) $order->get_meta(self::META_LAST_CHECK);

        return (time() - $last) >= self::STALE_RECHECK;
    }

    /**
     * @return bool
     */
    protected function in_backoff(): bool
    {
        return (int) get_transient(self::BACKOFF_UNTIL) > time();
    }

    /**
     * Exponential back-off with jitter: 1, 2, 4 ... up to 30 minutes.
     */
    protected function register_failure()
    {
        $step = min(10, (int) get_transient(self::BACKOFF_STEP));
        $wait = min(self::BACKOFF_MAX, self::BACKOFF_BASE * (2 ** $step));
        $wait += wp_rand(0, (int) ($wait / 4));

        set_transient(self::BACKOFF_UNTIL, time() + $wait, $wait);
        set_transient(self::BACKOFF_STEP, $step + 1, HOUR_IN_SECONDS);
    }

    protected function reset_backoff()
    {
        delete_transient(self::BACKOFF_UNTIL);
        delete_transient(self::BACKOFF_STEP);
    }

    /**
     * @param WC_Order $order Order.
     *
     * @return bool
     */
    protected function is_beam_order(WC_Order $order): bool
    {
        return $order->get_payment_method() === beamcheckout()->get_option('plugin_id');
    }
}
