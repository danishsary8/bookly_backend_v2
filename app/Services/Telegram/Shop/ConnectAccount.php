<?php

namespace App\Services\Telegram\Shop;

use App\Models\Customer;
use App\Notifications\AccountSecurityNotice;
use App\Support\PhoneNumber;
use App\Support\SafeNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            $register = ['text' => $chat->t('create_account'), 'url' => rtrim((string) config('shop.url'), '/').'/register'];
            // A number held by an unfinished (or closed) sign-up stays the website's to sort out.
            if (Customer::withTrashed()->where('phone_e164', $phone)->exists()) {
                $chat->send($chat->t('no_account', ['phone' => PhoneNumber::display($phone)]), ['inline_keyboard' => [[$register]]]);

                return;
            }
            $chat->put('signup_phone', $phone);
            $chat->send($chat->t('no_account_signup', ['phone' => PhoneNumber::display($phone)]), ['inline_keyboard' => [
                [['text' => $chat->t('signup_button'), 'callback_data' => 'signup']],
                [[...$register, 'text' => $chat->t('signup_on_website')]],
            ]]);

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

    /**
     * "Create my Bookly account" after a shared number no account has: a phone-only account (like signing up with
     * Telegram on the website), its number already proven by Telegram, connected to this chat.
     *
     * @param  array  $from  the Telegram user who tapped (their name becomes the account name)
     */
    public function signUp(ShopChat $chat, array $from, TelegramShop $shop): void
    {
        $phone = $chat->get('signup_phone');
        if (! is_string($phone)) {
            // Already done (a second tap) or the number was never shared here.
            ($customer = $chat->customer()) !== null ? $shop->menu($chat, $chat->t('connected', ['name' => $customer->name])) : $this->ask($chat);

            return;
        }
        $name = Str::limit(trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')), 150, '') ?: 'Bookly reader';
        try {
            $customer = DB::transaction(function () use ($phone, $name, $chat) {
                if (Customer::withTrashed()->where('phone_e164', $phone)->lockForUpdate()->exists()) {
                    return null;
                }
                Customer::where('telegram_shop_chat_id', $chat->id)->update(['telegram_shop_chat_id' => null]);
                $customer = Customer::create(['name' => $name, 'email' => null, 'locale' => $chat->locale(),
                    'telegram_chat_id' => $chat->id, 'telegram_shop_chat_id' => $chat->id]);
                $customer->markPhoneVerified($phone);

                return $customer;
            });
        } catch (UniqueConstraintViolationException) {
            $customer = null; // the same tap twice at once: the other one made it
        }
        $chat->put('signup_phone', null);
        $chat->forgetCustomer();
        if ($customer === null) {
            // A second tap: the account is already there (and connected when it was this chat that made it).
            $existing = $chat->customer();
            $existing !== null
                ? $shop->menu($chat, $chat->t('connected', ['name' => $existing->name]))
                : $chat->send($chat->t('no_account', ['phone' => PhoneNumber::display($phone)]));

            return;
        }
        $shop->menu($chat, $chat->t('signed_up', ['name' => $customer->name]));
    }
}
