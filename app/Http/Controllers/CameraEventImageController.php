<?php

namespace App\Http\Controllers;

use App\Models\CameraEventImage;
use App\Models\User;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class CameraEventImageController
{
    public function __invoke(Request $request, string $cameraEvent, string $image, CameraEventImageStore $store): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $user->canAccessPanel(Filament::getPanel('admin')), 403);
        $eventId = filter_var($cameraEvent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $imageId = filter_var($image, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($eventId === false || $imageId === false, 404);
        $record = CameraEventImage::query()->where('camera_event_id', $eventId)->where('validation_status', 'valid')->findOrFail($imageId);

        try {
            $jpeg = $store->read($record);
        } catch (RuntimeException) {
            abort(404);
        }

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
