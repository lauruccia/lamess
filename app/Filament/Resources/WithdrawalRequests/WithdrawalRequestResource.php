<?php

declare(strict_types=1);

namespace App\Filament\Resources\WithdrawalRequests;

use App\Domain\Access\Superadmin;
use App\Domain\Payouts\PayoutException;
use App\Domain\Payouts\PayoutService;
use App\Domain\Wallet\WalletException;
use App\Domain\Wallet\WithdrawalService;
use App\Filament\Concerns\GatedByPermission;
use App\Filament\Resources\WithdrawalRequests\Pages\EditWithdrawalRequest;
use App\Filament\Resources\WithdrawalRequests\Pages\ListWithdrawalRequests;
use App\Models\Payout;
use App\Models\WithdrawalRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/** Richieste di prelievo dal wallet (modalità di pagamento «su richiesta»). */
class WithdrawalRequestResource extends Resource
{
    use GatedByPermission;

    protected static function viewPermission(): string
    {
        return 'withdrawals.view';
    }

    protected static function managePermission(): string
    {
        return 'withdrawals.manage';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return Superadmin::is();
    }

    public static function canDelete($record): bool
    {
        return Superadmin::is();
    }

    protected static ?string $model = WithdrawalRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Compensi';

    protected static ?string $modelLabel = 'richiesta di prelievo';

    protected static ?string $pluralModelLabel = 'Prelievi su richiesta';

    protected static ?int $navigationSort = 5;

