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
     * @param  array<int, array<string, mixed>>  $drops
     */
    public function __construct(
        public readonly User $user,
        public readonly array $drops,
        public readonly string $unsubscribeUrl,
        public readonly string $favoritesUrl,
        public readonly string $alertLocale = 'ru',
        public readonly bool $includesCategory = false,
    ) {}

    public function envelope(): Envelope
    {
        if ($this->includesCategory) {
            return new Envelope(subject: __('Актуальные скидки', [], $this->alertLocale).' — Exereto');
        }

        $count = count($this->drops);
        $first = $this->drops[0] ?? null;

        $subject = $count === 1 && $first
            ? __('Снизилась цена (-:pct%): :title', ['pct' => (int) $first['drop_percent'], 'title' => $first['title']], $this->alertLocale)
            : __('Снизились цены на :count товаров из избранного — Exereto', ['count' => $count], $this->alertLocale);

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.price-drop-digest',
        );
    }
}
