<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PriceDropDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array<string, mixed>> $drops
     */
    public function __construct(
        public readonly User $user,
        public readonly array $drops,
        public readonly string $unsubscribeUrl,
        public readonly string $favoritesUrl,
        public readonly string $alertLocale = 'ru',
    ) {}

    public function envelope(): Envelope
    {
        $count = count($this->drops);
        $first = $this->drops[0] ?? null;

        $subject = match ($this->alertLocale) {
            'en' => $count === 1 && $first
                ? sprintf('Price dropped (-%d%%): %s', $first['drop_percent'], $first['title'])
                : sprintf('Price drops on %d items from your favorites — Exereto', $count),
            'ka' => $count === 1 && $first
                ? sprintf('ფასი დაიკლო (-%d%%): %s', $first['drop_percent'], $first['title'])
                : sprintf('ფასი დაიკლო %d რჩეულ პროდუქტზე — Exereto', $count),
            default => $count === 1 && $first
                ? sprintf('Снизилась цена (-%d%%): %s', $first['drop_percent'], $first['title'])
                : sprintf('Снизились цены на %d товаров из избранного — Exereto', $count),
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.price-drop-digest',
        );
    }
}
