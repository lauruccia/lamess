<?php

declare(strict_types=1);

namespace App\Filament\Resources\LamessPoints;

use App\Domain\Points\Countries;
use App\Domain\Points\PointGeocoder;
use App\Filament\Concerns\GatedByPermission;
use App\Filament\Resources\LamessPoints\Pages\CreateLamessPoint;
use App\Filament\Resources\LamessPoints\Pages\EditLamessPoint;
use App\Filament\Resources\LamessPoints\Pages\ListLamessPoints;
use App\Filament\Support\FormSection;
use App\Models\Consultant;
use App\Models\LamessPoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Lamèss Point: i locali dove si acquista sul posto. Quelli attivi e con le coordinate compaiono sulla mappa
 * pubblica /lamess-point. Le coordinate si calcolano dall'indirizzo (OpenStreetMap) e si possono correggere a mano.
 */
class LamessPointResource extends Resource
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

    protected static ?string $model = LamessPoint::class;

    protected static ?string $slug = 'lamess-points';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Vendite';

    protected static ?string $modelLabel = 'Lamèss Point';

    protected static ?string $pluralModelLabel = 'Lamèss Point';

    protected static ?int $navigationSort = 40;

    /** Campi dell'indirizzo: se cambiano, le coordinate si ricalcolano al salvataggio. */
    public const ADDRESS_FIELDS = ['address', 'postcode', 'city', 'province', 'country'];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            FormSection::make('Il locale', 'Nome, descrizione e foto come compaiono sulla mappa pubblica.', [
                TextInput::make('name')->label('Nome del locale')->required()->maxLength(150),
                FileUpload::make('photo_path')->label('Foto')->image()->maxSize(4096)->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->disk('local')->directory('shop/points')->visibility('private'),
                Textarea::make('description')->label('Descrizione breve')->rows(3)->maxLength(600)->columnSpanFull()
                    ->helperText('Facoltativa. Due o tre righe: che locale è, cosa si trova.'),
            ]),
            FormSection::make('Dove si trova', 'Le coordinate si calcolano da sole dall\'indirizzo quando salvi; se il punto sulla mappa non è preciso, correggile a mano.', [
                TextInput::make('address')->label('Via e numero civico')->required()->maxLength(190)->columnSpanFull(),
                TextInput::make('postcode')->label('CAP')->maxLength(20),
                TextInput::make('city')->label('Città')->required()->maxLength(100),
                TextInput::make('province')->label('Provincia / regione')->maxLength(60)->helperText('In Italia la sigla, es. AR.'),
                Select::make('country')->label('Paese')->options(fn () => Countries::options())->searchable()->default('IT')->required(),
                TextInput::make('latitude')->label('Latitudine')->numeric()->minValue(-90)->maxValue(90)->step('any')
                    ->helperText('Vuote: si calcolano al salvataggio.')
                    ->suffixAction(Action::make('geocode')->icon('heroicon-o-map-pin')->tooltip('Calcola dall\'indirizzo')
                        ->action(function ($get, $set): void {
                            $hit = app(PointGeocoder::class)->locate((string) $get('address'), $get('postcode'), (string) $get('city'), $get('province'), (string) ($get('country') ?: 'IT'));
                            if ($hit === null) {
                                Notification::make()->title('Indirizzo non trovato')->body('Controlla via e città, oppure inserisci le coordinate a mano (da Google Maps: tasto destro sul punto → copia le coordinate).')->warning()->send();

                                return;
                            }
                            $set('latitude', $hit['lat']);
                            $set('longitude', $hit['lng']);
                            Notification::make()->title('Coordinate trovate')->body('Salva per aggiornare la mappa.')->success()->send();
                        })),
                TextInput::make('longitude')->label('Longitudine')->numeric()->minValue(-180)->maxValue(180)->step('any'),
                View::make('filament.lamess-point-map')->columnSpanFull()
                    ->visible(fn (?LamessPoint $record) => $record?->hasCoordinates() === true),
            ]),
            FormSection::make('Contatti e orari', 'Quello che serve a chi vuole andarci.', [
                TextInput::make('phone')->label('Telefono')->tel()->maxLength(40),
                TextInput::make('email')->label('Email')->email()->maxLength(190),
                TextInput::make('website')->label('Sito web')->url()->maxLength(255),
                TextInput::make('instagram')->label('Instagram (link)')->url()->maxLength(255),
                TextInput::make('facebook')->label('Facebook (link)')->url()->maxLength(255),
                Textarea::make('opening_hours')->label('Orari')->rows(3)->maxLength(500)->columnSpanFull()
                    ->helperText('Testo libero, una riga per fascia. Es. «Lun-Ven 7-19» e «Sab 8-13».'),
            ]),
            FormSection::make('Pubblicazione', 'Un punto spento resta salvato ma non compare sulla mappa.', [
                Toggle::make('active')->label('Visibile sulla mappa')->default(false),
                TextInput::make('sort_order')->label('Posizione nell\'elenco')->numeric()->integer()->default(0)->helperText('Più basso = prima, a parità di distanza.'),
                Select::make('consultant_id')->label('Incaricato collegato')->searchable()->placeholder('Nessuno')
                    ->helperText('Solo interno: non compare sul sito. Di solito il titolare del locale, iscritto come incaricato nella struttura di un altro incaricato.')
                    ->getSearchResultsUsing(fn (string $search) => Consultant::query()->where('status', '!=', 'terminated')
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))->limit(30)->get()->mapWithKeys(fn (Consultant $c) => [$c->id => "{$c->name} [{$c->code}]"])->all())
                    ->getOptionLabelUsing(fn ($value) => ($c = Consultant::find($value)) ? "{$c->name} [{$c->code}]" : null),
                Textarea::make('notes')->label('Note interne')->rows(3)->maxLength(2000)->columnSpanFull()->helperText('Accordi, referenti, scadenze: non compaiono sul sito.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('consultant'))
            ->columns([
                TextColumn::make('name')->label('Locale')->searchable(['name', 'city', 'postcode', 'address'])->sortable()
                    ->description(fn (LamessPoint $p) => $p->fullAddress()),
                TextColumn::make('country')->label('Paese')->formatStateUsing(fn (?string $state) => Countries::name($state))->sortable()->toggleable(),
                IconColumn::make('latitude')->label('Sulla mappa')->state(fn (LamessPoint $p) => $p->hasCoordinates())->boolean()
                    ->tooltip(fn (LamessPoint $p) => $p->hasCoordinates() ? 'Coordinate presenti' : 'Coordinate mancanti: il punto non compare sulla mappa'),
                ToggleColumn::make('active')->label('Visibile')->disabled(fn () => ! (bool) auth()->user()?->can('lamesspoint.manage')),
                TextColumn::make('consultant.name')->label('Incaricato')->placeholder('—')->description(fn (LamessPoint $p) => $p->consultant?->code)->toggleable(),
                TextColumn::make('updated_at')->label('Aggiornato')->dateTime('d/m/Y H:i')->timezone('Europe/Rome')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])->filters([
                TernaryFilter::make('active')->label('Visibile sulla mappa'),
                SelectFilter::make('country')->label('Paese')->options(fn () => array_intersect_key(Countries::options(), array_flip(LamessPoint::query()->distinct()->pluck('country')->all()))),
            ]);
    }

    /**
     * Completa le coordinate prima del salvataggio: se mancano, o se l'indirizzo è cambiato e le coordinate no,
     * le chiede a OpenStreetMap. Se non le trova avvisa l'admin; il punto si salva comunque.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withCoordinates(array $data, ?LamessPoint $record = null): array
    {
        $missing = blank($data['latitude'] ?? null) || blank($data['longitude'] ?? null);
        $addressChanged = $record !== null && collect(self::ADDRESS_FIELDS)->contains(fn (string $f) => (string) ($data[$f] ?? '') !== (string) ($record->getOriginal($f) ?? ''));
        $coordsUntouched = $record !== null && (float) ($data['latitude'] ?? 0) === (float) $record->getOriginal('latitude') && (float) ($data['longitude'] ?? 0) === (float) $record->getOriginal('longitude');
        if (! $missing && ! ($addressChanged && $coordsUntouched)) {
            return $data;
        }
        $hit = app(PointGeocoder::class)->locate((string) ($data['address'] ?? ''), $data['postcode'] ?? null, (string) ($data['city'] ?? ''), $data['province'] ?? null, (string) ($data['country'] ?? 'IT'));
        if ($hit !== null) {
            $data['latitude'] = $hit['lat'];
            $data['longitude'] = $hit['lng'];
        } elseif ($missing) {
            Notification::make()->title('Coordinate non trovate')->body('Il punto è salvato ma non compare sulla mappa finché non inserisci latitudine e longitudine.')->warning()->persistent()->send();
        }

        return $data;
    }

    public static function getPages(): array
    {
        return ['index' => ListLamessPoints::route('/'), 'create' => CreateLamessPoint::route('/create'), 'edit' => EditLamessPoint::route('/{record}/edit')];
    }
}
