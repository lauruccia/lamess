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
        return 'payouts.view';
    }

    protected static function managePermission(): string
    {
        return 'payouts.manage';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Che contest è')->columns(2)->schema([
                TextInput::make('name')->label('Nome')->required()->maxLength(120)->placeholder('Es. Fast Start dicembre, Corsa al fatturato…')->columnSpanFull(),
                Textarea::make('description')->label('Descrizione per gli incaricati')->rows(2)->maxLength(1000)->columnSpanFull(),
                Select::make('goal_type')->label('Obiettivo')->options(Contest::GOALS)->required()->live()->default(Contest::NEW_CUSTOMERS),
                Select::make('tier_mode')->label('Come si pagano le soglie')->options(Contest::TIER_MODES)->required()->default(Contest::HIGHEST)
                    ->helperText('«Solo la più alta»: chi arriva a 10 clienti prende il premio dei 10, non anche quello dei 5.'),
                Select::make('scope')->label('Cosa conta')->options(Contest::SCOPES)->default('direct')->visible(fn (Get $get) => $get('goal_type') === Contest::REVENUE)
                    ->dehydratedWhenHidden()->dehydrateStateUsing(fn ($state, Get $get) => $get('goal_type') === Contest::REVENUE ? ($state ?: 'direct') : 'direct'),
                TextInput::make('min_order')->label('Primo ordine minimo (IVA inclusa) €')->numeric()->minValue(0)->visible(fn (Get $get) => $get('goal_type') === Contest::NEW_CUSTOMERS)
                    ->helperText('Un cliente è nuovo se il suo primo ordine pagato cade nel periodo. Vuoto: conta qualsiasi importo.')->dehydratedWhenHidden(),
            ]),
            Section::make('Premi')->description('Una soglia o più soglie. Il premio è in euro e, una volta confermato, va in Tasca come i compensi.')->schema([
                Repeater::make('tiers')->hiddenLabel()->required()->minItems(1)->addActionLabel('Aggiungi soglia')->defaultItems(1)->columns(3)->schema([
                    TextInput::make('threshold')->label(fn (Get $get) => match ($get('../../goal_type')) {
                        Contest::NEW_CUSTOMERS => 'Quanti nuovi clienti', Contest::REVENUE => 'Fatturato da raggiungere (€, IVA esclusa)', Contest::NEW_TEAM => 'Quanti nuovi incaricati', default => 'Soglia',
                    })->numeric()->minValue(1)->required(fn (Get $get) => $get('../../goal_type') !== Contest::RANK)->visible(fn (Get $get) => $get('../../goal_type') !== Contest::RANK),
                    Select::make('rank')->label('Qualifica da raggiungere')->options(fn () => collect(RankPalette::forPlan())->mapWithKeys(fn ($r) => [$r['code'] => $r['name']])->all())
                        ->required(fn (Get $get) => $get('../../goal_type') === Contest::RANK)->visible(fn (Get $get) => $get('../../goal_type') === Contest::RANK),
                    TextInput::make('amount')->label('Premio €')->numeric()->minValue(0.01)->required(),
                    TextInput::make('label')->label('Etichetta (facoltativa)')->maxLength(80),
                ]),
            ]),
            Section::make('Quando')->columns(2)->schema([
                DateTimePicker::make('starts_at')->label('Inizia il')->seconds(false)->timezone('Europe/Rome')->required(),
                DateTimePicker::make('ends_at')->label('Finisce il')->seconds(false)->timezone('Europe/Rome')->required()->after('starts_at'),
                Toggle::make('active')->label('Attivo')->default(false)->helperText('Spento: nessun premio viene calcolato. I premi già maturati restano.'),
                Textarea::make('notes')->label('Note interne')->rows(2)->maxLength(1000),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $can = static fn (): bool => (bool) auth()->user()?->can('payouts.manage');

        return $table->defaultSort('starts_at', 'desc')->striped()->columns([
            TextColumn::make('name')->label('Contest')->searchable()->description(fn (Contest $r) => $r->goalLabel()),
            TextColumn::make('tiers')->label('Soglie')->state(fn (Contest $r) => collect($r->tierList())->map(fn ($t) => $t['label'].' → € '.number_format((float) $t['amount'], 2, ',', '.'))->implode(' · '))->wrap(),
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
