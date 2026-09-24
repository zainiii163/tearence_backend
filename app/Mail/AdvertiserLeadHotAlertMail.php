<?php

namespace App\Mail;

use App\Models\AdvertiserLead;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdvertiserLeadHotAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public AdvertiserLead $lead)
    {
    }

    public function build()
    {
        $name = $this->lead->business_name ?: $this->lead->name ?: $this->lead->email ?: 'Unknown';

        return $this->from(config('mail.from.address'), config('mail.from.name'))
            ->subject('Hot advertiser lead (score ' . $this->lead->lead_score . '): ' . $name)
            ->view('emails.advertiser-lead-hot-alert');
    }
}
