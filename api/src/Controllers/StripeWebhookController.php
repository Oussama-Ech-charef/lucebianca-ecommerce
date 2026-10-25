<?php

namespace App\Controllers;

use App\Core\ConflictException;
use App\Core\ErrorLogger;
use App\Core\Request;
use App\Services\StripePaymentService;
use App\Services\StripeSessionReconciler;

/** Public server-to-server endpoint; Stripe signatures replace browser CSRF tokens. */
final class StripeWebhookController extends Controller
{
    private StripePaymentService $stripe;
    private ?StripeSessionReconciler $reconciler;

    public function __construct(?StripePaymentService $stripe = null, ?StripeSessionReconciler $reconciler = null)
    {
        $this->stripe = $stripe ?? new StripePaymentService();
        $this->reconciler = $reconciler;
    }

    public function handle(Request $request): never
    {
        try {
            $signature = $request->header('Stripe-Signature', '');
            if (!is_string($signature)) {
                throw new \InvalidArgumentException('Invalid webhook signature.');
            }
            $event = $this->stripe->verifyWebhook($request->rawBody(), $signature);
        } catch (\InvalidArgumentException) {
            $this->error('Invalid Stripe webhook.', 400);
        } catch (\RuntimeException) {
            $this->error('Stripe webhook verification is not configured.', 503);
        }

        if (!in_array($event['type'], StripeSessionReconciler::EVENT_TYPES, true)) {
            $this->json(['received' => true]);
        }
        $session = $event['data']['object'] ?? null;
        if (!is_array($session)) {
            $this->error('Invalid Stripe webhook.', 400);
        }
        try {
            $this->reconciler ??= new StripeSessionReconciler($this->stripe);
            $this->reconciler->reconcileVerifiedSession($session, $event['type']);
        } catch (\InvalidArgumentException | ConflictException) {
            $this->error('Stripe Session does not match the payment attempt.', 400);
        } catch (\Throwable $exception) {
            ErrorLogger::logEvent('error', 'Stripe webhook processing failed', $request, [
                'exception' => $exception::class,
            ]);
            $this->error('Stripe webhook processing is temporarily unavailable.', 500);
        }
        $this->json(['received' => true]);
    }
}
