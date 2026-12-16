<?php

declare(strict_types=1);

namespace App\Domain\Points;

use App\Domain\Access\Roles;
use App\Models\LamessPointRequest;
use App\Models\User;
use App\Notifications\LamessPointRequestedAdmin;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Richieste «Diventa Lamèss Point»: si salvano e si avvisano admin e super admin, che ricontattano la persona. */
final class PointRequestService
{
    /** @param  array<string, mixed>  $data  business_name, contact_name, email, phone, city, country, message */
    public function submit(array $data, ?string $ip = null): LamessPointRequest
    {
        $request = LamessPointRequest::create([
            'business_name' => trim((string) $data['business_name']),
            'contact_name' => trim((string) $data['contact_name']),
            'email' => mb_strtolower(trim((string) $data['email'])),
            'phone' => trim((string) $data['phone']),
            'city' => trim((string) $data['city']),
            'country' => strtoupper((string) ($data['country'] ?? 'IT')),
            'message' => filled($data['message'] ?? null) ? trim((string) $data['message']) : null,
            'privacy_at' => now(),
            'status' => 'pending',
            'ip' => $ip,
        ]);
        $this->notifyAdmins($request);

        return $request;
    }

    /** True se dalla stessa email c'è già una richiesta da contattare: evita i doppioni da doppio invio. */
    public function hasPending(string $email): bool
    {
        return LamessPointRequest::where('email', mb_strtolower(trim($email)))->where('status', 'pending')->exists();
    }

    /** Best-effort: un errore di posta non blocca mai la richiesta. */
    private function notifyAdmins(LamessPointRequest $request): void
    {
        if (! config('lamess.mail_enabled')) {
            return;
        }
        try {
            $to = collect(User::role([Roles::ADMIN, Roles::SUPER_ADMIN])->whereNotNull('email')->pluck('email'))
                ->map(fn ($e) => strtolower(trim((string) $e)))->filter()->unique()->values()->all();
            if ($to !== []) {
                Notification::route('mail', $to)->notify(new LamessPointRequestedAdmin($request));
            }
        } catch (Throwable $e) {
            Log::warning('Avviso agli admin per la richiesta Lamèss Point non inviato', ['richiesta' => $request->id, 'errore' => $e->getMessage()]);
        }
    }
}
