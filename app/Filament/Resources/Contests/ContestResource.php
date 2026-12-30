<?php

declare(strict_types=1);

namespace App\Filament\Resources\Contests;

use App\Domain\Career\RankPalette;
use App\Domain\Contests\ContestService;
use App\Filament\Concerns\GatedByPermission;
use App\Filament\Resources\Contests\Pages\CreateContest;
use App\Filament\Resources\Contests\Pages\EditContest;
use App\Filament\Resources\Contests\Pages\ListContests;
use App\Models\Contest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Contest e bonus temporanei: l'admin li crea, li accende e li spegne; i premi maturati si confermano in «Premi dei contest». */
class ContestResource extends Resource
{
    use GatedByPermission;

    protected static ?string $model = Contest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static string|UnitEnum|null $navigationGroup = 'Compensi';

    protected static ?string $modelLabel = 'contest';

    protected static ?string $pluralModelLabel = 'Contest e bonus temporanei';

    protected static ?string $slug = 'contest';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    protected static function viewPermission(): string
    {
        return 'contests.view';
    }

    protected static function managePermission(): string
    {
        return 'contests.manage';
    }

    public static function form(Schema $schema): Schema
    {
        $goal = static fn (Get $get): string => (string) ($get('goal_type') ?: Contest::NEW_CUSTOMERS);
        $hint = static fn (Get $get): string => match ($get('goal_type') ?: Contest::NEW_CUSTOMERS) {
            Contest::NEW_CUSTOMERS => 'Esempio: 5 clienti nuovi → 50 €, 10 clienti nuovi → 150 €.',
            Contest::REVENUE => 'Esempio: 1.000 € di fatturato → 40 €, 3.000 € → 150 €. Si conta l\'imponibile, IVA esclusa.',
            Contest::NEW_TEAM => 'Esempio: 2 nuovi incaricati → 60 €, 5 → 200 €.',
            default => $get('rank_mode') === 'hold' ? 'Scegli la qualifica e il premio: lo riceve chi la mantiene per i mesi indicati.' : ($get('rank_mode') === 'earned' ? 'Scegli la qualifica e il premio: lo riceve chi ne raggiunge i requisiti (es. 3 clienti per Pearl), anche se sulla carta ha già una qualifica più alta.' : 'Scegli la qualifica e il premio: chi la raggiunge nel periodo lo riceve.'),
        };

        return $schema->columns(1)->components([
            Section::make('Contest')->compact()->columns(4)->schema([
                TextInput::make('name')->label('Nome')->required()->maxLength(120)->placeholder('Es. Fast Start dicembre')->columnSpan(2),
                Select::make('goal_type')->label('Cosa si premia')->options(Contest::GOALS)->required()->live()->default(Contest::NEW_CUSTOMERS),
                Select::make('tier_mode')->label('Se ci sono più soglie')->options(Contest::TIER_MODES)->required()->default(Contest::HIGHEST),
                DateTimePicker::make('starts_at')->label('Inizia il')->seconds(false)->timezone('Europe/Rome')->required(),
                DateTimePicker::make('ends_at')->label('Finisce il')->seconds(false)->timezone('Europe/Rome')->required()->after('starts_at'),
                Select::make('scope')->label('Cosa conta')->options(Contest::SCOPES)->default('direct')->visible(fn (Get $get) => $get('goal_type') === Contest::REVENUE)
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::REVENUE ? ($state ?: 'direct') : 'direct'),
                TextInput::make('min_order')->label('Primo ordine minimo €')->numeric()->minValue(0)->visible(fn (Get $get) => $get('goal_type') === Contest::NEW_CUSTOMERS)
                    ->placeholder('nessun minimo')->helperText('IVA inclusa. Cliente nuovo = primo ordine pagato nel periodo.')->dehydratedWhenHidden(),
                Select::make('rank_mode')->label('Come si premia la qualifica')->options(Contest::RANK_MODES)->default('earned')->live()->visible(fn (Get $get) => $get('goal_type') === Contest::RANK)->columnSpan(2)
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::RANK ? ($state ?: 'new') : 'new'),
                TextInput::make('hold_months')->label('Per almeno (mesi)')->numeric()->minValue(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') === 'hold' ? 1 : 0)->maxValue(36)->default(3)->visible(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') === 'hold')->required(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') === 'hold')
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') === 'hold' ? (int) $state : 0),
                Select::make('hold_from')->label('I mesi contano')->options(Contest::HOLD_FROM)->default('achieved')->visible(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') === 'hold')
                    ->helperText('Serve averla già prima dell\'inizio. «Dall\'inizio»: si contano i mesi interi chiusi dopo la partenza.')->dehydratedWhenHidden()
                    ->dehydrateStateUsing(fn ($state) => $state ?: 'achieved'),
                Toggle::make('include_granted')->label('Includi qualifiche garantite o forzate')->default(false)->inline(false)->visible(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') !== 'earned')
                    ->helperText('Spento: contano solo le qualifiche ottenute con i requisiti del piano. Acceso: anche «mantieni fino al…» e quelle assegnate a mano.')
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::RANK && (bool) $state),
                TextInput::make('payout_after_months')->label('Pagabile dopo (mesi)')->numeric()->minValue(0)->maxValue(36)->default(0)->visible(fn (Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') !== 'hold')
                    ->helperText('0 = subito. Es. 3: il premio nasce provvisorio e si può confermare dopo 3 mesi chiusi con qualifica mantenuta o più alta.')
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::RANK && $get('rank_mode') !== 'hold' ? (int) $state : 0),
                Select::make('display_unit')->label('Mostra i premi in')->options(Contest::UNITS)->default('eur')->required()->live()->helperText('1 KY = 1 €. Cambia solo come compaiono.'),
                Toggle::make('active')->label('Attivo')->default(false)->inline(false)->helperText('Spento: non calcola premi.'),
                Textarea::make('description')->label('Testo che vedono gli incaricati')->rows(2)->maxLength(1000)->columnSpanFull()->placeholder('Una riga che spiega il contest (facoltativo)'),
            ]),
            Section::make('Soglie e premi')->compact()->description($hint)->schema([
                Repeater::make('tiers')->hiddenLabel()->required()->minItems(1)->addActionLabel('+ Aggiungi soglia')->defaultItems(1)->columns(3)->compact()->schema([
                    TextInput::make('threshold')->label(fn (Get $get) => match ($get('../../goal_type')) {
                        Contest::NEW_CUSTOMERS => 'Nuovi clienti', Contest::REVENUE => 'Fatturato €', Contest::NEW_TEAM => 'Nuovi incaricati', default => 'Soglia',
                    })->numeric()->minValue(1)->required(fn (Get $get) => $get('../../goal_type') !== Contest::RANK)->visible(fn (Get $get) => $get('../../goal_type') !== Contest::RANK),
                    Select::make('rank')->label('Qualifica')->options(fn () => collect(RankPalette::forPlan())->mapWithKeys(fn ($r) => [$r['code'] => $r['name']])->all())
                        ->required(fn (Get $get) => $get('../../goal_type') === Contest::RANK)->visible(fn (Get $get) => $get('../../goal_type') === Contest::RANK),
                    TextInput::make('amount')->label('Premio')->suffix(fn (Get $get) => $get('../../display_unit') === 'ky' ? 'KY' : '€')->numeric()->minValue(0.01)->required(),
                    TextInput::make('label')->label('Nome della soglia')->maxLength(80)->placeholder('facoltativo'),
                ]),
                Textarea::make('notes')->label('Note interne')->rows(1)->maxLength(1000)->placeholder('Solo per te (facoltativo)'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $can = static fn (): bool => (bool) auth()->user()?->can('contests.manage');

        return $table->defaultSort('starts_at', 'desc')->striped()->columns([
            TextColumn::make('name')->label('Contest')->searchable()->description(fn (Contest $r) => $r->goalLabel()),
            TextColumn::make('tiers')->label('Soglie')->state(fn (Contest $r) => collect($r->tierList())->map(fn ($t) => $t['label'].' → '.$r->money($t['amount']))->implode(' · '))->wrap(),
            TextColumn::make('status')->label('Stato')->badge()->state(fn (Contest $r) => $r->statusLabel())
                ->color(fn (string $state) => match ($state) {
                    'In corso' => 'success', 'Programmato' => 'info', 'Terminato' => 'warning', default => 'gray',
                }),
            TextColumn::make('starts_at')->label('Dal')->dateTime('d/m/Y H:i', 'Europe/Rome')->sortable(),
            TextColumn::make('ends_at')->label('Al')->dateTime('d/m/Y H:i', 'Europe/Rome')->sortable(),
            TextColumn::make('awards_count')->label('Premi')->counts('awards'),
            ToggleColumn::make('active')->label('Attivo')->disabled(fn () => ! $can()),
        ])->filters([
            SelectFilter::make('goal_type')->label('Obiettivo')->options(Contest::GOALS),
        ])->recordActions([
            Action::make('calc')->label('Calcola ora')->icon(Heroicon::OutlinedCalculator)->visible($can)->requiresConfirmation()
                ->modalDescription('Calcola subito i premi maturati finora. Si può ripetere: non crea doppioni.')
                ->action(function (Contest $record): void {
                    $r = app(ContestService::class)->calculate($record, true);
                    Notification::make()->title("Premi nuovi: {$r['new']} · aggiornati: {$r['updated']}")->success()->send();
                }),
            Action::make('duplicate')->label('Duplica')->icon(Heroicon::OutlinedDocumentDuplicate)->visible($can)
                ->action(function (Contest $record): void {
                    app(ContestService::class)->duplicate($record);
                    Notification::make()->title('Copia creata, spenta, dopo la fine dell’originale')->success()->send();
                }),
            EditAction::make()->iconButton()->tooltip('Modifica'),
            DeleteAction::make()->iconButton()->tooltip('Elimina')->visible(fn (Contest $r) => $r->awards()->doesntExist())
                ->modalDescription('Si possono eliminare solo i contest senza premi. Per fermarlo, disattivalo.'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListContests::route('/'), 'create' => CreateContest::route('/create'), 'edit' => EditContest::route('/{record}/edit')];
    }
}
