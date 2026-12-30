<?php

namespace App\Http\Controllers;

use App\Filament\Pages\ConnectDevice;
use App\Filament\Resources\Cameras\CameraResource;
use App\Models\Camera;
use App\Models\Client;
use App\Models\DahuaDevice;
use App\Services\DahuaConfiguration;
use App\Services\DahuaDiscovery\ConnectionDraft;
use App\Services\DahuaDiscovery\DahuaDeviceDiscovery;
use App\Services\DahuaDiscovery\DiscoveryStatus;
use App\Services\DahuaNetworkPolicy;
use App\Services\DahuaOrigin;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

final class DahuaSetupController
{
    private function origin(Request $request): string
    {
        $address = trim($request->string('address')->toString());
        if (! str_contains($address, '://')) {
            $address = $request->input('scheme', 'http') . '://' . $address;
        }
        $origin = DahuaOrigin::normalize($address);
        abort_if($origin === null, 422, 'Введите IP-адрес или домен без пути и данных для входа.');
        if ($request->filled('port') && parse_url($address, PHP_URL_PORT) === null) {
            $origin = DahuaOrigin::normalize($origin . ':' . $request->integer('port'));
        }
        abort_if($origin === null, 422, 'Проверьте порт устройства.');

        return $origin;
    }

    public function discover(Request $request): JsonResponse
    {
        abort_unless($request->expectsJson(), 400);
        $request->validate([
            'device' => 'nullable|integer|min:1',
            'address' => 'required_without:device|nullable|string|max:2048',
            'scheme' => 'sometimes|in:http,https',
            'port' => 'nullable|integer|between:1,65535',
            'username' => 'required_without:device|nullable|string|max:255',
            'password' => 'required_without:device|nullable|string|max:255',
        ]);
        $device = $request->filled('device') ? DahuaDevice::findOrFail($request->integer('device')) : null;
        if ($device) {
            $origin = $device->snapshot_base_url;
            $username = (string) $device->snapshot_username;
            $password = (string) $device->snapshot_password;
        } else {
            $origin = $this->origin($request);
            $username = $request->string('username')->toString();
            $password = $request->string('password')->toString();
            $existing = DahuaDevice::where('snapshot_base_url', $origin)->first();
            if ($existing) {
                return response()->json(['message' => 'Это устройство уже подключено.', 'existing' => ConnectDevice::getUrl(['device' => $existing->id])], 409);
            }
        }

        $discovery = new DahuaDeviceDiscovery($origin, $username, $password);
        $info = $discovery->getDeviceInfo();
        if ($info->status !== DiscoveryStatus::Ok) {
            abort(422, $info->status->message());
        }
        $channels = $discovery->getChannels();
        if (in_array($channels->status, [DiscoveryStatus::AuthenticationFailed, DiscoveryStatus::Denied, DiscoveryStatus::Blocked], true)) {
            abort(422, $channels->status->message());
        }
        $existing = Camera::where('snapshot_base_url', $origin)->pluck('channel')->all();
        $slots = [];
        $cards = [];
        foreach ($channels->items as $number => $slot) {
            $added = in_array($number, $existing, true);
            $available = $slot->status !== DiscoveryStatus::Invalid && ! in_array($slot->connection, ['Empty', 'Disable'], true);
            if ($available && ! $added) {
                $slots[$number] = $slot;
            }
            $cards[] = [
                'number' => $number, 'title' => $slot->title ?? 'Камера ' . $number,
                'connected' => $slot->connection === 'Connected',
                'selectable' => $available && ! $added, 'added' => $added,
                'preview' => $available && $slot->connection !== 'Unconnect' && ! $added,
                'message' => $added ? 'Уже добавлена' : $slot->message(),
            ];
        }
        $draft = new ConnectionDraft($origin, $username, $password, $info, $slots, $device?->id,
            $device ? ConnectionDraft::revision($device) : null, ConnectionDraft::expiresAt());

        return response()->json([
            'recipients' => Client::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'draft' => $draft->store(), 'cards' => $cards,
            'name' => $device->name ?? match ($info->type) {
                'IPC' => 'Камера Dahua', 'NVR' => 'Регистратор Dahua', default => 'Устройство Dahua',
            },
            'single' => $info->type === 'IPC' && $info->model === 'DH-IPC-HDW3449HP-AS-PV-0280B-S3' && array_keys($slots) === [1],
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function recipient(Request $request): JsonResponse
    {
        abort_unless($request->expectsJson(), 400);
        ConnectionDraft::read($request->validate(['draft' => 'required|string|size:48'])['draft']);
        $data = $request->validate(['name' => 'required|string|max:255', 'max_chat_id' => 'required|integer'], [
            'name.required' => 'Укажите имя получателя.', 'max_chat_id.integer' => 'Укажите целое число в поле ID чата MAX.',
        ]);
        try {
            $client = DB::transaction(fn () => Client::create($data + ['is_active' => true]));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Этот чат уже есть в списке получателей. Проверьте, включены ли уведомления для него.');
        }

        return response()->json($client->only(['id', 'name']), 201);
    }

    public function preview(Request $request): Response
    {
        $data = $request->validate(['draft' => 'required|string|size:48', 'channel' => 'required|integer|min:1']);
        $id = $data['draft'];
        $draft = ConnectionDraft::read($id);
        $slot = $draft->channels[$data['channel']] ?? null;
        abort_if(! $slot, 404);
        $lock = Cache::lock('dahua:preview:' . hash('sha256', $draft->origin), 2 * (int) config('services.dahua.timeout') + 10);
        abort_unless($lock->get(), 409);
        try {
            $draft = ConnectionDraft::read($id);
            if ($draft->deviceId !== null) {
                $draft->checkDevice(DahuaDevice::find($draft->deviceId));
            }
            $bytes = null;
            $check = $draft->discovery()->snapshotForSlot($slot, function (string $jpeg) use (&$bytes): void {
                $bytes = $jpeg;
            });
            if (in_array($check->status, [DiscoveryStatus::AuthenticationFailed, DiscoveryStatus::Denied], true)) {
                ConnectionDraft::forget($id);
                abort(410, $check->status->message());
            }
            abort_if($bytes === null, 404);

            return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        } finally {
            $lock->release();
        }
    }

    public function cancel(Request $request): Response
    {
        ConnectionDraft::forget($request->validate(['draft' => 'required|string|size:48'])['draft']);

        return response()->noContent();
    }

    public function save(Request $request, DahuaConfiguration $configuration): JsonResponse
    {
        $data = $request->validate([
            'draft' => 'required|string|size:48', 'name' => 'required|string|max:255',
            'cameras' => 'present|array|list|max:1024', 'cameras.*' => 'array:number,name,clients',
            'cameras.*.clients' => 'sometimes|array|list', 'cameras.*.clients.*' => 'required|integer|min:1',
            'notify_from' => 'nullable|required_with:notify_until|date_format:H:i|different:notify_until',
            'notify_until' => 'nullable|required_with:notify_from|date_format:H:i',
            'cameras.*.number' => 'required|integer|min:1|distinct', 'cameras.*.name' => 'required|string|max:255',
        ]);
        $lock = Cache::lock('dahua:save:' . hash('sha256', $data['draft']), 60);
        abort_unless($lock->get(), 409, 'Сохранение уже выполняется.');
        try {
            return $this->persist($data, $configuration);
        } finally {
            $lock->release();
        }
    }

    /** @param array{draft:string,name:string,notify_from?:?string,notify_until?:?string,cameras:list<array{number:int,name:string,clients?:list<int>}>} $data */
    private function persist(array $data, DahuaConfiguration $configuration): JsonResponse
    {
        $draft = ConnectionDraft::read($data['draft']);
        try {
            app(DahuaNetworkPolicy::class)->check($draft->origin);
        } catch (UnexpectedValueException) {
            abort(422, DiscoveryStatus::Blocked->message());
        }
        foreach ($data['cameras'] as $camera) {
            abort_unless(isset($draft->channels[$camera['number']]), 422, 'Проверьте выбранные камеры.');
        }

        $recipients = collect($data['cameras'])->pluck('clients')->flatten()->filter()->unique();
        try {
            [$created,$name] = DB::transaction(function () use ($data, $draft, $configuration, $recipients): array {
                $active = Client::whereKey($recipients->all())->where('is_active', true)->orderBy('id')->sharedLock()->pluck('id');
                abort_if($recipients->diff($active)->isNotEmpty(), 422, 'Получатель удалён или отключён. Обновите список.');
                $device = $draft->deviceId ? DahuaDevice::lockForUpdate()->find($draft->deviceId) : null;
                $draft->checkDevice($device);
                $device ??= $draft->createDevice($configuration, $data['name']);
                $created = [];
                foreach ($data['cameras'] as $camera) {
                    $new = $configuration->saveCamera(new Camera, [
                        'name' => $camera['name'], 'channel' => $camera['number'],
                        'dahua_device_id' => $device->id, 'is_active' => false,
                        'notify_from' => $data['notify_from'] ?? null, 'notify_until' => $data['notify_until'] ?? null,
                    ]);
                    $new->clients()->attach(array_unique($camera['clients'] ?? []));
                    $created[] = $new;
                }

                return [$created, $device->name];
            });
        } catch (ValidationException) {
            abort(409, 'Устройство или камера уже добавлены. Обновите список камер.');
        }
        ConnectionDraft::forget($data['draft']);

        return response()->json(['deviceName' => $name, 'recipientCount' => $recipients->count(), 'created' => array_map(fn (Camera $camera): array => [
            'name' => $camera->name, 'url' => CameraResource::getUrl('view', ['record' => $camera->id]),
        ], $created)]);
    }
}
