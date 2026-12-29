<?php

namespace App\Services\DahuaDiscovery;

use App\Models\DahuaDevice;
use App\Services\DahuaConfiguration;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToRetrieveMetadata;
use SensitiveParameter;

final readonly class ConnectionDraft
{
    private const DIRECTORY = 'dahua-drafts';

    private const TTL = 900;

    /** @param array<int,Channel> $channels */
    public function __construct(
        public string $origin,
        #[SensitiveParameter] private string $username,
        #[SensitiveParameter] private string $password,
        public DeviceInfo $info,
        public array $channels,
        public ?int $deviceId,
        private ?string $revision,
        private int $expires,
    ) {}

    public function discovery(): DahuaDeviceDiscovery
    {
        return new DahuaDeviceDiscovery($this->origin, $this->username, $this->password);
    }

    public function createDevice(DahuaConfiguration $configuration, string $name): DahuaDevice
    {
        return $configuration->saveDevice(new DahuaDevice, [
            'name' => $name, 'model' => $this->info->model,
            'firmware_version' => $this->info->firmware,
            'device_type' => strtolower($this->info->type ?? 'unknown'),
            'snapshot_base_url' => $this->origin,
            'snapshot_username' => $this->username,
            'snapshot_password' => $this->password,
            'is_active' => true,
        ]);
    }

    public static function revision(DahuaDevice $device): string
    {
        return hash('sha256', serialize($device->getRawOriginal()));
    }

    public function checkDevice(?DahuaDevice $device): void
    {
        abort_if($this->deviceId !== null && (! $device || self::revision($device) !== $this->revision), 410, 'Устройство изменилось. Подключитесь заново.');
    }

    private static function path(string $id): string
    {
        abort_unless(auth()->check() && preg_match('/\A[a-zA-Z0-9]{48}\z/', $id), 404);

        return self::DIRECTORY . '/' . hash('sha256', auth()->id() . '|' . session()->getId() . '|' . $id);
    }

    public function store(): string
    {
        $id = Str::random(48);
        abort_unless((bool) Storage::disk('local')->put(self::path($id), Crypt::encrypt($this), 'private'), 503);

        return $id;
    }

    public static function read(string $id): self
    {
        $encrypted = Storage::disk('local')->get(self::path($id));
        abort_if($encrypted === null, 410, 'Время подключения истекло. Начните заново.');
        try {
            $draft = Crypt::decrypt($encrypted);
        } catch (DecryptException) {
            abort(410);
        }
        abort_unless($draft instanceof self && $draft->expires > now()->getTimestamp(), 410, 'Время подключения истекло. Начните заново.');

        return $draft;
    }

    public static function forget(string $id): void
    {
        Storage::disk('local')->delete(self::path($id));
    }

    public static function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIRECTORY) as $path) {
            try {
                $modified = $disk->lastModified($path);
            } catch (UnableToRetrieveMetadata $e) {
                if ($disk->exists($path)) {
                    throw $e;
                }

                // A concurrent save or cancellation removed this draft.
                continue;
            }
            if ($modified <= now()->getTimestamp() - self::TTL) {
                $disk->delete($path);
            }
        }
    }

    public static function expiresAt(): int
    {
        return now()->getTimestamp() + self::TTL;
    }
}
