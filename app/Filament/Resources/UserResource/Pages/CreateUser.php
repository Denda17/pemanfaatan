<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Peran tidak mass-assignable; ditetapkan eksplisit dari form admin.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $role = Arr::pull($data, 'role');

        $user = new User($data);

        if ($role !== null) {
            $user->forceFill(['role' => $role]);
        }

        $user->save();

        return $user;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
