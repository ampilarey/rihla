<?php

namespace Modules\Transport\Filament\Resources\OperatorTeam;

use App\Exceptions\DeskRefusal;
use App\Filament\Concerns\AuthorizesThroughCanMethods;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Transport\Filament\Resources\OperatorTeam\Pages\ManageOperatorTeam;
use Modules\Transport\Models\OperatorMembership;
use Modules\Transport\Services\OperatorTeam;
use Modules\Transport\Support\OperatorContext;
use UnitEnum;

/**
 * An operator's own team — follow-ups plan, item 8a. Inside the operator
 * panel only: its owners add people, change a role and take someone off,
 * and the last owner can be neither demoted nor removed. Rihla's staff make
 * a first owner from the statements page ("Give access").
 */
class OperatorTeamResource extends Resource
{
    use AuthorizesThroughCanMethods;

    protected static ?string $model = OperatorMembership::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationLabel = 'Team';

    protected static ?string $modelLabel = 'team member';

    protected static ?string $slug = 'team';

    protected static UnitEnum|string|null $navigationGroup = 'Transport';

    protected static ?int $navigationSort = 70;

    /** Owners only, and never outside an operator's panel. */
    public static function canViewAny(): bool
    {
        return OperatorContext::id() !== null && auth()->user()?->can('transport.manage') === true;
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

        return $id !== null ? $query->where('partner_id', $id) : $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label('Name')
                    ->description(fn (OperatorMembership $record): ?string => $record->user?->email),
                TextColumn::make('role')->badge()
                    ->formatStateUsing(fn (string $state): string => OperatorMembership::ROLES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === OperatorMembership::OWNER ? 'success' : 'gray'),
                TextColumn::make('accepted_at')->label('Since')->date('j M Y'),
            ])
            ->defaultSort('id')
            ->recordActions([
                Action::make('role')
                    ->label('Change role')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->schema([
                        Select::make('role')->options(OperatorMembership::ROLES)->required()->native(false)
                            ->default(fn (OperatorMembership $record): string => $record->role)
                            ->helperText('An owner runs the timetable, the team and the money; crew board passengers.'),
                    ])
                    ->action(fn (OperatorMembership $record, array $data) => self::attempt(
                        fn () => app(OperatorTeam::class)->changeRole($record, (string) $data['role']),
                        'Role changed',
                    )),
                Action::make('remove')
                    ->label('Remove')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('They can no longer sign in to this panel. Their account is kept.')
                    ->action(fn (OperatorMembership $record) => self::attempt(
                        fn () => app(OperatorTeam::class)->remove($record),
                        'Removed',
                    )),
            ])
            ->emptyStateHeading('Nobody on the team yet');
    }

    public static function attempt(callable $change, string $done): void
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
        return ['index' => ManageOperatorTeam::route('/')];
    }
}
