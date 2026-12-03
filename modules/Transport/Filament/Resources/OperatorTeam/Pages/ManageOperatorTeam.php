<?php

namespace Modules\Transport\Filament\Resources\OperatorTeam\Pages;

use App\Exceptions\DeskRefusal;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Modules\Transport\Filament\Resources\OperatorTeam\OperatorTeamResource;
use Modules\Transport\Models\OperatorMembership;
use Modules\Transport\Services\OperatorTeam;
use Modules\Transport\Support\OperatorContext;

class ManageOperatorTeam extends ManageRecords
{
    protected static string $resource = OperatorTeamResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label('Add')
                ->icon('heroicon-o-user-plus')
                ->modalDescription('They sign in at /operator. Somebody new is e-mailed a link to set their password.')
                ->schema([
                    TextInput::make('name')->label('Name')->maxLength(120),
                    TextInput::make('email')->label('E-mail')->email()->required()->maxLength(190),
                    Select::make('role')->options(OperatorMembership::ROLES)->required()->default(OperatorMembership::CREW)->native(false)
                        ->helperText('An owner runs the timetable, the team and the money; crew board passengers.'),
                ])
                ->action(function (array $data): void {
                    OperatorTeamResource::attempt(function () use ($data): void {
                        $operator = OperatorContext::current() ?? throw new DeskRefusal('Open your operator first.');
                        app(OperatorTeam::class)->add($operator, (string) ($data['name'] ?? ''), (string) $data['email'], (string) $data['role'], auth()->user());
                    }, $data['email'].' can now sign in');
                }),
        ];
    }
}
