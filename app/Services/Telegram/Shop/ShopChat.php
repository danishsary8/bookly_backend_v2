<?php

namespace App\Services\Telegram\Shop;

use App\Exceptions\TelegramBotProblem;
use App\Models\Customer;
use App\Services\Telegram\TelegramBot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One shopper's private chat with the Bookly bot: who they are, their language, what the shop remembers about the
 * conversation (24 hours), and sending replies. A reply that Telegram refuses is logged and dropped, so one bad
 * call never fails the webhook (Telegram would retry the whole update).
 */
class ShopChat
{
    public const STATE_HOURS = 24;

    private ?Customer $customer = null;

    private bool $customerLoaded = false;

    private function __construct(public readonly int $id, private readonly ?string $languageCode, private readonly TelegramBot $bot) {}

    public static function for(int $chatId, ?string $languageCode = null): self
    {
        return new self($chatId, $languageCode, app(TelegramBot::class));
    }

    /** The active customer who connected this chat in the shop (shared their verified number), if any. */
    public function customer(): ?Customer
    {
        if (! $this->customerLoaded) {
            $this->customer = Customer::where('telegram_shop_chat_id', $this->id)->where('is_active', true)->first();
            $this->customerLoaded = true;
        }

        return $this->customer;
    }

    public function forgetCustomer(): void
    {
        $this->customerLoaded = false;
    }

    /** The customer's saved language, else Telegram's app language, else English. */
    public function locale(): string
    {
        if (($customer = $this->customer()) !== null && in_array($customer->locale, ['en', 'km'], true)) {
            return $customer->locale;
        }

        return str_starts_with((string) $this->languageCode, 'km') ? 'km' : 'en';
    }

    /** A shop sentence in this chat's language. */
    public function t(string $key, array $replace = []): string
    {
        return (string) __('telegram_shop.'.$key, $replace, $this->locale());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return (Cache::get($this->stateKey()) ?? [])[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $state = Cache::get($this->stateKey()) ?? [];
        $state[$key] = $value;
        Cache::put($this->stateKey(), $state, now()->addHours(self::STATE_HOURS));
    }

    /** @return ?array Telegram's result (the sent message) or null when the call failed */
    public function send(string $text, ?array $markup = null): ?array
    {
        return $this->call('sendMessage', ['chat_id' => $this->id, 'text' => $text, 'reply_markup' => $markup]);
    }

    /** A photo from a public URL; if Telegram cannot fetch it, the caption goes as a plain message instead. */
    public function photo(string $url, string $caption, ?array $markup = null): ?array
    {
        try {
            return $this->bot->call('sendPhoto', array_filter(['chat_id' => $this->id, 'photo' => $url, 'caption' => $caption, 'reply_markup' => $markup]));
        } catch (TelegramBotProblem $e) {
            Log::info('Telegram shop: photo refused, sending text instead', ['reason' => $e->getMessage()]);

            return $this->send($caption, $markup);
        }
    }

    /** A photo uploaded from bytes (the KHQR code). */
    public function upload(string $pngBytes, string $caption, ?array $markup = null): ?array
    {
        try {
            return $this->bot->upload('sendPhoto', array_filter(['chat_id' => $this->id, 'caption' => $caption, 'reply_markup' => $markup]), 'photo', $pngBytes, 'khqr.png');
        } catch (TelegramBotProblem $e) {
            Log::warning('Telegram shop: upload failed', ['reason' => $e->getMessage()]);

            return null;
        }
    }

    public function edit(int $messageId, string $text, ?array $markup = null): ?array
    {
        return $this->call('editMessageText', ['chat_id' => $this->id, 'message_id' => $messageId, 'text' => $text, 'reply_markup' => $markup]);
    }

    /** Stops the spinner on a tapped button, optionally with a short toast. */
    public function answer(string $callbackId, ?string $toast = null): void
    {
        $this->call('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $toast]);
    }

    private function call(string $method, array $params): ?array
    {
        try {
            $result = $this->bot->call($method, array_filter($params, fn ($v) => $v !== null));

            return is_array($result) ? $result : null;
        } catch (TelegramBotProblem $e) {
            Log::warning('Telegram shop: '.$method.' failed', ['reason' => $e->getMessage()]);
            // A link button Telegram will not take (SHOP_URL unset or local) must not swallow the whole answer.
            $markup = $params['reply_markup'] ?? null;
            if (is_array($markup) && isset($markup['inline_keyboard']) && ($kept = $this->withoutLinks($markup)) !== $markup) {
                return $this->call($method, [...$params, 'reply_markup' => $kept]);
            }

            return null;
        }
    }

    /** The inline keyboard without its link buttons (null when nothing is left). */
    private function withoutLinks(array $markup): ?array
    {
        $rows = array_values(array_filter(array_map(
            fn (array $row) => array_values(array_filter($row, fn (array $button) => ! isset($button['url']))),
            $markup['inline_keyboard'],
        )));

        return $rows === [] ? null : ['inline_keyboard' => $rows];
    }

    private function stateKey(): string
    {
        return 'telegram-shop:'.$this->id;
    }
}
