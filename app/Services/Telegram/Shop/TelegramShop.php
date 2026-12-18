<?php

namespace App\Services\Telegram\Shop;

use App\Models\Customer;
use App\Services\Assistant\RulesEngine;
use Illuminate\Support\Facades\App;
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

    /** Questions about ebooks or audiobooks: those are sold on the website only. */
    private const DIGITAL_WORDS = '/\b(?:e-?books?|audio ?books?|kindle|pdf)\b|សៀវភៅអេឡិចត្រូនិក|សៀវភៅជាសំឡេង/iu';

    public function __construct(private readonly RulesEngine $helper, private readonly BookCards $cards, private readonly ConnectAccount $connect) {}

    /** True when this chat asked to connect an account, so a contact it shares is meant for the shop. */
    public function wantsContact(int $chatId): bool
    {
        return $this->connect->waiting(ShopChat::for($chatId));
    }

    /** "Share my phone number" after the shop asked for it. */
    public function handleContact(array $message, int $updateId): void
    {
        if (! $this->firstTime($updateId)) {
            return;
        }
        $chat = ShopChat::for((int) $message['chat']['id'], $message['from']['language_code'] ?? null);
        $this->safely($chat, fn () => $this->connect->shared($chat, (int) $message['from']['id'], (array) $message['contact'], $this));
    }

    /** The linked active customer, or null after asking the chat to connect one. */
    public function requireCustomer(ShopChat $chat): ?Customer
    {
        if (($customer = $chat->customer()) !== null) {
            return $customer;
        }
        $this->connect->ask($chat);

        return null;
    }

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
            'cart' => $this->cart($chat),
            'orders' => $this->orders($chat),
            'best_sellers' => $this->browse($chat, __('assistant.chips.best_sellers', [], $chat->locale())),
            'new_arrivals' => $this->browse($chat, __('assistant.chips.new_arrivals', [], $chat->locale())),
            default => $this->browse($chat, $text),
        };
    }

    /** @return ?string a toast for the tapped button */
    private function onTap(ShopChat $chat, string $data, int $messageId): ?string
    {
        [$verb, $arg] = array_pad(explode(':', $data, 2), 2, '');
        $id = ctype_digit($arg) ? (int) $arg : null;

        match (true) {
            $verb === 'ask' && $id !== null && isset($chat->get('suggestions', [])[$id]) => $this->browse($chat, $chat->get('suggestions')[$id]),
            // "books like this" with the tapped book as the helper's last book: same related books as the website.
            $verb === 'like' && $id !== null => $this->browse($chat, 'books like this', ['book_id' => $id]),
            default => null,
        };
        if ($verb === 'add' && $id !== null) {
            return $this->add($chat, $id);
        }

        return null;
    }

    /** @return ?string the toast */
    private function add(ShopChat $chat, int $variantId): ?string
    {
        if ($this->requireCustomer($chat) === null) {
            return null;
        }

        return null;
    }

    private function cart(ShopChat $chat): void
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return;
        }
    }

    private function orders(ShopChat $chat): void
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return;
        }
    }

    /**
     * Asks the shop helper (same answers as the website's helper) and shows its answer: the text, a website button
     * for its page, one card per physical book, then its follow-up suggestions as buttons.
     */
    private function browse(ShopChat $chat, string $question, ?array $context = null): void
    {
        $locale = $chat->locale();
        $previous = App::getLocale();
        App::setLocale($locale);
        try {
            $answer = $this->helper->answer($question, $chat->customer(), $context ?? (array) $chat->get('context', []));
        } finally {
            App::setLocale($previous);
        }
        $chat->put('context', $answer['context'] ?? []);

        if (($answer['intent'] ?? null) === 'ebook' || preg_match(self::DIGITAL_WORDS, $question) === 1) {
            $chat->send($chat->t('ebooks_on_website'), $this->urlButton($chat->t('open_website'), '/books?has_ebook=1'));

            return;
        }

        $cards = $this->cards->physical($answer['books'] ?? []);
        $link = $answer['link'] ?? null;
        $markup = match (true) {
            (bool) ($answer['handoff'] ?? false) => $this->urlButton($chat->t('talk_to_team'), '/contact'),
            is_string($link) && $link !== '' && $cards === [] => $this->urlButton($chat->t('open_website'), $link),
            default => null,
        };
        $text = (string) $answer['text'];
        if ($cards === [] && ($answer['books'] ?? []) !== []) {
            $text .= "\n\n".$chat->t('only_digital_found');
        }
        $chat->send($text, $markup);
        $this->cards->send($chat, $cards);

        $suggestions = array_values(array_slice($answer['suggestions'] ?? [], 0, 4));
        $chat->put('suggestions', $suggestions);
        if ($suggestions !== []) {
            $buttons = array_map(fn (string $s, int $i) => ['text' => $s, 'callback_data' => 'ask:'.$i], $suggestions, array_keys($suggestions));
            $chat->send($chat->t('more_options'), ['inline_keyboard' => array_chunk($buttons, 2)]);
        }
    }

    /** One inline button opening a page of the Bookly website. */
    private function urlButton(string $label, string $path): array
    {
        return ['inline_keyboard' => [[['text' => $label, 'url' => rtrim((string) config('shop.url'), '/').$path]]]];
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
