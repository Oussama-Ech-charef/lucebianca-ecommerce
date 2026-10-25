<?php

namespace App\Services;

use App\Core\ConflictException;
use App\Models\Order;

/** Pure fulfillment/payment invariants shared by every order mutation. */
final class OrderTransitionPolicy
{
    public static function assertAllowed(Order $current, string $targetStatus, string $targetPayment): void
    {
        if (!in_array($targetStatus, Order::STATUSES, true)
            || !in_array($targetPayment, Order::PAYMENT_STATUSES, true)) {
            throw new ConflictException('Invalid order or payment status.');
        }
        if ($targetPayment === 'paid' && $current->status === 'cancelled' && $current->paymentStatus !== 'paid') {
            throw new ConflictException('A cancelled order cannot be marked paid. Process a refund before cancelling.');
        }
        if ($targetStatus === 'cancelled' && $targetPayment === 'paid') {
            if ($current->paymentStatus === 'paid') {
                throw new ConflictException('Paid orders cannot be cancelled automatically. Process a refund first.');
            }
            throw new ConflictException('An order cannot be cancelled and marked paid in the same update. Cancel unpaid orders or confirm payment separately.');
        }
        if ($current->paymentStatus === 'paid' && $targetPayment !== 'paid') {
            throw new ConflictException('A paid payment cannot be downgraded. Process a refund separately.');
        }
        if ($current->paymentStatus === 'failed' && $targetPayment !== 'failed') {
            throw new ConflictException('A failed payment requires an explicit card-payment retry.');
        }
        $forward = [
            'pending' => ['pending', 'processing', 'shipped', 'delivered', 'cancelled'],
            'processing' => ['processing', 'shipped', 'delivered', 'cancelled'],
            'shipped' => ['shipped', 'delivered'],
            'delivered' => ['delivered'],
            'cancelled' => ['cancelled'],
        ];
        if (!in_array($targetStatus, $forward[$current->status] ?? [], true)) {
            throw new ConflictException('This fulfillment transition is not allowed.');
        }
        if ($targetPayment === 'paid'
            && ($current->inventoryReleasedAt !== null || $current->status === 'cancelled')) {
            throw new ConflictException('A released or cancelled order cannot be marked paid.');
        }
        if (in_array($targetStatus, ['processing', 'shipped', 'delivered'], true)) {
            if ($current->inventoryReleasedAt !== null || $targetPayment === 'failed') {
                throw new ConflictException('Fulfillment requires reserved inventory and a non-failed payment.');
            }
            if ($current->paymentMethod === 'card' && $targetPayment !== 'paid') {
                throw new ConflictException('Card orders must be paid before fulfillment.');
            }
        }
        if ($targetPayment === 'failed' && in_array($current->status, ['shipped', 'delivered'], true)) {
            throw new ConflictException('Shipped or delivered orders cannot release inventory through payment failure.');
        }
    }
}
