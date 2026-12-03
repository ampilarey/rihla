<?php

namespace Modules\Transport\Filament\Resources\TransportRequests;

use App\Exceptions\DeskRefusal;
use App\Filament\Actions\RecordPayment;
use App\Filament\Concerns\AuthorizesThroughCanMethods;
use App\Models\Partner;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Transport\Filament\Resources\TransportRequests\Pages\ManageTransportRequests;
use Modules\Transport\Models\TransportRequest;
use Modules\Transport\Services\TransportRequests;
use Modules\Transport\Support\OperatorContext;
use UnitEnum;

/**
 * Cargo and charter requests — docs/TRANSPORT_PLAN.md (T4). They arrive
 * from the public form; here staff quote them, record the money, and move
 * them along to delivered. Never edited or deleted: every step is a line.
 *
 * Shared with the operator panel (follow-ups plan, item 8b): staff assign a
 * request to an outside operator, whose owner then quotes and moves it on
 * there. Recording money stays Rihla's — the customer pays Rihla.
 */
class TransportRequestResource extends Resource
{
    use AuthorizesThroughCanMethods;

    protected static ?string $model = TransportRequest::class;

    /** Scoped by OperatorContext below, as the other shared transport screens are. */
    protected static bool $isScopedToTenant = false;

    /** @return Builder<Model> */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $id = OperatorContext::id();

        if ($id !== null) {
            $query->where('partner_id', $id);
        } elseif (OperatorContext::inPanel()) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Cargo & charters';

    protected static ?string $modelLabel = 'cargo or charter request';

    protected static UnitEnum|string|null $navigationGroup = 'Transport';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('transport.viewAny') === true;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = static::getEloquentQuery()->where('status', TransportRequest::REQUESTED)->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function table(Table $table): Table
    {
        $canBook = fn (): bool => auth()->user()?->can('transport.book') === true;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['origin', 'destination', 'operator']))
            ->columns([
                TextColumn::make('reference')->searchable()
                    ->description(fn (TransportRequest $record): string => TransportRequest::KINDS[$record->kind] ?? $record->kind),
                TextColumn::make('route')->label('From → to')
                    ->state(fn (TransportRequest $record): string => ($record->origin->name ?? '?').' → '.($record->destination->name ?? '?'))
                    ->description(fn (TransportRequest $record): string => $record->wanted_on->format('D j M Y')),
                TextColumn::make('what')->label('What')->wrap()
                    ->state(fn (TransportRequest $record): string => $record->kind === TransportRequest::CARGO
                        ? (string) $record->cargo_description.($record->cargo_weight_kg ? ' · '.$record->cargo_weight_kg.' kg' : '')
                        : $record->passengers.' people'),
                TextColumn::make('contact_name')->label('Asked by')->searchable()
                    ->description(fn (TransportRequest $record): string => $record->contact_phone),
                TextColumn::make('quote_minor')->label('Quote')->alignEnd()
                    ->state(fn (TransportRequest $record): string => $record->quote()?->format() ?? '—')
                    ->description(fn (TransportRequest $record): ?string => $record->quote() !== null && $record->owed()->minor > 0 ? 'Owed '.$record->owed()->format() : null),
                TextColumn::make('operator.name')->label('Operator')
                    ->hidden(fn (): bool => OperatorContext::inPanel()),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state): string => TransportRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        TransportRequest::REQUESTED => 'warning',
                        TransportRequest::QUOTED => 'info',
                        TransportRequest::CANCELLED => 'gray',
                        default => 'success',
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(TransportRequest::STATUSES),
                SelectFilter::make('kind')->options(TransportRequest::KINDS),
            ])
            ->recordActions([
                Action::make('quote')
                    ->label(fn (TransportRequest $record): string => $record->status === TransportRequest::QUOTED ? 'Quote again' : 'Quote')
                    ->icon('heroicon-o-currency-dollar')
                    ->visible(fn (TransportRequest $record): bool => $canBook() && in_array($record->status, TransportRequest::OPEN, true))
                    ->modalDescription('The asker is put on the notice queue with the price, and their page shows it.')
                    ->schema([
                        TextInput::make('amount')->label('Price')->prefix('MVR')->numeric()->integer()->minValue(1)->required(),
                        Textarea::make('note')->label('What it covers')->maxLength(1000)->rows(2),
                    ])
                    ->action(function (TransportRequest $record, array $data): void {
                        self::attempt(fn () => app(TransportRequests::class)->quote($record, Money::ofMajor((int) $data['amount'], $record->currency), $data['note'] ?? null, auth()->user()), 'Quoted');
                    }),
                // The customer pays Rihla, so money is never recorded in an operator's panel.
                RecordPayment::action(fn (Model $record): bool => ! OperatorContext::inPanel() && $record instanceof TransportRequest && $record->status === TransportRequest::QUOTED),
                Action::make('assign')
                    ->label('Assign to operator')
                    ->icon('heroicon-o-arrow-right-start-on-rectangle')
                    ->color('gray')
                    ->visible(fn (TransportRequest $record): bool => ! OperatorContext::inPanel()
                        && auth()->user()?->can('transport.manage') === true
                        && in_array($record->status, TransportRequest::OPEN, true))
                    ->modalDescription('Their owner quotes it and moves it on in their own panel. The customer still pays Rihla.')
                    ->schema([
                        Select::make('partner_id')->label('Operator')->required()->native(false)
                            ->options(fn (): array => Partner::query()
                                ->where(fn (Builder $q) => $q->where('kind', Partner::KIND_OPERATOR)->orWhere('id', Partner::rihla()?->getKey()))
                                ->orderBy('name')->pluck('name', 'id')->all())
                            ->default(fn (TransportRequest $record): ?int => $record->partner_id),
                    ])
                    ->action(function (TransportRequest $record, array $data): void {
                        $operator = Partner::query()->find($data['partner_id'] ?? null);
                        self::attempt(function () use ($record, $operator): void {
                            if ($operator === null) {
                                throw new DeskRefusal('Choose the operator.');
                            }

                            app(TransportRequests::class)->assign($record, $operator, auth()->user());
                        }, 'Assigned');
                    }),
                Action::make('advance')
                    ->label(fn (TransportRequest $record): string => 'Mark '.strtolower(TransportRequest::STATUSES[$record->nextStep() ?? ''] ?? 'done'))
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('success')
                    ->visible(fn (TransportRequest $record): bool => $canBook() && $record->nextStep() !== null)
                    ->requiresConfirmation()
                    ->action(function (TransportRequest $record): void {
                        self::attempt(fn () => app(TransportRequests::class)->advance($record, auth()->user()), 'Moved on');
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (TransportRequest $record): bool => $canBook() && in_array($record->status, TransportRequest::OPEN, true))
                    ->schema([Textarea::make('reason')->label('Why (the asker sees this)')->required()->maxLength(500)->rows(2)])
                    ->action(function (TransportRequest $record, array $data): void {
                        self::attempt(fn () => app(TransportRequests::class)->cancel($record, (string) $data['reason'], auth()->user()), 'Cancelled');
                    }),
            ])
            ->emptyStateHeading('No cargo or charter requests yet')
            ->emptyStateDescription('They arrive from the "Ask for a price" form on the boats page.');
    }

    private static function attempt(callable $change, string $done): void
    {
        try {
            $change();
            Notification::make()->success()->title($done)->send();
        } catch (DeskRefusal $refusal) {
            Notification::make()->danger()->title($refusal->getMessage())->send();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ManageTransportRequests::route('/')];
    }
}
