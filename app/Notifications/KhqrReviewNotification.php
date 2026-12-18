<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class KhqrReviewNotification extends Notification
{
    public function __construct(private readonly int $orderId, private readonly string $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'khqr_review';
    }

    public function toArray(object $notifiable): array
    {
        return ['order_id' => $this->orderId, 'message' => $this->message];
    }
}
