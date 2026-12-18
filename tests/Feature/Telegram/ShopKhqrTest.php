<?php

namespace Tests\Feature\Telegram;

use App\Enums\OrderStatus;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Services\Cart\CartService;
use App\Services\Payments\KhqrPaymentService;
use App\Services\Telegram\Shop\KhqrImage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/** Paying by KHQR in the Telegram shop: the QR comes as a photo, "I've paid" checks the payment. */
class ShopKhqrTest extends TelegramShopTestCase
{
    private Customer $customer;

    private CustomerAddress $home;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        ExchangeRate::factory()->create();
        config(['payments.khqr.enabled' => true, 'payments.khqr.mode' => 'test']);
        $this->customer = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en']);
        $this->home = CustomerAddress::factory()->for($this->customer)->create(['city' => 'Phnom Penh']);
        $variant = BookVariant::factory()->for(Book::factory()->create(['status' => 'live', 'title' => 'Dune']))
            ->create(['is_active' => true, 'format' => 'paperback', 'price_usd' => 12.5, 'stock_quantity' => 5]);
        app(CartService::class)->add($this->customer, $variant->id, 1);
    }

    /** @return array<string, string> the multipart fields of the last sendPhoto upload */
    private function lastUpload(): array
    {
        $upload = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto') && $r->isMultipart())->last();
        $this->assertNotNull($upload, 'no photo was uploaded');

        return collect($upload->data())->mapWithKeys(fn ($part) => [$part['name'] => (string) $part['contents']])->all();
    }

    /** Taps the address, then returns the Pay button the totals message offers for $method. */
    private function payButton(string $method): string
    {
        $this->tap('addr:'.$this->home->id);
        $data = $this->buttons($this->sent('sendMessage')->last()['reply_markup'])->pluck('callback_data')
            ->first(fn ($d) => is_string($d) && str_starts_with($d, 'pay:'.$method.':'));
        $this->assertNotNull($data, 'no '.$method.' button');

        return $data;
    }

    public function test_khqr_order_sends_a_qr_photo(): void
    {
        $this->tap($this->payButton('khqr'), messageId: 600)->assertNoContent();

        $order = Order::sole();
        $this->assertSame('khqr', $order->payment_method->value);
        $this->assertSame('telegram', $order->source);
        $this->assertSame(OrderStatus::Pending, $order->status);

        $upload = $this->lastUpload();
        $this->assertSame((string) self::CHAT, $upload['chat_id']);
        $this->assertStringStartsWith("\x89PNG", $upload['photo']);
        $this->assertStringContainsString($order->order_number, $upload['caption']);
        $this->assertStringContainsString('$'.$order->payments()->sole()->amount, $upload['caption']);
        $markup = json_decode($upload['reply_markup'], true);
        $this->assertContains('paid:'.$order->id, $this->buttons($markup)->pluck('callback_data')->all());
    }

    public function test_ive_paid_confirms_a_paid_order(): void
    {
        $this->tap($this->payButton('khqr'), messageId: 600)->assertNoContent();
        $order = Order::sole();
        app(KhqrPaymentService::class)->simulate($order);

        $this->tap('paid:'.$order->id)->assertNoContent();

        $this->assertSame(__('telegram_shop.khqr_paid', ['number' => $order->order_number]), $this->sent('sendMessage')->last()['text']);
    }

    public function test_ive_paid_before_paying_says_not_yet(): void
    {
        $this->tap($this->payButton('khqr'), messageId: 600)->assertNoContent();
        $order = Order::sole();

        $this->tap('paid:'.$order->id)->assertNoContent();

        $toast = $this->sent('answerCallbackQuery')->last();
        $this->assertStringStartsWith(__('telegram_shop.khqr_not_yet', ['minutes' => '']), $toast['text']);
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_time_running_out_says_the_order_was_cancelled(): void
    {
        $this->tap($this->payButton('khqr'), messageId: 600)->assertNoContent();
        $order = Order::sole();
        $this->travel((int) config('payments.khqr.pay_minutes') + 1)->minutes();

        $this->tap('paid:'.$order->id)->assertNoContent();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(__('telegram_shop.khqr_expired', ['number' => $order->order_number]), $this->sent('sendMessage')->last()['text']);
    }

    public function test_ive_paid_for_someone_elses_order_is_refused(): void
    {
        $theirs = Order::factory()->create(['payment_method' => 'khqr', 'status' => OrderStatus::Pending]);

        $this->tap('paid:'.$theirs->id)->assertNoContent();

        $this->assertSame(__('telegram_shop.order_not_found'), $this->sent('answerCallbackQuery')->last()['text']);
        $this->assertCount(0, $this->sent('sendMessage'));
    }

    public function test_my_orders_can_send_the_qr_again(): void
    {
        $this->tap($this->payButton('khqr'), messageId: 600)->assertNoContent();
        $order = Order::sole();
        $firstQr = $this->lastUpload()['photo'];

        $this->tap('qr:'.$order->id)->assertNoContent();

        $this->assertSame(2, collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/sendPhoto'))->count());
        $this->assertSame($firstQr, $this->lastUpload()['photo'], 'the same waiting QR, not a new one');
    }

    public function test_png_renderer_makes_a_valid_image(): void
    {
        $png = KhqrImage::png('00020101021229180014khqr@example5204599953038405802KH5906Bookly6010Phnom Penh6304ABCD');

        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);
        $this->assertGreaterThanOrEqual(600, imagesx($image));
    }
}
