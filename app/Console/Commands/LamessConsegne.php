<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Orders\OrderService;
use Illuminate\Console\Command;

final class LamessConsegne extends Command
{
    protected $signature = 'lamess:consegne';

    protected $description = 'Segna «consegnato» gli ordini spediti da più dei giorni impostati (consegna presunta) e avvisa il cliente';

    public function handle(OrderService $orders): int
    {
        $days = (int) config('lamess.orders.auto_deliver_days', 0);
        if ($days <= 0) {
            $this->info('Consegna automatica spenta (giorni = 0).');

            return self::SUCCESS;
        }
        $this->info('Ordini segnati come consegnati: '.$orders->autoDeliver($days));

        return self::SUCCESS;
    }
}
