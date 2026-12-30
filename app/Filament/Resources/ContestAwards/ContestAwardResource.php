<?php

declare(strict_types=1);

namespace App\Filament\Resources\ContestAwards;

use App\Domain\Contests\ContestService;
use App\Domain\Wallet\WithdrawalService;
use App\Filament\Concerns\GatedByPermission;
use App\Filament\Resources\ContestAwards\Pages\ListContestAwards;
use App\Models\Contest;
use App\Models\ContestAward;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use UnitEnum;

/** Premi maturati nei contest: l'admin li conferma e vanno in Tasca, oppure li segna pagati a mano o li annulla. */
class ContestAwardResource extends Resource
{
    use GatedByPermission;

    public const STATUS = [
        ContestAward::PROVISIONAL => 'Provvisorio', ContestAward::CALCULATED => 'Da confermare', ContestAward::CONFIRMED => 'Confermato',
        ContestAward::PAID => 'Pagato', ContestAward::CANCELLED => 'Annullato',
    ];

    protected static ?string $model = ContestAward::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = 'Compensi';

    protected static ?string $modelLabel = 'premio contest';

    protected static ?string $pluralModelLabel = 'Premi dei contest';

    protected static ?string $slug = 'premi-contest';

    protected static ?int $navigationSort = 6;

    public static function getNavigationBadge(): ?string
    {
        $n = ContestAward::where('status', ContestAward::CALCULATED)->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Premi da confermare';
    }

    protected static function viewPermission(): string
    {
        return 'contests.view';
    }

    protected static function managePermission(): string
    {
        return 'contests.manage';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['contest', 'consultant', 'confirmer']);
    }

    public static function table(Table $table): Table
    {
        $can = static fn (): bool => (bool) auth()->user()?->can('contests.manage');
        $run = static function (Collection $records, callable $fn): array {
            $ok = 0;
            $errors = [];
            foreach ($records as $a) {
                try {
                    $fn($a);
                    $ok++;
                } catch (Throwable $e) {
                    $errors[] = ($a->consultant?->code ?? $a->consultant_id).': '.$e->getMessage();
                }
            }

            return [$ok, $errors];
        };
        $notify = static function (string $title, array $errors): void {
            Notification::make()->title($title)->body($errors === [] ? null : implode(' · ', $errors))->{$errors === [] ? 'success' : 'warning'}()->send();
        };

        return $table->defaultSort('id', 'desc')->striped()->paginated([25, 50, 100])->defaultPaginationPageOption(50)->columns([
            TextColumn::make('contest.name')->label('Contest')->searchable(),
            TextColumn::make('consultant.code')->label('Codice')->searchable(),
            TextColumn::make('consultant.name')->label('Incaricato')->searchable(),
            TextColumn::make('tier_label')->label('Soglia raggiunta'),
            TextColumn::make('reached_value')->label('Risultato')->numeric(2)->alignEnd(),
            TextColumn::make('amount')->label('Premio')->formatStateUsing(fn ($state, ContestAward $r) => $r->contest?->money($state) ?? '€ '.number_format((float) $state, 2, ',', '.'))->alignEnd()->sortable(),
            TextColumn::make('status')->label('Stato')->badge()->formatStateUsing(fn ($state) => self::STATUS[$state] ?? $state)
                ->color(fn ($state) => match ($state) {
                    ContestAward::PAID => 'success', ContestAward::CONFIRMED => 'info', ContestAward::CANCELLED, ContestAward::PROVISIONAL => 'gray', default => 'warning',
                }),
            TextColumn::make('matures_at')->label('Pagabile dal')->dateTime('d/m/Y')->timezone('Europe/Rome')->placeholder('—')->sortable(),
            TextColumn::make('calculated_at')->label('Calcolato il')->dateTime('d/m/Y H:i')->timezone('Europe/Rome')->sortable(),
            TextColumn::make('confirmer.name')->label('Confermato da')->placeholder('—')->toggleable(),
            TextColumn::make('paid_at')->label('Pagato il')->dateTime('d/m/Y H:i')->timezone('Europe/Rome')->placeholder('—'),
            TextColumn::make('note')->label('Nota')->placeholder('—')->wrap()->toggleable(),
        ])->filters([
            SelectFilter::make('status')->label('Stato')->options(self::STATUS),
            SelectFilter::make('contest_id')->label('Contest')->options(fn () => Contest::orderByDesc('id')->pluck('name', 'id')),
        ])->toolbarActions([
            BulkAction::make('confirm')->label('Conferma e accredita in Tasca')->icon(Heroicon::OutlinedCheckBadge)->color('success')->visible($can)->requiresConfirmation()
                ->modalDescription(fn () => WithdrawalService::enabled()
                    ? 'I premi vanno subito nella Tasca degli incaricati: da lì si prelevano e valgono +25% sugli acquisti.'
                    : 'La Tasca non è attiva nel piano in vigore: i premi restano «Confermato» e vanno pagati a mano (poi «Segna come pagati»).')
                ->action(function (Collection $records) use ($run, $notify): void {
                    [$ok, $err] = $run($records->where('status', ContestAward::CALCULATED), fn ($a) => app(ContestService::class)->confirm($a, auth()->user()));
                    $notify("{$ok} premi confermati", $err);
                })->deselectRecordsAfterCompletion(),
            BulkAction::make('paid')->label('Segna come pagati (a mano)')->icon(Heroicon::OutlinedBanknotes)->visible($can)
                ->schema([TextInput::make('reference')->label('Riferimento del pagamento')->required()->maxLength(120)])
                ->action(function (Collection $records, array $data) use ($run, $notify): void {
                    [$ok, $err] = $run($records->where('status', ContestAward::CONFIRMED), fn ($a) => app(ContestService::class)->markPaid($a, (string) $data['reference']));
                    $notify("{$ok} premi segnati come pagati", $err);
                })->deselectRecordsAfterCompletion(),
            BulkAction::make('cancel')->label('Annulla')->icon(Heroicon::OutlinedXCircle)->color('danger')->visible($can)
                ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(200)])
                ->action(function (Collection $records, array $data) use ($run, $notify): void {
                    [$ok, $err] = $run($records, fn ($a) => app(ContestService::class)->cancel($a, (string) $data['reason']));
                    $notify("{$ok} premi annullati", $err);
                })->deselectRecordsAfterCompletion(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListContestAwards::route('/')];
    }
}
