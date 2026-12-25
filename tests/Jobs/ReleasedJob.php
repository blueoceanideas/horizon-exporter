<?php

namespace RenokiCo\HorizonExporter\Test\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class ReleasedJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function handle()
    {
        $this->release(1);
    }
}
