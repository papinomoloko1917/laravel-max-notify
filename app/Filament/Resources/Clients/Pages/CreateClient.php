<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Client> */
class CreateClient extends CreateRecord
{
    protected static string $resource = ClientResource::class;
}
