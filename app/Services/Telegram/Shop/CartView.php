<?php

namespace App\Services\Telegram\Shop;

use App\Models\Customer;
use App\Services\Cart\CartService;
use App\Support\Money;

/** The customer's cart (the same one as on the website) as one chat message with +, − and remove buttons. */
class CartView
{
    public function __construct(private readonly CartService $carts) {}

    /** Sends the cart, or rewrites the message $editMessageId (after a button on it was tapped). */
    public function show(ShopChat $chat, Customer $customer, ?int $editMessageId = null): void
    {
        $summary = $this->carts->summary($customer);
        if ($summary['lines']->isEmpty()) {
            $this->put($chat, $editMessageId, $chat->t('cart_empty'), ['inline_keyboard' => [[
                ['text' => $chat->t('menu.best_sellers'), 'callback_data' => 'menu:best_sellers'],
            ]]]);

            return;
        }

        $text = [trans_choice('telegram_shop.cart_title', $summary['item_count'], ['count' => $summary['item_count']], $chat->locale()), ''];
        $rows = [];
        foreach ($summary['lines']->values() as $n => $line) {
            $item = $line['item'];
            $variant = $item->variant;
            $format = $variant->format->isDigital() ? $variant->format->value : $chat->t('formats.'.$variant->format->value);
            $text[] = ($n + 1).'. '.($variant->book?->title ?? '—')." ({$format}) × {$item->quantity} — $".Money::format($line['line_total_cents']);
            if ($variant->format->isDigital()) {
                $text[] = '   '.$chat->t('digital_line');
            }
            foreach ($line['issues'] as $issue) {
                $text[] = '   ⚠️ '.$issue['message'];
            }
            $label = (string) ($n + 1);
            $rows[] = [
                ['text' => '➖ '.$label, 'callback_data' => 'dec:'.$item->id],
                ['text' => '➕ '.$label, 'callback_data' => 'inc:'.$item->id],
                ['text' => '✖️ '.$label, 'callback_data' => 'rm:'.$item->id],
            ];
        }
        $text[] = '';
        $text[] = $chat->t('subtotal', ['amount' => Money::format($summary['subtotal_cents'])]);
        $rows[] = [['text' => $chat->t('checkout'), 'callback_data' => 'checkout']];

        $this->put($chat, $editMessageId, implode("\n", $text), ['inline_keyboard' => $rows]);
    }

    private function put(ShopChat $chat, ?int $editMessageId, string $text, array $markup): void
    {
        $editMessageId !== null ? $chat->edit($editMessageId, $text, $markup) : $chat->send($text, $markup);
    }
}
