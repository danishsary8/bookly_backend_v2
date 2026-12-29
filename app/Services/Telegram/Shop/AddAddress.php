<?php

namespace App\Services\Telegram\Shop;

use App\Http\Controllers\Api\V1\Customer\AddressController;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Services\Orders\DeliveryArea;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * A new delivery address from the bot, so checkout never needs the website: the shopper picks the province (which
 * sets the delivery fee), then types the street address in one message. Recipient and phone come from the account.
 */
class AddAddress
{
    /** Shortest street address worth saving. */
    private const MIN_LENGTH = 8;

    public function ask(ShopChat $chat, Customer $customer): void
    {
        if ($customer->addresses()->count() >= AddressController::MAX_ADDRESSES) {
            $chat->send($chat->t('address_limit'));

            return;
        }
        $name = match ($chat->locale()) {
            'km' => 'name_km',
            'zh-CN' => 'name_zh',
            default => 'name_en',
        };
        $buttons = array_map(fn (array $p) => ['text' => $p[$name], 'callback_data' => 'prov:'.$p['code']], DeliveryArea::PROVINCES_LIST);
        $chat->send($chat->t('choose_province'), ['inline_keyboard' => array_chunk($buttons, 3)]);
    }

    public function province(ShopChat $chat, string $code): void
    {
        $province = $this->find($code);
        if ($province === null) {
            return;
        }
        $chat->put('new_address', $code);
        $name = match ($chat->locale()) {
            'km' => 'name_km',
            'zh-CN' => 'name_zh',
            default => 'name_en',
        };
        $chat->send($chat->t('address_prompt', ['province' => $province[$name]]));
    }

    /** True while the chat is typing a new address (after picking its province). */
    public function waiting(ShopChat $chat): bool
    {
        return is_string($chat->get('new_address'));
    }

    public function cancel(ShopChat $chat): void
    {
        $chat->put('new_address', null);
    }

    /** The typed street address: saved, or asked again. @return ?CustomerAddress the new address */
    public function typed(ShopChat $chat, Customer $customer, string $text): ?CustomerAddress
    {
        $province = $this->find((string) $chat->get('new_address'));
        $line = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($province === null) {
            $this->cancel($chat);

            return null;
        }
        if (mb_strlen($line) < self::MIN_LENGTH || preg_match('/[<>]/', $line) === 1) {
            $chat->send($chat->t('address_too_short'));

            return null;
        }
        $address = DB::transaction(function () use ($customer, $province, $line) {
            // Same rules as the website: at most MAX_ADDRESSES, and the first one is the default.
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            $count = $customer->addresses()->count();
            if ($count >= AddressController::MAX_ADDRESSES) {
                return null;
            }

            return $customer->addresses()->create([
                'recipient_name' => mb_substr($customer->name, 0, 150),
                'phone' => mb_substr((string) ($customer->phone ?: PhoneNumber::display((string) $customer->phone_e164)), 0, 30),
                'address_line1' => mb_substr($line, 0, 255),
                'city' => $province['name_en'],
                'country' => 'Cambodia',
                'is_default' => $count === 0,
            ]);
        });
        $this->cancel($chat);
        if ($address === null) {
            $chat->send($chat->t('address_limit'));
        }

        return $address;
    }

    private function find(string $code): ?array
    {
        return collect(DeliveryArea::PROVINCES_LIST)->firstWhere('code', $code);
    }
}
