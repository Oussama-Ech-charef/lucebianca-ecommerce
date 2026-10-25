<?php

namespace App\Services;

use App\Models\Order;
use App\Repositories\PaymentAttemptRepository;

/** Applies an authenticated Stripe snapshot or API response without making network requests. */
final class StripeSessionReconciler
{
    public const EVENT_TYPES = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    private StripePaymentService $stripe;
    private ?OrderService $orders;
    private ?PaymentAttemptRepository $attempts = null;

    public function __construct(?StripePaymentService $stripe = null, ?OrderService $orders = null)
    {
        $this->stripe = $stripe ?? new StripePaymentService();
        $this->orders = $orders;
    }

    /** The caller must authenticate the raw webhook or obtain this object from Stripe's API. */
    public function reconcileVerifiedSession(array $session, ?string $eventType = null): ?Order
    {
        if ($eventType !== null && !in_array($eventType, self::EVENT_TYPES, true)) {
            return null;
        }
        $metadata = $session['metadata'] ?? null;
        if (!is_array($metadata) || !isset($metadata['attempt_reference'], $metadata['order_id'])) {
            // The same Stripe account can contain Checkout Sessions from another application.
            return null;
        }
        $reference = $metadata['attempt_reference'];
        $orderId = $metadata['order_id'];
        if (!is_string($reference) || !is_string($orderId) || !ctype_digit($orderId)
            || (int) $orderId < 1 || strlen($reference) > 80
            || preg_match('/^LB-' . (int) $orderId . '-\d+$/D', $reference) !== 1
            || !is_string($session['id'] ?? null)) {
            throw new \InvalidArgumentException('Invalid Stripe Session identity.');
        }

        $this->attempts ??= new PaymentAttemptRepository();
        $attempt = $this->attempts->findByReference($reference, false);
        if ($attempt === null) {
            return null;
        }
        if ((int) $attempt['order_id'] !== (int) $orderId || $attempt['currency'] !== 'mad') {
            throw new \InvalidArgumentException('Stripe Session belongs to another order.');
        }
        $this->orders ??= new OrderService($this->stripe);
        $order = $this->orders->getOrder((int) $orderId);
        if ($order === null) {
            return null;
        }
        $this->stripe->validateSession($session, $order, $attempt);

        $status = $session['status'] ?? null;
        $paymentStatus = $session['payment_status'] ?? null;
        if (!in_array($status, ['open', 'complete', 'expired'], true)
            || !in_array($paymentStatus, ['unpaid', 'paid', 'no_payment_required'], true)
            || (isset($session['expires_at']) && (!is_int($session['expires_at']) || $session['expires_at'] < 1))) {
            throw new \InvalidArgumentException('Invalid Stripe Session state.');
        }

        $target = null;
        if ($status === 'complete' && ($paymentStatus === 'paid'
            || ($paymentStatus === 'no_payment_required' && $session['amount_total'] === 0))) {
            $target = 'paid';
        } elseif ($status === 'expired' && $paymentStatus === 'unpaid') {
            $target = 'failed';
        } elseif ($eventType === 'checkout.session.async_payment_failed'
            && $status === 'complete' && $paymentStatus === 'unpaid') {
            $target = 'failed';
        }

        $intent = $session['payment_intent'] ?? null;
        if (is_array($intent)) {
            $intent = $intent['id'] ?? null;
        }
        if ($intent !== null && (!is_string($intent) || preg_match('/^pi_[A-Za-z0-9_]+$/D', $intent) !== 1)) {
            throw new \InvalidArgumentException('Invalid Stripe payment identifier.');
        }
        if ($target === 'paid' && $session['amount_total'] > 0 && $intent === null) {
            throw new \InvalidArgumentException('Paid Stripe Session has no payment identifier.');
        }

        // A signed webhook can arrive before an ambiguous create response is saved.
        // Binding is immutable and uses the same order-before-attempt lock order.
        $this->attempts->bindProviderReference($reference, $session['id'], $session['expires_at'] ?? null);

        // Completion alone is not proof of payment. An open failed attempt may
        // still be payable, so it cannot release its local stock reservation.
        if ($target === null || ($target === 'failed' && $attempt['status'] === 'paid')) {
            return $this->orders->getOrder((int) $orderId);
        }

        return $this->orders->applyCardPaymentResult(
            (int) $orderId,
            $reference,
            $target,
            $intent ?? ($target === 'paid' ? $session['id'] : null),
            $session,
            $eventType
        );
    }
}
