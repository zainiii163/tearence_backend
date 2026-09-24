<?php

namespace App\Jobs;

use App\Models\AdvertiserLeadFollowUp;
use App\Services\AdvertiserLeadFollowUpService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendAdvertiserLeadFollowUp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $followUpId)
    {
    }

    public function handle(AdvertiserLeadFollowUpService $service): void
    {
        $followUp = AdvertiserLeadFollowUp::query()->find($this->followUpId);
        if (! $followUp) {
            return;
        }

        $service->send($followUp);
    }
}
