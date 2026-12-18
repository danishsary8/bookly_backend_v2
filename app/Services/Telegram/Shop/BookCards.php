<?php

namespace App\Services\Telegram\Shop;

use App\Models\BookVariant;
use App\Support\Money;

/**
 * Book cards for the Telegram shop: physical books only. Each book is offered in its cheapest in-stock paperback or
 * hardcover (else the cheapest one); a book with only ebook/audiobook variants is left out.
 */
class BookCards
{
    public const PHYSICAL = ['paperback', 'hardcover'];

    /**
     * @param  array<int, array>  $books  public book cards (BookResource)
     * @return array<int, array{book: array, variant: BookVariant}>
     */
    public function physical(array $books): array
    {
        $ids = array_values(array_filter(array_map(fn ($b) => (int) ($b['id'] ?? 0), $books)));
        $variants = BookVariant::query()->whereIn('book_id', $ids)->where('is_active', true)->whereIn('format', self::PHYSICAL)
            ->get()->groupBy('book_id');

        $cards = [];
        foreach ($books as $book) {
            $offer = ($variants[$book['id']] ?? collect())
                ->sortBy(fn (BookVariant $v) => [$v->stock_quantity > 0 ? 0 : 1, (float) $v->price_usd])
                ->first();
            if ($offer !== null) {
                $cards[] = ['book' => $book, 'variant' => $offer];
            }
        }

        return $cards;
    }

    /** @param array<int, array{book: array, variant: BookVariant}> $cards */
    public function send(ShopChat $chat, array $cards): void
    {
        foreach ($cards as ['book' => $book, 'variant' => $variant]) {
            $authors = implode(', ', array_column($book['authors'] ?? [], 'name'));
            $caption = implode("\n", array_filter([
                '📖 '.$book['title'],
                $authors !== '' ? $chat->t('by', ['authors' => $authors]) : null,
                $chat->t('formats.'.$variant->format->value).' · $'.Money::format(Money::toCents((string) $variant->price_usd)).' · '
                    .$chat->t($variant->stock_quantity > 0 ? 'in_stock' : 'out_of_stock'),
            ]));
            $buttons = ['inline_keyboard' => [[
                ['text' => $chat->t('add_to_cart'), 'callback_data' => 'add:'.$variant->id],
                ['text' => $chat->t('more_like_this'), 'callback_data' => 'like:'.$book['id']],
            ]]];
            $cover = $variant->cover_image_url ?? ($book['cover_image_url'] ?? null);
            $cover !== null && str_starts_with((string) $cover, 'https://')
                ? $chat->photo($cover, $caption, $buttons)
                : $chat->send($caption, $buttons);
        }
    }
}
