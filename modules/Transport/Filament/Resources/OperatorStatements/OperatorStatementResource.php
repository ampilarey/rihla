<?php

namespace Modules\Transport\Filament\Resources\OperatorStatements;

use App\Exceptions\DeskRefusal;
use App\Filament\Concerns\AuthorizesThroughCanMethods;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Transport\Filament\Resources\OperatorStatements\Pages\ManageOperatorStatements;
use Modules\Transport\Models\OperatorStatement;
use Modules\Transport\Services\OperatorStatements;
use Modules\Transport\Support\OperatorContext;
use UnitEnum;

/**
 * Operator statements — docs/TRANSPORT_PLAN.md (T5). Rihla's staff issue a
 * month's at once and see every operator's; inside an operator's panel the
 * same screen lists only theirs, read-only.
 */
class OperatorStatementResource extends Resource
{
    use AuthorizesThroughCanMethods;

    protected static ?string $model = OperatorStatement::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Operator statements';

    protected static ?string $modelLabel = 'statement';

    protected static UnitEnum|string|null $navigationGroup = 'Transport';

    protected static ?int $navigationSort = 60;

    public static function getNavigationLabel(): string
    {
        return OperatorContext::inPanel() ? 'Statements' : 'Operator statements';
    }

    public static function canViewAny(): bool
    {
        // An operator's owner reads them; crew do not see the money.
        return auth()->user()?->can(OperatorContext::inPanel() ? 'transport.manage' : 'transport.viewAny') === true;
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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('operator'))
            ->columns([
                TextColumn::make('reference')->searchable(),
                TextColumn::make('operator.name')->label('Operator')->hidden(fn (): bool => OperatorContext::inPanel()),
                TextColumn::make('period_start')->label('Month')->date('F Y')->sortable(),
                TextColumn::make('online_count')->label('Sold online')->alignEnd()
                    ->description(fn (OperatorStatement $record): string => $record->money($record->online_paid_minor)->format()),
                TextColumn::make('commission_minor')->label('Commission')->alignEnd()
                    ->state(fn (OperatorStatement $record): string => $record->money($record->commission_minor)->format()),
                TextColumn::make('payable_minor')->label('Payable to operator')->alignEnd()
                    ->state(fn (OperatorStatement $record): string => $record->money($record->payable_minor)->format()),
                TextColumn::make('desk_count')->label('Sold at their desk')->alignEnd()
                    ->description(fn (OperatorStatement $record): string => $record->money($record->desk_total_minor)->format()),
                TextColumn::make('paid')->label('Paid')->alignEnd()
                    ->state(fn (OperatorStatement $record): string => $record->paid()->format().' of '.$record->money($record->payable_minor)->format())
                    ->description(fn (OperatorStatement $record): ?string => $record->outstanding()->minor > 0 ? 'Outstanding '.$record->outstanding()->format() : null),
                TextColumn::make('pay_state')->label('State')->badge()
                    ->state(fn (OperatorStatement $record): string => $record->payState())
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        'paid' => 'success',
                        'part paid' => 'warning',
                        default => 'danger',
                    }),
            ])
            ->defaultSort('period_start', 'desc')
            ->recordActions([
                self::recordPayout(),
                Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(function (OperatorStatement $record) {
                        $pdf = app(OperatorStatements::class)->pdf($record);

                        return response()->streamDownload(fn () => print ($pdf->output()), $record->reference.'.pdf', ['Content-Type' => 'application/pdf']);
                    }),
            ])
            ->emptyStateHeading('No statements yet')
            ->emptyStateDescription('A month\'s statements are issued once it is over.');
    }

    /**
     * Rihla's staff record a transfer they have already made — follow-ups
     * plan, item 4. Never inside an operator's panel: the operator's owner
     * reads the Paid column and the state, and records nothing.
     */
    private static function recordPayout(): Action
    {
        return Action::make('recordPayout')
            ->label('Record payout')
            ->icon('heroicon-o-banknotes')
            ->visible(fn (OperatorStatement $record): bool => ! OperatorContext::inPanel()
                && auth()->user()?->can('transport.manage') === true
                && $record->outstanding()->minor > 0)
            ->modalDescription(fn (OperatorStatement $record): string => 'Record a transfer already made to '.($record->operator->name ?? 'the operator')
                .'. Outstanding: '.$record->outstanding()->format().'.')
            ->schema(fn (OperatorStatement $record): array => [
                TextInput::make('amount')
                    ->label('Amount sent ('.$record->currency.')')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->required()
                    ->default(fn (): int => intdiv($record->outstanding()->minor, 100)),
                DatePicker::make('paid_on')->label('Sent on')->required()->default(now())->maxDate(now()),
                TextInput::make('reference')->label('Bank reference')->required()->maxLength(100),
            ])
            ->action(function (OperatorStatement $record, array $data, Action $action): void {
                try {
                    app(OperatorStatements::class)->recordPayout(
                        $record,
                        Money::ofMajor((int) $data['amount'], $record->currency),
                        CarbonImmutable::parse($data['paid_on']),
                        (string) $data['reference'],
                        auth()->user(),
                    );
                } catch (DeskRefusal $refusal) {
                    Notification::make()->danger()->title($refusal->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Payout recorded')->send();
            });
    }

    public static function getPages(): array
    {
        return ['index' => ManageOperatorStatements::route('/')];
    }
}
