<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPointRequests;

use App\Domain\Audit\AuditLog;
use App\Domain\Points\Countries;
use App\Filament\Concerns\GatedByPermission;
use App\Filament\Resources\LamessPointRequests\Pages\ListLamessPointRequests;
use App\Filament\Resources\LamessPoints\LamessPointResource;
use App\Models\LamessPoint;
use App\Models\LamessPointRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Richieste «Diventa Lamèss Point» arrivate dal sito: l'amministrazione ricontatta, fa l'accordo e crea il punto. */
class LamessPointRequestResource extends Resource
{
    use GatedByPermission;

    protected static function viewPermission(): string
    {
        return 'lamesspoint.view';
    }

    protected static function managePermission(): string
    {
        return 'lamesspoint.manage';
    }

    protected static ?string $model = LamessPointRequest::class;

    protected static ?string $slug = 'lamess-point-requests';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Vendite';

    protected static ?string $modelLabel = 'richiesta Lamèss Point';

    protected static ?string $pluralModelLabel = 'Richieste Lamèss Point';

    protected static ?int $navigationSort = 41;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $n = LamessPointRequest::where('status', 'pending')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('business_name')->label('Locale')->searchable(['business_name', 'contact_name', 'email', 'phone', 'city'])
                    ->description(fn (LamessPointRequest $r) => $r->city.' · '.Countries::name($r->country)),
                TextColumn::make('contact_name')->label('Referente')->description(fn (LamessPointRequest $r) => $r->email.' · '.$r->phone),
                TextColumn::make('message')->label('Messaggio')->placeholder('—')->limit(80)->tooltip(fn (LamessPointRequest $r) => $r->message)->wrap()->toggleable(),
                TextColumn::make('status')->label('Stato')->badge()->formatStateUsing(fn (string $state) => LamessPointRequest::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => ['pending' => 'warning', 'contacted' => 'info', 'accepted' => 'success', 'rejected' => 'gray'][$state] ?? 'gray')
                    ->description(fn (LamessPointRequest $r) => $r->notes),
                TextColumn::make('created_at')->label('Ricevuta il')->dateTime('d/m/Y H:i')->timezone('Europe/Rome')->sortable(),
            ])->filters([
                SelectFilter::make('status')->label('Stato')->options(LamessPointRequest::STATUS_LABELS),
            ])->recordActions([
                Action::make('status')->label('Aggiorna')->icon('heroicon-o-pencil-square')->color('gray')->authorize('lamesspoint.manage')
                    ->fillForm(fn (LamessPointRequest $r) => ['status' => $r->status, 'notes' => $r->notes])
                    ->schema([
                        Select::make('status')->label('Stato')->options(LamessPointRequest::STATUS_LABELS)->required(),
                        Textarea::make('notes')->label('Note interne')->rows(3)->maxLength(2000),
                    ])
                    ->action(function (LamessPointRequest $r, array $data): void {
                        $r->update(['status' => $data['status'], 'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null]);
                        AuditLog::record('lamess_point_request.update', "Richiesta Lamèss Point di «{$r->business_name}»: ".LamessPointRequest::STATUS_LABELS[$r->status], $r);
                        Notification::make()->title('Richiesta aggiornata')->success()->send();
                    }),
                Action::make('createPoint')->label('Crea il Lamèss Point')->icon('heroicon-o-map-pin')->color('success')->authorize('lamesspoint.manage')
                    ->visible(fn (LamessPointRequest $r) => $r->lamess_point_id === null && $r->status !== 'rejected')
                    ->requiresConfirmation()->modalDescription('Crea un Lamèss Point con nome, città e contatti della richiesta, ancora non visibile: completi indirizzo e foto e poi lo accendi. La richiesta passa ad «Accordo fatto».')
                    ->action(function (LamessPointRequest $r) {
                        $point = LamessPoint::create([
                            'name' => $r->business_name, 'address' => '', 'city' => $r->city, 'country' => $r->country,
                            'phone' => $r->phone, 'email' => $r->email, 'active' => false,
                            'notes' => trim('Da richiesta del '.$r->created_at?->timezone('Europe/Rome')->format('d/m/Y').' · referente '.$r->contact_name."\n".($r->message ?? '')),
                        ]);
                        $r->update(['status' => 'accepted', 'lamess_point_id' => $point->id]);
                        AuditLog::record('lamess_point.create', "Lamèss Point «{$point->name}» creato dalla richiesta", $point);

                        return redirect(LamessPointResource::getUrl('edit', ['record' => $point]));
                    }),
                Action::make('openPoint')->label('Apri il punto')->icon('heroicon-o-arrow-right')->color('gray')
                    ->visible(fn (LamessPointRequest $r) => $r->lamess_point_id !== null)
                    ->url(fn (LamessPointRequest $r) => LamessPointResource::getUrl('edit', ['record' => $r->lamess_point_id])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListLamessPointRequests::route('/')];
    }
}
