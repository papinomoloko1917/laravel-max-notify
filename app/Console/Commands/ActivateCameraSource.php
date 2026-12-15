<?php

namespace App\Console\Commands;

use App\Services\DahuaCgi\SourceRoute;
use Illuminate\Console\Command;
use Throwable;

class ActivateCameraSource extends Command
{
    protected $signature = 'dahua:activate-source {source : Legacy GET or CGI source ID}';

    protected $description = 'Switch the active notification source for its camera';

    public function handle(SourceRoute $route): int
    {
        $id = filter_var($this->argument('source'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Invalid source ID.');

            return self::FAILURE;
        }
        try {
            $route->activate($id);
        } catch (Throwable) {
            $this->error('Source switch failed. Check source configuration and the camera rule.');

            return self::FAILURE;
        }
        $this->info("Source #{$id} is active.");

        return self::SUCCESS;
    }
}
