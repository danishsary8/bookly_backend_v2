<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Services\Offers\LiveOffer;
use App\Services\Offers\OfferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * The shop's promotion pop-up (owner 2026-11-12): the one live promotion (the newest start wins), and two counters
 * the shop calls when the pop-up is shown and when its button is used. Nothing here needs a login.
 */
class PromotionController extends Controller
{
    public function current(OfferService $offers): JsonResponse
    {
        $promotion = $this->livePromotions()->first();
        if ($promotion === null) {
            return response()->json(['data' => null]);
        }
        // Keep the pop-up visible if its linked offer is paused, but omit the offer terms.
        $offer = $promotion->offer_id === null ? null : collect($offers->live())->firstWhere('id', $promotion->offer_id);

        return response()->json(['data' => $this->payload($promotion, $offer)]);
    }

    public function announcements(OfferService $offers): JsonResponse
    {
        $liveOffers = collect($offers->live())->keyBy('id');
        $promotions = $this->livePromotions()
            ->where(fn ($query) => $query->whereNull('offer_id')->orWhereIn('offer_id', $liveOffers->keys()))
            ->limit(20)->get();

        return response()->json(['data' => $promotions->map(function (Promotion $promotion) use ($liveOffers): array {
            $offer = $liveOffers->get($promotion->offer_id);
            $payload = $this->payload($promotion, $offer);
            $payload['ends_at'] = collect([$payload['ends_at'], $offer?->endsAtIso])->filter()->min();

            return $payload;
        })]);
    }

    private function livePromotions(): Builder
    {
        return Promotion::live()
            ->where(fn ($query) => $query->whereNull('coupon_id')
                ->orWhereHas('coupon', fn ($coupon) => $coupon
                    ->whereNull('customer_id')
                    ->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))))
            ->with('coupon:id,code,expires_at')
            ->orderByRaw('starts_at DESC NULLS LAST')->orderByDesc('id');
    }

    private function payload(Promotion $promotion, ?LiveOffer $offer): array
    {
        $coupon = $promotion->coupon;
        $endsAt = collect([$promotion->ends_at, $coupon?->expires_at])->filter()->min();

        return [
            'id' => $promotion->id,
            ...($coupon ? ['coupon_code' => $coupon->code] : []),
            'title_en' => $promotion->title_en,
            'title_km' => $promotion->title_km,
            'title_zh' => $promotion->title_zh,
            'body_en' => $promotion->body_en,
            'body_km' => $promotion->body_km,
            'body_zh' => $promotion->body_zh,
            'image_url' => $promotion->image_url,
            'cta_label_en' => $promotion->cta_label_en,
            'cta_label_km' => $promotion->cta_label_km,
            'cta_label_zh' => $promotion->cta_label_zh,
            'cta_url' => $promotion->cta_url,
            'starts_at' => $promotion->starts_at?->toIso8601ZuluString(),
            'ends_at' => $endsAt?->toIso8601ZuluString(),
            'offer' => $offer === null ? null : [
                'id' => $offer->id,
                'percent_off' => $offer->percentOff,
                'min_quantity' => $offer->minQuantity,
                'whole_series' => $offer->wholeSeries,
                'free_delivery' => $offer->freeDelivery,
                'target_label' => $offer->targetLabel,
            ],
        ];
    }

    public function view(Promotion $promotion): JsonResponse
    {
        $promotion->increment('views');

        return response()->json(null, 204);
    }

    public function click(Promotion $promotion): JsonResponse
    {
        $promotion->increment('clicks');

        return response()->json(null, 204);
    }
}
