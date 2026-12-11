<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\DahuaDevice;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

class DahuaConfiguration
{
    /** @param array<string, mixed> $data */
    public function saveCamera(Camera $camera, #[SensitiveParameter] array $data, string $channelField = 'channel', string $deviceField = 'dahua_device_id', string $webhookField = 'webhook_username'): Camera
    {
        unset($data['snapshot_base_url'], $data['snapshot_username'], $data['snapshot_password']);

        try {
            return DB::transaction(function () use ($camera, $data, $deviceField): Camera {
                $requestedDevice = $data['dahua_device_id'] ?? null;
                $deviceId = filter_var($requestedDevice, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                // Lock the device before updating its linked camera, as in saveDevice().
                $device = $deviceId === false ? null : DahuaDevice::query()->whereKey($deviceId)->lockForUpdate()->first();
                if (($requestedDevice !== null || ! $camera->exists) && $device === null) {
                    throw ValidationException::withMessages([$deviceField => 'Выберите существующее устройство Dahua.']);
                }

                $record = $camera->exists ? Camera::query()->whereKey($camera->getKey())->lockForUpdate()->firstOrFail() : new Camera;
                $record->fill($data);

                if ($device !== null && $record->isDirty('dahua_device_id')) {
                    $legacy = $this->legacyFields($device);
                    if ($record->exists) {
                        // Keep the channel and its mirrored origin atomic. Eloquent's
                        // encrypted dirty check would otherwise decrypt the legacy value.
                        Camera::query()->whereKey($record->getKey())->toBase()->update([
                            ...$record->getDirty(),
                            ...$legacy,
                            'updated_at' => now(),
                        ]);

                        return $record->refresh();
                    }

                    $record->setRawAttributes(array_replace($record->getAttributes(), $legacy));
                }

                $record->save();

                return $record;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains((string) ($exception->errorInfo[2] ?? ''), 'cameras_webhook_username_unique')) {
                throw ValidationException::withMessages([$webhookField => 'Этот логин webhook уже используется.']);
            }

            throw ValidationException::withMessages([$channelField => 'Этот канал уже назначен камере на выбранном устройстве или его старом адресе.']);
        } catch (QueryException) {
            throw new RuntimeException('Не удалось сохранить конфигурацию камеры.');
        }
    }

    /** @param array<string, mixed> $data */
    public function saveDevice(DahuaDevice $device, #[SensitiveParameter] array $data, string $originField = 'snapshot_base_url'): DahuaDevice
    {
        $origin = DahuaOrigin::normalize($data['snapshot_base_url'] ?? null);
        if ($origin === null) {
            throw ValidationException::withMessages([$originField => 'Укажите HTTP(S) адрес устройства без пути, учётных данных и параметров.']);
        }
        $data['snapshot_base_url'] = $origin;
        if (($data['snapshot_password'] ?? null) === null || $data['snapshot_password'] === '') {
            unset($data['snapshot_password']);
        }

        try {
            return DB::transaction(function () use ($device, $data): DahuaDevice {
                $record = $device->exists ? DahuaDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail() : new DahuaDevice;
                $record->fill($data);
                $connectionChanged = $record->isDirty(['snapshot_base_url', 'snapshot_username', 'snapshot_password']);
                $record->save();

                if ($connectionChanged) {
                    Camera::query()->where('dahua_device_id', $record->getKey())->toBase()->update([
                        ...$this->legacyFields($record),
                        'updated_at' => now(),
                    ]);
                }

                return $record;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$originField => 'Адрес уже занят устройством или конфликтует со старой конфигурацией камеры.']);
        } catch (QueryException) {
            throw new RuntimeException('Не удалось сохранить конфигурацию устройства Dahua.');
        }
    }

    public function deleteDevice(DahuaDevice $device): bool
    {
        return DB::transaction(function () use ($device): bool {
            $record = DahuaDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();

            return ! $record->cameras()->exists() && (bool) $record->delete();
        });
    }

    /** @return array{snapshot_base_url: mixed, snapshot_username: mixed, snapshot_password: mixed} */
    private function legacyFields(DahuaDevice $device): array
    {
        return [
            'snapshot_base_url' => $device->getRawOriginal('snapshot_base_url'),
            'snapshot_username' => $device->getRawOriginal('snapshot_username'),
            'snapshot_password' => $device->getRawOriginal('snapshot_password'),
        ];
    }
}
