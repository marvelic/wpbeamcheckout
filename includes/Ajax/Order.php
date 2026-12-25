<?php
/**
 * Ajax Order class
 *
 * @package Marvelic\BeamCheckout
 */

namespace Marvelic\BeamCheckout\Ajax;

use Marvelic\BeamCheckout\Actions\Reconcile;
use Marvelic\BeamCheckout\Entities\BeamCheckoutEntity;

defined('ABSPATH') || exit();

/**
 * Class Ajax Order
 *
 * @package Marvelic\BeamCheckout
 * @since   1.0.0
 */
class Order extends Base
{
    /**
     * Prefix for actions
     *
     * @var string
     */
    const PREFIX = 'beamcheckout_order';

    /**
     * Ajax for wc api (registration with prefix)
     *
     * @var array
     */
    const ACTIONS = array(
        'webhook',
    );

    /**
     * @var Reconcile
     */
    protected Reconcile $reconcile;

    /**
     * @param Reconcile $reconcile Completes the order when the payment checks out.
     */
    public function __construct(Reconcile $reconcile)
    {
        $this->reconcile = $reconcile;

        parent::__construct();
    }

    /**
     * Webhook endpoint.
     *
     * V1 `payment_link.paid` carries the payment link itself, so it can complete the order directly.
     * V0 `purchase.succeeded` (stores that have not switched their webhook in Lighthouse yet) only
     * tells us to go and look the payment link up.
     */
    public function webhook()
    {
        $body  = (string) file_get_contents('php://input');
        $event = $this->header('X_BEAM_EVENT');

        // Log only what is needed to diagnose delivery problems. Never the body (customer data / PII,
        // see Beam go-live checklist), the full $_SERVER or the signature itself.
        beamcheckout()->log(
            array(
                'event'           => 'webhook received',
                'remote_addr'     => $this->header('REMOTE_ADDR', ''),
                'forwarded_for'   => $this->header('X_FORWARDED_FOR'),
                'user_agent'      => $this->header('USER_AGENT'),
                'method'          => $this->header('REQUEST_METHOD', ''),
                'beam_event'      => $event,
                'notification_id' => $this->header('X_BEAM_WEBHOOK_NOTIFICATION_ID'),
                'body_bytes'      => strlen($body),
            )
        );

        $version = $this->verify_signature($body);

        if (!$version) {
            $this->respond(401, 'signature is invalid');
        }

        $data = json_decode($body, true);

        if (!is_array($data) || ($data['merchantId'] ?? null) !== beamcheckout()->get_option('merchant_id')) {
            $this->respond(400, 'data is invalid');
        }

        // Acknowledge events we never act on (charge.*, refund.*, ...) so Beam does not retry them.
        // ponytail: V0 branch, delete it with verify_signature()'s after Beam closes V0 on 1 July 2027.
        if ('v1' === $version ? 'payment_link.paid' !== $event : 'complete' !== ($data['state'] ?? '')) {
            $this->respond(200, 'ignored');
        }

        $link_id = $data['v1' === $version ? 'paymentLinkId' : 'purchaseId'] ?? '';
        $entity  = is_string($link_id) && '' !== $link_id ? BeamCheckoutEntity::get_order_by_purchase_id($link_id) : false;

        if (!$entity || $entity->order()->get_payment_method() !== beamcheckout()->get_option('plugin_id')) {
            // Not 2xx: Beam retries, which helps if the order is not saved yet.
            $this->respond(404, 'order not found');
        }

        $paid = 'v1' === $version
            ? $this->reconcile->complete_if_paid($entity->order()->get_id(), $data, 'webhook')
            : $this->reconcile->reconcile($entity->order(), 'webhook V0');

        if (null === $paid) {
            $this->respond(503, 'try again later');
        }

        $this->respond(200, $paid ? 'payment complete' : 'payment does not match the order');
    }

    /**
     * Which Beam API version signed this body.
     *
     * @param string $body Raw request body.
     * @return string 'v1', 'v0', or '' when no signature is valid.
     */
    protected function verify_signature(string $body): string
    {
        $key = base64_decode((string) beamcheckout()->get_option('private_key'));

        // Without a configured HMAC key anyone could compute a valid signature.
        if (!is_string($key) || '' === $key) {
            return '';
        }

        if (hash_equals(base64_encode(hash_hmac('sha256', $body, $key, true)), $this->header('X_BEAM_SIGNATURE'))) {
            return 'v1';
        }

        return hash_equals(hash_hmac('sha256', $body, $key), $this->header('X_HUB_SIGNATURE')) ? 'v0' : '';
    }

    /**
     * @param string $name   Name in $_SERVER without the prefix.
     * @param string $prefix HTTP_ for request headers.
     * @return string
     */
    protected function header(string $name, string $prefix = 'HTTP_'): string
    {
        return sanitize_text_field(wp_unslash($_SERVER[$prefix . $name] ?? ''));
    }

    /**
     * Log the outcome, answer Beam and stop.
     *
     * @param int    $status  HTTP status. Beam retries anything that is not 2xx.
     * @param string $message Message.
     */
    protected function respond(int $status, string $message)
    {
        beamcheckout()->log(array('event' => 'webhook answered', 'status' => $status, 'message' => $message));
        wp_send_json(array('success' => $status < 300, 'message' => $message), $status);
    }
}
