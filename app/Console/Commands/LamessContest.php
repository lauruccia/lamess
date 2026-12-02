<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Contests\ContestService;
use Illuminate\Console\Command;

class LamessContest extends Command
{
    protected $signature = 'lamess:contest';

    protected $description = 'Calcola i premi dei contest attivi (ogni ora). I premi restano «da confermare» finché l\'admin non li conferma.';

    public function handle(ContestService $svc): int
    {
        $r = $svc->calculateActive();
        $this->info("Contest: {$r['contests']} in corso, {$r['new']} nuovi premi.");

        return self::SUCCESS;
    }
}
