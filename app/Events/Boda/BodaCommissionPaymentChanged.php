<?php

declare(strict_types=1);

namespace App\Events\Boda;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A rider's fee payment changed status, on their user channel. GET the payment stays the source of truth. */
class BodaCommissionPaymentChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $riderUserId = 0;

    /** @var array<string, mixed> */
    public array $payment = [];

    /** @param  array<string, mixed>  $payment  CommissionPayments::view() */
    public function __construct(int $riderUserId, array $payment)
    {
        $this->riderUserId = $riderUserId;
        $this->payment = $payment;
    }

    public function broadcastOn(): array
    {
        return $this->riderUserId > 0 ? [new PrivateChannel('App.Models.User.'.$this->riderUserId)] : [];
    }

    public function broadcastAs(): string
    {
        return 'boda.commission.payment';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['payment' => $this->payment];
    }
}