    public static function getNavigationBadge(): ?string
    {
        $n = WithdrawalRequest::current()->where('status', WithdrawalRequest::REQUESTED)->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('consultant.code')->label('Codice')->searchable(),
            TextColumn::make('consultant.name')->label('Incaricato')->searchable(),
            TextColumn::make('currency')->label('Valuta')->badge()->formatStateUsing(fn (string $state) => $state === 'ky' ? 'KY' : '€')->color(fn (string $state) => $state === 'ky' ? 'warning' : 'gray'),
            TextColumn::make('gross')->label('Lordo')->numeric(2),
            TextColumn::make('withholding')->label('Ritenuta')->numeric(2)->toggleable(),
            TextColumn::make('inps')->label('INPS')->numeric(2)->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('fee')->label('Commissione')->numeric(2)->toggleable(),
            TextColumn::make('net')->label('Netto')->numeric(2),
            TextColumn::make('payment_reference')->label('Riferimento')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('status')->label('Stato')->badge()->color(fn (string $state) => match ($state) {
                'paid' => 'success', 'rejected', 'cancelled' => 'gray', 'approved' => 'info', default => 'warning',
            })->description(fn (WithdrawalRequest $record): ?string => $record->isHistorical() ? 'Storico: non conteggiato' : null),
            TextColumn::make('document_name')->label('Documento')->placeholder('— (da aggiungere)')->toggleable(),
            TextColumn::make('due_by')->label('Da pagare entro')->date('d/m/Y'),
            TextColumn::make('requested_at')->label('Richiesto il')->dateTime('d/m/Y H:i', 'Europe/Rome')->sortable(),
        ])->filters([
            SelectFilter::make('currency')->label('Valuta')->options(['eur' => '€', 'ky' => 'KY (KMoney)']),
            SelectFilter::make('status')->label('Stato')->options(['requested' => 'Richiesto', 'approved' => 'Approvato', 'paid' => 'Pagato', 'rejected' => 'Rifiutato', 'cancelled' => 'Annullato']),
        ])->recordActions([
            Action::make('document')->label('Documento')->iconButton()->tooltip('Scarica il documento fiscale')->icon('heroicon-o-document-arrow-down')
                ->visible(fn (WithdrawalRequest $r) => $r->document_path !== null)
                ->action(fn (WithdrawalRequest $record) => Storage::disk('local')->download($record->document_path, $record->document_name ?: 'documento')),
            Action::make('approve')->authorize('withdrawals.manage')->label('Approva')->iconButton()->tooltip('Approva')->icon('heroicon-o-check')->color('success')
                ->visible(fn (WithdrawalRequest $r) => ! $r->isHistorical() && $r->status === WithdrawalRequest::REQUESTED)->requiresConfirmation()
                ->modalDescription(fn (WithdrawalRequest $record) => $record->isKy()
                    ? 'Conferma la richiesta in KY: nessun pagamento SEPA. Accredita poi i KY a mano in KMoney e premi «Segna come pagato».'
                    : 'Ricalcola le trattenute e crea il pagamento «da pagare»: poi compare in Pagamenti e nel file SEPA.')
                ->action(function (WithdrawalRequest $record, WithdrawalService $svc): void {
                    try {
                        $svc->approve($record);
                        Notification::make()->title($record->isKy() ? 'Prelievo in KY approvato: accredita i KY in KMoney e segnalo come pagato' : 'Prelievo approvato: pagamento creato')->success()->send();
                    } catch (WalletException $e) {
                        Notification::make()->title('Operazione non consentita')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('markPaidKy')->authorize('withdrawals.manage')->label('Segna come pagato')->iconButton()->tooltip('Segna come pagato (KY accreditati in KMoney)')->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn (WithdrawalRequest $r) => ! $r->isHistorical() && $r->isKy() && $r->status === WithdrawalRequest::APPROVED)
                ->modalDescription('I KY vengono scalati dalla Tasca dell\'incaricato e non sono più disponibili: si paga una sola volta. Fallo solo dopo aver accreditato i KY in KMoney.')
                ->schema([TextInput::make('reference')->label('Riferimento dell\'accredito in KMoney (facoltativo)')->maxLength(150)])
                ->action(function (array $data, WithdrawalRequest $record, WithdrawalService $svc): void {
                    try {
                        $svc->markPaid($record, $data['reference'] ?? null);
                        Notification::make()->title('Prelievo segnato come pagato: KY scalati dalla Tasca')->success()->send();
                    } catch (WalletException $e) {
                        Notification::make()->title('Operazione non consentita')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('markPaidEur')->authorize('withdrawals.manage')->label('Segna come pagato')->iconButton()->tooltip('Segna come pagato (bonifico effettuato)')->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn (WithdrawalRequest $r) => ! $r->isHistorical() && ! $r->isKy() && $r->status === WithdrawalRequest::APPROVED && $r->payout?->status === Payout::TO_PAY)
                ->modalDescription('Segna come pagato il bonifico di questo prelievo: l\'importo viene scalato dalla Tasca, emessa la ricevuta e non si può pagare di nuovo.')
                ->schema([TextInput::make('reference')->label('Riferimento del bonifico (CRO/TRN)')->required()->maxLength(150)])
                ->action(function (array $data, WithdrawalRequest $record, PayoutService $payouts): void {
                    try {
                        $payouts->markPaid($record->payout, (string) $data['reference'], now());
                        Notification::make()->title('Bonifico segnato come pagato: importo scalato dalla Tasca')->success()->send();
                    } catch (PayoutException|WalletException $e) {
                        Notification::make()->title('Operazione non consentita')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('reject')->authorize('withdrawals.manage')->label('Rifiuta')->iconButton()->tooltip('Rifiuta')->icon('heroicon-o-x-mark')->color('danger')
                ->visible(fn (WithdrawalRequest $r) => ! $r->isHistorical() && $r->status === WithdrawalRequest::REQUESTED)
                ->schema([Textarea::make('reason')->label('Motivo (lo legge l’incaricato)')->required()])
                ->action(function (array $data, WithdrawalRequest $record, WithdrawalService $svc): void {
                    try {
                        $svc->reject($record, $data['reason']);
                        Notification::make()->title('Prelievo rifiutato')->success()->send();
                    } catch (WalletException $e) {
                        Notification::make()->title('Operazione non consentita')->body($e->getMessage())->danger()->send();
                    }
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListWithdrawalRequests::route('/'), 'edit' => EditWithdrawalRequest::route('/{record}/edit')];
    }
}
