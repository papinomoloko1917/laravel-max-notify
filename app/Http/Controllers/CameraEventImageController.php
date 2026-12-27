<?php

namespace App\Http\Controllers;

use App\Models\CameraEventImage;
use App\Models\User;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use App\Services\CameraEvents\Images\CameraEventImageValidator;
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
            if ($request->boolean('thumbnail')) {
                abort_unless($record->selected_for_max, 404);
                $validator = new CameraEventImageValidator;
                $info = $validator->inspect($jpeg, output: true);
                $image = $validator->decode($jpeg, $info['width'], $info['height']);
                $scale = min(1, 160 / $info['width'], 160 / $info['height']);
                $thumb = imagescale($image, max(1, (int) ($info['width'] * $scale)), max(1, (int) ($info['height'] * $scale)));
                abort_if(! $thumb, 404);
                ob_start();
                try {
                    abort_unless(imagejpeg($thumb, null, 78), 404);
                    $jpeg = (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            }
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
