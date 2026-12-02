<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Filament\Resources\ContestAwards\ContestAwardResource;
use App\Models\Contest;
use App\Models\ContestAward;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/** Avviso agli admin: uno o più incaricati hanno raggiunto un obiettivo di un contest e il premio aspetta la conferma. */
class ContestAwardsToConfirm extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @param  Collection<int, ContestAward>  $awards */
    public function __construct(public Contest $contest, public Collection $awards, public bool $provisional = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = $this->awards->count();
        if ($this->provisional) {
            $mail = (new MailMessage)->subject(($n === 1 ? 'Un premio provvisorio' : "{$n} premi provvisori").' - '.$this->contest->name)
                ->greeting('Obiettivo raggiunto nel contest «'.$this->contest->name.'»')
                ->line(($n === 1 ? 'Questo incaricato ha raggiunto un obiettivo.' : 'Questi incaricati hanno raggiunto un obiettivo.').' Il premio è provvisorio: diventa da confermare dopo '.(int) $this->contest->payout_after_months.' mesi di qualifica mantenuta o incrementata.');
        } else {
            $mail = (new MailMessage)->subject(($n === 1 ? 'Un premio' : "{$n} premi").' da confermare - '.$this->contest->name)
                ->greeting('Premio da confermare nel contest «'.$this->contest->name.'»')
                ->line($n === 1 ? 'Questo incaricato ha raggiunto un obiettivo. Il premio aspetta la tua conferma:' : 'Questi incaricati hanno raggiunto un obiettivo. I premi aspettano la tua conferma:');
        }
        foreach ($this->awards->loadMissing('consultant') as $a) {
            $mail->line('• '.($a->consultant?->name ?? 'Incaricato').' - '.$a->tier_label.': '.$this->contest->money($a->amount).($this->provisional && $a->matures_at ? ' (pagabile dal '.$a->matures_at->timezone('Europe/Rome')->format('d/m/Y').')' : ''));
        }

        return $mail->action($this->provisional ? 'Vedi i premi' : 'Conferma i premi', ContestAwardResource::getUrl('index'));
    }
}
