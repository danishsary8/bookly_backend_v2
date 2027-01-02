<?php

namespace App\Notifications;

use App\Models\Gift;
use Illuminate\Notifications\Notification;

class LowGiftStockNotification extends Notification
{
    public function __construct(private readonly Gift $gift) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'low_gift_stock';
    }

    public function toArray(object $notifiable): array
    {
        $locale = app()->getLocale();
        $name = match (true) {
            $locale === 'zh-CN' && filled($this->gift->name_zh) => $this->gift->name_zh,
            $locale === 'km' && filled($this->gift->name_km) => $this->gift->name_km,
            default => $this->gift->name_en,
        };

        return [
            'gift_id' => $this->gift->id,
            'stock_quantity' => $this->gift->stock,
            'message' => __('messages.low_gift_stock', ['name' => $name, 'stock' => $this->gift->stock]),
        ];
    }
}
