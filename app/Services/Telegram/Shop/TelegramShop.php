<?php

namespace App\Services\Telegram\Shop;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\BookVariant;
use App\Models\Customer;
use App\Services\Assistant\RulesEngine;
use App\Services\Cart\CartService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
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

    public function __construct(private readonly RulesEngine $helper, private readonly BookCards $cards, private readonly ConnectAccount $connect,
        private readonly CartService $carts, private readonly CartView $cartView, private readonly Checkout $checkout,
        private readonly AddAddress $newAddress) {}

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
            $toast = $this->onTap($chat, (string) ($callback['data'] ?? ''), (int) ($callback['message']['message_id'] ?? 0), (array) ($callback['from'] ?? []));
            $chat->answer((string) $callback['id'], $toast);
        });
    }

    private function onText(ShopChat $chat, string $text): void
    {
        if ($text === '' || preg_match('#^/(?:start|menu|help)(?:@\w+)?$#', $text) === 1) {
            $this->menu($chat, $chat->t('welcome'));

            return;
        }
        if (preg_match('#^/connect(?:@\w+)?$#', $text) === 1) {
            $this->connect->ask($chat); // connect (or switch to) another Bookly account

            return;
        }
        // Slash commands (Telegram lists them in its menu) work like the menu buttons.
        $button = match (preg_replace('#@\w+$#', '', $text)) {
            '/cart' => 'cart',
            '/orders' => 'orders',
            default => $this->menuButton($chat, $text),
        };
        if ($this->newAddress->waiting($chat)) {
            if ($button === null && ! str_starts_with($text, '/') && ($customer = $chat->customer()) !== null) {
                $this->inLocale($chat, function () use ($chat, $customer, $text) {
                    if (($address = $this->newAddress->typed($chat, $customer, $text)) !== null) {
                        $this->checkout->address($chat, $customer, $address->id);
                    }
                });

                return;
            }
            $this->newAddress->cancel($chat); // a menu button or command: the shopper moved on
        }
        match ($button) {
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
    private function onTap(ShopChat $chat, string $data, int $messageId, array $from = []): ?string
    {
        [$verb, $arg] = array_pad(explode(':', $data, 2), 2, '');
        $id = ctype_digit($arg) ? (int) $arg : null;

        match (true) {
            $verb === 'ask' && $id !== null && isset($chat->get('suggestions', [])[$id]) => $this->browse($chat, $chat->get('suggestions')[$id]),
            // "books like this" with the tapped book as the helper's last book: same related books as the website.
            $verb === 'like' && $id !== null => $this->browse($chat, 'books like this', ['book_id' => $id]),
            default => null,
        };
        if ($verb === 'menu' && in_array($arg, ['best_sellers', 'new_arrivals'], true)) {
            $this->browse($chat, __('assistant.chips.'.$arg, [], $chat->locale()));
        }
        if ($verb === 'cart') {
            $this->cart($chat);
        }
        if ($verb === 'signup') {
            $this->connect->signUp($chat, $from, $this);

            return null;
        }
        if ($verb === 'newaddr' && ($customer = $this->requireCustomer($chat)) !== null) {
            $this->newAddress->ask($chat, $customer);

            return null;
        }
        if ($verb === 'prov' && $this->requireCustomer($chat) !== null) {
            $this->newAddress->province($chat, $arg);

            return null;
        }
        if (in_array($verb, ['checkout', 'rmdigital', 'pay'], true) || ($verb === 'addr' && $id !== null)) {
            $this->checkoutStep($chat, $verb, $arg, $id, $messageId);

            return null;
        }
        if ($id === null) {
            return null;
        }

        return match ($verb) {
            'add' => $this->add($chat, $id),
            'inc', 'dec', 'rm' => $this->changeLine($chat, $verb, $id, $messageId),
            'qr' => ($customer = $this->requireCustomer($chat)) === null ? null : $this->inLocale($chat, fn () => $this->checkout->qrAgain($chat, $customer, $id)),
            'paid' => ($customer = $this->requireCustomer($chat)) === null ? null : $this->inLocale($chat, fn () => $this->checkout->paid($chat, $customer, $id)),
            default => null,
        };
    }

    /** @return ?string the toast */
    private function add(ShopChat $chat, int $variantId): ?string
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return null;
        }
        $variant = BookVariant::with('book')->find($variantId);
        if ($variant === null || ! in_array($variant->format->value, BookCards::PHYSICAL, true)) {
            return $chat->t('physical_only');
        }
        $problem = $this->inLocale($chat, function () use ($customer, $variantId) {
            try {
                $this->carts->add($customer, $variantId, 1);
            } catch (ValidationException $e) {
                return collect($e->errors())->flatten()->first();
            }

            return null;
        });
        if ($problem !== null) {
            return $problem;
        }
        $chat->send($chat->t('added', ['title' => $variant->book?->title ?? '']), ['inline_keyboard' => [[
            ['text' => $chat->t('menu.cart'), 'callback_data' => 'cart'],
            ['text' => $chat->t('checkout'), 'callback_data' => 'checkout'],
        ]]]);

        return $chat->t('added_toast');
    }

    /** +, − or remove on the cart message; the message is redrawn in place. @return ?string the toast */
    private function changeLine(ShopChat $chat, string $verb, int $itemId, int $messageId): ?string
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return null;
        }
        $problem = $this->inLocale($chat, function () use ($customer, $verb, $itemId) {
            try {
                // Only lines of this customer's own cart are found.
                $item = $this->carts->cartFor($customer)->items()->findOrFail($itemId);
                match (true) {
                    $verb === 'inc' => $this->carts->setQuantity($customer, $itemId, $item->quantity + 1),
                    $verb === 'dec' && $item->quantity > 1 => $this->carts->setQuantity($customer, $itemId, $item->quantity - 1),
                    default => $this->carts->remove($customer, $itemId),
                };
            } catch (ModelNotFoundException) {
                return '';
            } catch (ValidationException $e) {
                return collect($e->errors())->flatten()->first();
            }

            return null;
        });
        if ($problem === '') {
            // The line is gone (changed on the website, or an old message): show the cart as it is now.
            $this->inLocale($chat, fn () => $this->cartView->show($chat, $customer));

            return $chat->t('cart_changed');
        }
        $this->inLocale($chat, fn () => $this->cartView->show($chat, $customer, $messageId ?: null));

        return $problem;
    }

    /** checkout → addr:<address> → pay:<cod|khqr>:<address>, and rmdigital from the "ebook in cart" message. */
    private function checkoutStep(ShopChat $chat, string $verb, string $arg, ?int $id, int $messageId): void
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return;
        }
        $this->inLocale($chat, function () use ($chat, $customer, $verb, $arg, $id, $messageId) {
            match ($verb) {
                'checkout' => $this->checkout->start($chat, $customer),
                'rmdigital' => $this->checkout->removeDigital($chat, $customer),
                'addr' => $this->checkout->address($chat, $customer, (int) $id),
                'pay' => $this->pay($chat, $customer, $arg, $messageId),
            };
        });
    }

    private function pay(ShopChat $chat, Customer $customer, string $arg, int $messageId): void
    {
        [$method, $address, $cents] = array_pad(explode(':', $arg, 3), 3, '');
        $method = PaymentMethod::tryFrom($method);
        $allowed = $method === PaymentMethod::Cod || ($method === PaymentMethod::Khqr && config('payments.khqr.enabled'));
        if (! $allowed || ! ctype_digit($address) || $messageId <= 0) {
            return;
        }
        $this->checkout->pay($chat, $customer, $method, (int) $address, $messageId, ctype_digit($cents) ? (int) $cents : null);
    }

    private function cart(ShopChat $chat): void
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return;
        }
        $this->inLocale($chat, fn () => $this->cartView->show($chat, $customer));
    }

    /** Runs $work with the app in this chat's language (shop services word their messages with __()). */
    private function inLocale(ShopChat $chat, callable $work): mixed
    {
        $previous = App::getLocale();
        App::setLocale($chat->locale());
        try {
            return $work();
        } finally {
            App::setLocale($previous);
        }
    }

    /** "My orders": the latest five, each linking to its page on the website. */
    private function orders(ShopChat $chat): void
    {
        if (($customer = $this->requireCustomer($chat)) === null) {
            return;
        }
        $orders = $customer->orders()->latest('placed_at')->latest('id')->limit(5)->get();
        if ($orders->isEmpty()) {
            $chat->send($chat->t('no_orders'));

            return;
        }
        $lines = [$chat->t('orders_title'), ''];
        $rows = [];
        foreach ($orders as $order) {
            $lines[] = $chat->t('order_line', [
                'number' => $order->order_number,
                'date' => $order->placed_at?->setTimezone(config('shop.timezone', 'Asia/Phnom_Penh'))->format('j M Y') ?? '',
                'status' => __('assistant.statuses.'.$order->status->value, [], $chat->locale()),
                'total' => $order->total_amount,
            ]);
            $row = [['text' => '#'.$order->order_number, 'url' => rtrim((string) config('shop.url'), '/').'/account/orders/'.$order->id]];
            if ($order->payment_method === PaymentMethod::Khqr && $order->status === OrderStatus::Pending) {
                $row[] = ['text' => $chat->t('pay_khqr'), 'callback_data' => 'qr:'.$order->id];
            }
            $rows[] = $row;
        }
        $chat->send(implode("\n", $lines), ['inline_keyboard' => $rows]);
    }

    /**
     * Asks the shop helper (same answers as the website's helper) and shows its answer: the text, a website button
     * for its page, one card per physical book, then its follow-up suggestions as buttons.
     */
    private function browse(ShopChat $chat, string $question, ?array $context = null): void
    {
        $answer = $this->inLocale($chat, fn () => $this->helper->answer($question, $chat->customer(), $context ?? (array) $chat->get('context', [])));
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

        // The bot sells printed books only, so no "Ebooks only" style follow-ups.
        $suggestions = array_values(array_slice(array_filter($answer['suggestions'] ?? [], fn (string $s) => ! $this->isDigital($s)), 0, 4));
        $chat->put('suggestions', $suggestions);
        if ($suggestions !== []) {
            $buttons = array_map(fn (string $s, int $i) => ['text' => $s, 'callback_data' => 'ask:'.$i], $suggestions, array_keys($suggestions));
            $chat->send($chat->t('more_options'), ['inline_keyboard' => array_chunk($buttons, 2)]);
        }
    }

    private function isDigital(string $text): bool
    {
        return preg_match(self::DIGITAL_WORDS, $text) === 1
            || in_array($text, [__('assistant.chips.ebooks_only', [], 'en'), __('assistant.chips.ebooks_only', [], 'km')], true);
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
