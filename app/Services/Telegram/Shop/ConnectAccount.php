<?php

namespace App\Services\Telegram\Shop;

use App\Models\Customer;
use App\Notifications\AccountSecurityNotice;
use App\Support\PhoneNumber;
use App\Support\SafeNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Connects a chat to a Bookly account so it can use the cart, checkout and orders. The shopper taps "Share my phone
 * number": Telegram proved that number when the Telegram account was made, and `contact.user_id == from.id` shows
 * it is their own. Only an active account whose phone is verified matches (the same trust as "Continue with
 * Telegram" on the website), and the owner is told by email.
 */
class ConnectAccount
{
    public function ask(ShopChat $chat): void
    {
        $chat->put('connect', true);
        $chat->send($chat->t('connect_prompt'), [
            'keyboard' => [[['text' => $chat->t('share_number'), 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ]);
    }

    /** True when this chat asked to connect (so a shared contact is meant for the shop). */
    public function waiting(ShopChat $chat): bool
    {
        return (bool) $chat->get('connect', false);
    }

    public function shared(ShopChat $chat, int $fromId, array $contact, TelegramShop $shop): void
    {
        if ((int) ($contact['user_id'] ?? 0) !== $fromId) {
            $chat->send($chat->t('own_number_only'));

            return;
        }
        $phone = PhoneNumber::normalize('+'.ltrim((string) ($contact['phone_number'] ?? ''), '+'));
        if ($phone === null) {
            $chat->put('connect', false);
            $shop->menu($chat, $chat->t('not_cambodian'));

            return;
        }
        // Closed accounts are soft-deleted, so never found.
        $customer = Customer::where('phone_e164', $phone)->whereNotNull('phone_verified_at')->first();
        if ($customer === null) {
            $chat->put('connect', false);
            $chat->send($chat->t('no_account', ['phone' => PhoneNumber::display($phone)]), ['inline_keyboard' => [[
                ['text' => $chat->t('create_account'), 'url' => rtrim((string) config('shop.url'), '/').'/register'],
            ]]]);

            return;
        }
        if (! $customer->is_active) {
            $chat->put('connect', false);
            $shop->menu($chat, $chat->t('deactivated'));

            return;
        }

        // One account shops per chat: connecting another one moves the link (the unique index enforces it).
        DB::transaction(function () use ($customer, $chat) {
            Customer::where('telegram_shop_chat_id', $chat->id)->whereKeyNot($customer->id)->update(['telegram_shop_chat_id' => null]);
            $customer->update(['telegram_chat_id' => $chat->id, 'telegram_shop_chat_id' => $chat->id]);
        });
        $chat->put('connect', false);
        $chat->forgetCustomer();
        SafeNotifier::toCustomer($customer, new AccountSecurityNotice(
            'Telegram can now shop with your Bookly account',
            'Your Bookly account was connected to a Telegram chat, which can now use your cart and place orders.',
            'telegram_shop',
            ['phone' => PhoneNumber::display($phone)],
        ));
        $shop->menu($chat, $chat->t('connected', ['name' => $customer->name]));
    }
}
