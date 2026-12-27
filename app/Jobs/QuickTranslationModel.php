<?php

namespace App\Jobs;

use App\Ai\QuickTranslation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Download the model for quick translations from one language to another (App\Ai\QuickTranslation),
 * asked for by a reply's preview that had none: for the next.
 */
class QuickTranslationModel implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public $timeout = 600;

    public $uniqueFor = 600;

    public $from;

    public $to;

    public function __construct($from, $to)
    {
        $this->from = $from;
        $this->to = $to;
    }

    public function uniqueId()
    {
        return $this->from.'-'.$this->to;
    }

    public function handle()
    {
        QuickTranslation::install($this->from, $this->to);
    }
}
