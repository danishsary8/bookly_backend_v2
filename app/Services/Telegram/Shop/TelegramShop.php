<?php

namespace App\Services\Telegram\Shop;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Shopping in the Bookly bot (design docs/superpowers/specs/2026-12-18-telegram-shopping-design.md). The webhook
 * hands over every private message its own flows (sign-in links, phone confirmation, support) do not use, and every
 * button tap. Replies are Bot API calls made here; each Telegram update is handled once.
 */
class TelegramShop
{
    /** Menu buttons, in keyboard order (labels in lang/{en,km}/telegram_shop.php). */
    public const MENU = ['search', 'best_sellers', 'new_arrivals', 'cart', 'orders', 'ask'];

    public function handleMessage(array $message, int $updateId): void
    {
        if (! $this->firstTime($updateId)) {
            return;
        }
        $chat = ShopChat::for((int) $message['chat']['id'], $message['from']['language_code'] ?? null);
        $this->safely($chat, fn () => $this->onText($chat, trim((string) ($message['text'] ?? ''))));
    }

    public function handleCallback(array $callback, int $updateId): void
    {
        if (! $this->firstTime($updateId)) {
            return;
        }
        $chat = ShopChat::for((int) $callback['message']['chat']['id'], $callback['from']['language_code'] ?? null);
        $this->safely($chat, function () use ($chat, $callback) {
            $toast = $this->onTap($chat, (string) ($callback['data'] ?? ''), (int) ($callback['message']['message_id'] ?? 0));
            $chat->answer((string) $callback['id'], $toast);
        });
    }

    private function onText(ShopChat $chat, string $text): void
    {
        if ($text === '' || preg_match('#^/(?:start|menu|help)(?:@\w+)?$#', $text) === 1) {
            $this->menu($chat, $chat->t('welcome'));

            return;
        }
        match ($this->menuButton($chat, $text)) {
            'search' => $chat->send($chat->t('search_prompt')),
            'ask' => $chat->send($chat->t('ask_prompt')),
            default => $this->menu($chat, $chat->t('use_menu')),
        };
    }

    /** @return ?string a toast for the tapped button */
    private function onTap(ShopChat $chat, string $data, int $messageId): ?string
    {
        return null;
    }

    public function menu(ShopChat $chat, string $text): void
    {
        $labels = array_map(fn (string $key) => ['text' => $chat->t('menu.'.$key)], self::MENU);
        $chat->send($text, ['keyboard' => array_chunk($labels, 2), 'resize_keyboard' => true, 'is_persistent' => true]);
    }

    /** Which menu button this text is, in either language (the keyboard may predate a language change). */
    private function menuButton(ShopChat $chat, string $text): ?string
    {
        foreach (self::MENU as $key) {
            foreach (['en', 'km'] as $locale) {
                if ($text === __('telegram_shop.menu.'.$key, [], $locale)) {
                    return $key;
                }
            }
        }

        return null;
    }

    private function firstTime(int $updateId): bool
    {
        return $updateId < 0 || Cache::add('telegram-update:'.$updateId, true, now()->addDay());
    }

    /** A bug must not make Telegram retry the update forever: report it and say sorry in the chat. */
    private function safely(ShopChat $chat, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
            $chat->send($chat->t('error'));
        }
    }
}
