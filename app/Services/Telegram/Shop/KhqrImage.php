<?php

namespace App\Services\Telegram\Shop;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;

/** A KHQR payload as a PNG for the chat: the bank apps scan it from the photo, like the QR on the website. */
class KhqrImage
{
    /** Square side in pixels: large enough for a phone camera to read from another screen. */
    public const SIZE = 600;

    public static function png(string $payload): string
    {
        return (new Writer(new GDLibRenderer(self::SIZE, margin: 2)))->writeString($payload);
    }
}
