<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Sent to the buyer when an ebook bought on WWA is ready to download. */
class BookDownloadMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $buyerName,
        public string $bookTitle,
        public string $sellerName,
        public string $downloadUrl,
        public int $downloadLimit,
        public ?string $expiresOn,
        public string $orderNumber,
    ) {}

    public function build()
    {
        return $this->from(config('mail.from.address'), config('mail.from.name'))
            ->subject('Your ebook: '.$this->bookTitle)
            ->view('emails.book-download');
    }
}
