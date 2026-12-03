<?php

namespace Modules\Transport\Filament\Resources\BoatBookings;

use App\Exceptions\DeskRefusal;
use App\Filament\Actions\RecordPayment;
use App\Filament\Concerns\AuthorizesThroughCanMethods;
use App\Models\Payment;
use App\Services\Payments\Ledger;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Transport\Filament\Resources\BoatBookings\Pages\ManageBoatBookings;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Services\TransportDesk;
use Modules\Transport\Support\OperatorContext;
use UnitEnum;

/**
 * Boat bookings — docs/TRANSPORT_PLAN.md, T1. Made from a sailing (staff)
 * or online (T2); here they are confirmed or cancelled, never edited or
 * deleted.
 */
class BoatBookingResource extends Resource
{
    use AuthorizesThroughCanMethods;

    protected static ?string $model = BoatBooking::class;

    /**
     * Shared with the operator panel (T5), which scopes by OperatorContext
     * below rather than by Filament's tenant relation: a sailing or a
     * booking reaches its operator through its route.
     */
    protected static bool $isScopedToTenant = false;

    /** @return Builder<Model> */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $id = OperatorContext::id();

        if ($id !== null) {
            $query->whereHas('sailing.route', fn (Builder $route) => $route->where('partner_id', $id));
        } elseif (OperatorContext::inPanel()) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    protected static ?string $navigationLabel = 'Boat bookings';

    protected static ?string $modelLabel = 'boat booking';

    protected static UnitEnum|string|null $navigationGroup = 'Transport';

    protected static ?int $navigationSort = 0;

    /** Cancelled bookings Rihla still holds money for, in this panel's scope. */
    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $owed = BoatBooking::whereRefundOwed(static::getEloquentQuery())->count();

        return $owed > 0 ? (string) $owed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Refund owed';
    }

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

    public static function table(Table $table): Table
    {
        $canBook = fn (): bool => auth()->user()?->can('transport.book') === true;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['sailing.route.origin', 'sailing.route.destination', 'tickets']))
            ->columns([
                TextColumn::make('reference')->searchable(),
                TextColumn::make('sailing')->label('Sailing')
                    ->state(fn (BoatBooking $record): string => $record->sailing->route->label().', '.$record->sailing->departs_at->format('D j M H:i')),
                TextColumn::make('contact_name')->label('Booked by')->description(fn (BoatBooking $record): string => $record->contact_phone)->searchable(),
                TextColumn::make('passengers')->label('Passengers')
                    ->state(fn (BoatBooking $record): string => $record->tickets->pluck('full_name')->join(', '))->wrap(),
                TextColumn::make('total_minor')->label('Total')->alignEnd()
                    ->state(fn (BoatBooking $record): string => (string) $record->total())
                    ->description(fn (BoatBooking $record): ?string => match (true) {
                        $record->refundOwed()->minor > 0 => 'Refund owed '.$record->refundOwed(),
                        $record->holdsSeats() && $record->paid_minor > 0 => 'Owed '.$record->owed(),
                        default => null,
                    }),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state): string => BoatBooking::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        BoatBooking::CONFIRMED => 'success',
                        BoatBooking::HELD => 'warning',
                        default => 'gray',
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(BoatBooking::STATUSES),
                Filter::make('refund_owed')->label('Refund owed')->toggle()
                    ->query(fn (Builder $query): Builder => BoatBooking::whereRefundOwed($query)),
            ])
            ->recordActions([
                RecordPayment::action(fn (Model $record): bool => $record instanceof BoatBooking && $record->holdsSeats() && $record->owed()->minor > 0),
                Action::make('confirm')
                    ->label('Confirm')
                    ->icon('heroicon-o-check')
                    ->visible(fn (BoatBooking $record): bool => $record->status === BoatBooking::HELD && $canBook())
                    ->requiresConfirmation()
                    ->modalDescription('Paid at the counter, or trusted to pay: the seats stop expiring.')
                    ->action(fn (BoatBooking $record) => self::attempt(fn () => app(TransportDesk::class)->confirm($record), 'Confirmed')),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (BoatBooking $record): bool => $record->holdsSeats() && $canBook())
                    ->requiresConfirmation()
                    ->modalDescription('The seats go back on sale.')
                    ->action(fn (BoatBooking $record) => self::attempt(fn () => app(TransportDesk::class)->cancel($record), 'Cancelled')),
                self::refundAction(),
            ])
            ->emptyStateHeading('No boat bookings yet');
    }

    /**
     * Give back what a cancelled booking paid: a refund through the Ledger
     * against each received payment, for whatever of it is left. The Ledger
     * re-derives `paid_minor`, so the booking leaves "Refund owed" by itself
     * and stays cancelled. The permission is the payments screen's own; an
     * operator never holds Rihla's money, so their panel has no such button.
     */
    private static function refundAction(): Action
    {
        return Action::make('refund')
            ->label('Refund')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (BoatBooking $record): bool => $record->refundOwed()->minor > 0
                && ! OperatorContext::inPanel()
                && auth()->user()?->can('payment.refund') === true)
            ->schema([Textarea::make('reason')->label('Why')->required()->rows(2)->default('Sailing cancelled')])
            ->modalDescription(fn (BoatBooking $record): string => 'Records a refund of '.$record->refundOwed().' against the payments received. Pay it back the way it came in.')
            ->action(function (BoatBooking $record, array $data): void {
                $ledger = app(Ledger::class);

                try {
                    $record->payments()
                        ->where('status', Payment::SUCCEEDED)
                        ->whereNull('refund_of_id')
                        ->get()
                        ->each(function (Payment $payment) use ($ledger, $data): void {
                            $left = $payment->amount_minor + (int) $payment->refunds()->where('status', Payment::SUCCEEDED)->sum('amount_minor');

                            if ($left > 0) {
                                $ledger->refund($payment, Money::ofMinor($left, $payment->currency), (string) $data['reason']);
                            }
                        });
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Not refunded')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Refund recorded')->send();
            });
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
        return ['index' => ManageBoatBookings::route('/')];
    }
}
