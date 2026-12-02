<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * Peran tidak mass-assignable; hanya diubah bila form mengirimnya (tidak terkunci).
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $role = Arr::pull($data, 'role');

        $record->fill($data);

        if ($role !== null) {
            $record->forceFill(['role' => $role]);
        }

        $record->save();

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
