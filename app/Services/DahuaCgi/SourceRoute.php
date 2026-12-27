<?php

namespace App\Services\DahuaCgi;

use App\Models\Camera;
use App\Models\CameraEventSource;
use App\Services\DahuaNetworkPolicy;
use App\Services\DahuaOrigin;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final readonly class SourceRoute
{
    public function __construct(private DahuaNetworkPolicy $network) {}

    /** Identify the configuration that produced an in-flight CGI observation. */
    public static function signature(CameraEventSource $source): string
    {
        $device = $source->dahuaDevice;

        return hash('sha256', serialize([
            array_intersect_key($source->getRawOriginal(), array_flip(['id', 'camera_id', 'dahua_device_id', 'transport', 'source_channel', 'hardware_channel', 'analytics_origin', 'mode', 'is_active', 'hardware_rule_id', 'rule_code', 'event_code', 'action_policy', 'image_layout', 'jpeg_profile'])),
            array_intersect_key($device?->getRawOriginal() ?? [], array_flip(['is_active', 'snapshot_base_url', 'snapshot_username', 'snapshot_password'])),
        ]));
    }

    public static function configuredOrigin(CameraEventSource $source, bool $discoverRule = false): string
    {
        $device = $source->dahuaDevice;
        $origin = DahuaOrigin::normalize($device?->snapshot_base_url);
        if ($source->transport !== 'cgi' || ! $source->is_active || ! $device?->is_active
            || $origin === null || ! filled($device->snapshot_username) || ! filled($device->snapshot_password)
            || ! in_array($source->event_code, SnapEvent::CODES, true) || ! isset(SnapEvent::ACTIONS[$source->action_policy])
            || ! in_array($source->image_layout, ['single', 'ranged'], true) || $source->source_channel < 1
            || $source->hardware_channel === null || (! $discoverRule && $source->hardware_rule_id === null)
            || ($source->relationLoaded('camera') && $source->camera?->id === $source->camera_id && $source->camera->relationLoaded('rules')
                ? ! $source->camera->rules->contains('code', $source->rule_code)
                : ! $source->camera()->whereHas('rules', fn ($query) => $query->where('code', $source->rule_code))->exists())) {
            throw new UnexpectedValueException('cgi_configuration');
        }

        return $origin;
    }

    /** Validate settings without requesting HTTP or resolving a device hostname. */
    public function checkConfiguration(CameraEventSource $source, bool $discoverRule = false): void
    {
        $this->network->check(self::configuredOrigin($source, $discoverRule), resolve: false);
    }

    public function activate(int $sourceId): void
    {
        DB::transaction(function () use ($sourceId): void {
            $cameraId = CameraEventSource::query()->findOrFail($sourceId)->camera_id;
            $camera = Camera::query()->lockForUpdate()->findOrFail($cameraId);
            $source = $camera->eventSources()->lockForUpdate()->findOrFail($sourceId);

            if ($source->transport !== 'legacy_webhook') {
                $source->setRelation('dahuaDevice', $source->dahuaDevice()->sharedLock()->first());
                $this->checkConfiguration($source);
            }

            $camera->eventSources()->where('mode', 'active')->whereKeyNot($sourceId)->update(['mode' => 'disabled']);
            $source->update(['mode' => 'active']);
        });
    }
}
