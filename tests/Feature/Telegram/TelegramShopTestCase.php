<?php

namespace Tests\Feature\Telegram;

use App\Services\Telegram\TelegramBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Shopping in the Bookly bot: helpers to post updates as Telegram does and read what the bot sent back. */
abstract class TelegramShopTestCase extends TestCase
{
    use RefreshDatabase;

    protected const CHAT = 7770001;

    private int $nextUpdate = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram_bot.token' => '123:bot-token', 'services.telegram_bot.username' => 'BooklyBot', 'shop.url' => 'https://bookly.test']);
        Http::preventStrayRequests();
        $this->telegramAnswers();
    }

    /** @var array<string, int> Bot API methods that fail, with the HTTP status */
    private array $failing = [];

    private bool $faked = false;

    /** What the fake Bot API answers; a method can be made to fail with a status code. */
    protected function telegramAnswers(array $failing = []): void
    {
        $this->failing = $failing;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(['api.telegram.org/*' => function (Request $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            if (isset($this->failing[$method])) {
                return Http::response(['ok' => false, 'description' => 'Bad Request: failed'], $this->failing[$method]);
            }
            // Like Telegram: a button link must be a public http(s) address, or the whole message is refused.
            foreach (collect($request->data()['reply_markup']['inline_keyboard'] ?? [])->flatten(1) as $button) {
                $host = parse_url((string) ($button['url'] ?? 'https://ok.test'), PHP_URL_HOST);
                if (! is_string($host) || $host === 'localhost' || $host === '127.0.0.1') {
                    return Http::response(['ok' => false, 'description' => 'Bad Request: inline keyboard button URL is invalid'], 400);
                }
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 900]]);
        }]);
    }

    protected function headers(): array
    {
        return ['X-Telegram-Bot-Api-Secret-Token' => app(TelegramBot::class)->webhookSecret()];
    }

    /** A private text message from the shopper. */
    protected function message(string $text, ?int $updateId = null, array $from = []): TestResponse
    {
        return $this->postJson('/api/v1/telegram/webhook', ['update_id' => $updateId ?? $this->nextUpdate++, 'message' => [
            'message_id' => 11, 'date' => now()->timestamp, 'text' => $text,
            'chat' => ['id' => static::CHAT, 'type' => 'private'],
            'from' => ['id' => static::CHAT, 'is_bot' => false, 'first_name' => 'Dara', ...$from],
        ]], $this->headers());
    }

    /** The shopper taps an inline button carrying $data on the bot message $messageId. */
    protected function tap(string $data, ?int $updateId = null, int $messageId = 900, array $from = []): TestResponse
    {
        return $this->postJson('/api/v1/telegram/webhook', ['update_id' => $updateId ?? $this->nextUpdate++, 'callback_query' => [
            'id' => 'cb'.$this->nextUpdate, 'data' => $data,
            'from' => ['id' => static::CHAT, 'is_bot' => false, 'first_name' => 'Dara', ...$from],
            'message' => ['message_id' => $messageId, 'date' => now()->timestamp, 'chat' => ['id' => static::CHAT, 'type' => 'private'], 'text' => 'x'],
        ]], $this->headers());
    }

    /** @return Collection<int, array> the parameters of every Bot API call of $method, oldest first */
    protected function sent(string $method): Collection
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_ends_with(parse_url($pair[0]->url(), PHP_URL_PATH), '/'.$method))
            ->map(fn ($pair) => $pair[0]->data())
            ->values();
    }

    /** Every inline or reply button label in a reply_markup. */
    protected function buttons(?array $markup): Collection
    {
        return collect($markup['inline_keyboard'] ?? $markup['keyboard'] ?? [])->flatten(1);
    }
}
