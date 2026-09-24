<?php

namespace App\Mail;

use App\Models\AdvertiserLead;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdvertiserLeadFollowUpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public AdvertiserLead $lead,
        public string $followUpType,
        public string $subjectLine,
        public array $packages,
        public ?string $summary,
        public string $unsubscribeUrl,
    ) {}

    public function build()
    {
        return $this->from(config('mail.from.address'), config('mail.from.name'))
            ->subject($this->subjectLine)
            ->view('emails.advertiser-lead-follow-up');
    }
}
