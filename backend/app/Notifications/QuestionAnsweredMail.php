<?php

namespace App\Notifications;

use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Store;
use App\Themes\ThemeService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "Your question about … was answered" — one email per question (App\Catalog\ProductQuestions::notify). */
class QuestionAnsweredMail extends Mailable
{
    public function __construct(public Store $store, public Product $product, public ProductQuestion $question) {}

    public function envelope(): Envelope
    {
        $settings = NotificationSettings::for($this->store);
        $replyTo = $settings->get('reply_to');

        return new Envelope(
            from: new Address(config('mail.from.address'), $settings->get('sender_name')),
            replyTo: $replyTo ? [new Address($replyTo, $this->store->name)] : [],
            subject: __('Your question about :product was answered', ['product' => $this->product->title]),
        );
    }

    public function content(): Content
    {
        $theme = app(ThemeService::class)->resolve($this->store);
        $base = $this->store->storefrontUrl().OrderMail::localePrefix($this->question->locale, $this->store);

        return new Content(view: 'emails.question_answered', with: [
            'store' => $this->store, 'theme' => $theme, 'product' => $this->product, 'q' => $this->question,
            'url' => $base.'/products/'.$this->product->handle.'#qa',
            'c' => OrderMail::palette($theme),
        ]);
    }
}
