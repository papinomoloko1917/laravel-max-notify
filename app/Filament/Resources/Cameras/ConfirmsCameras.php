<?php

namespace App\Filament\Resources\Cameras;

use Livewire\Attributes\Locked;

trait ConfirmsCameras
{
    /** @var array{ids:list<int>,stamp:string,operation:string,all:bool}|array{} */
    #[Locked]
    public array $cameraSelection = [];
}
