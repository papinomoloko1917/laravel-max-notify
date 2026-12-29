<?php

namespace App\Services\DahuaDiscovery;

use App\Services\CameraEvents\Images\CameraEventImageValidator;
use App\Services\CameraEvents\Images\DahuaJpegNormalizer;
use App\Services\CameraEvents\Images\VerifiedDahuaJpeg;
use App\Services\DahuaCgi\SnapEvent;
use App\Services\DahuaClient;
use App\Services\DahuaNetworkPolicy;
use App\Services\DahuaOrigin;
use App\Services\LimitedSnapshotStream;
use App\Services\PinnedHttp;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use SensitiveParameter;
use SensitiveParameterValue;
use UnexpectedValueException;

/** Short-lived, single-device session. Never bind as a singleton or store in Livewire. */
final class DahuaDeviceDiscovery
{
    private const STATES = 'api/LogicDeviceManager/getCameraState';

    private const MAX_CHANNEL = 1024;

    private readonly string $origin;

    private readonly SensitiveParameterValue $credentials;

    private ?DiscoveryStatus $halt = null;

    private ?DeviceInfo $identity = null;

    private ?Channels $channels = null;

    public function __construct(
        #[SensitiveParameter] string $origin,
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $password,
    ) {
        $this->origin = DahuaOrigin::normalize($origin) ?? '';
        $this->credentials = new SensitiveParameterValue([$username, $password]);
        if ($this->origin === '') {
            $this->halt = DiscoveryStatus::Blocked;
        } elseif ($username === '' || $password === '' || str_contains($username, ':')
            || preg_match('/[\x00-\x1f\x7f]/', $username . $password)) {
            $this->halt = DiscoveryStatus::AuthenticationFailed;
        }
    }

    public function testConnection(): DiscoveryStatus
    {
        return $this->halt ?? $this->identify()->status;
    }

    private function identify(): DeviceInfo
    {
        if ($this->identity !== null) {
            return $this->identity;
        }
        $reply = $this->fields('magicBox.cgi?action=getDeviceType');
        if ($reply instanceof DiscoveryStatus) {
            return $this->identity = new DeviceInfo($reply);
        }
        $model = $reply['type'] ?? '';
        if (! preg_match('~\A[A-Za-z0-9][A-Za-z0-9._()/ -]{1,95}\z~', $model)) {
            return $this->identity = new DeviceInfo(DiscoveryStatus::Invalid);
        }
        preg_match('/\A(?:DHI?-)?(NVR|IPC)(?=[0-9-]|\z)/', $model, $match);

        $type = $match[1] ?? null;
        $reported = null;
        if ($type !== 'IPC') {
            $reply = $this->fields('magicBox.cgi?action=getDeviceClass');
            if (is_array($reply) && preg_match('/\A[A-Z0-9]{2,16}\z/', $reply['class'] ?? '')) {
                $reported = $reply['class'];
                if ($type !== null && $reported !== $type) {
                    return $this->identity = new DeviceInfo(DiscoveryStatus::Invalid, $model, reportedClass: $reported);
                }
                $type = in_array($reported, ['NVR', 'IPC'], true) ? $reported : null;
            }
        }

        return $this->identity = new DeviceInfo($this->halt ?? DiscoveryStatus::Ok, $model, $type, reportedClass: $reported);
    }

    public function getDeviceInfo(): DeviceInfo
    {
        $device = $this->identify();
        if ($device->status !== DiscoveryStatus::Ok) {
            return $device;
        }
        $software = $this->fields('magicBox.cgi?action=getSoftwareVersion');
        $version = $this->fields('IntervideoManager.cgi?action=getVersion&Name=CGI');
        $firmware = is_array($software) ? ($software['version'] ?? '') : '';
        $cgi = is_array($version) ? ($version['version'] ?? '') : '';
        preg_match('/\A(V?[0-9][0-9A-Za-z.]{1,60})(?:,build:(\d{4}-\d{2}-\d{2}))?\z/', $firmware, $parts);
        $date = $parts[2] ?? null;
        if ($date !== null && ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) substr($date, 0, 4))) {
            $date = null;
        }

        $inputs = $maximum = null;
        if ($device->type === 'NVR') {
            $inputs = $this->countField('devVideoInput.cgi?action=getCollect', 'result');
            $maximum = $this->countField('magicBox.cgi?action=getProductDefinition&name=MaxRemoteInputChannels', 'table.MaxRemoteInputChannels');
        }

        return new DeviceInfo($this->halt ?? DiscoveryStatus::Ok, $device->model, $device->type, $parts[1] ?? null,
            $date, preg_match('/\A\d{1,3}\.\d{1,3}\z/', $cgi) ? $cgi : null, $maximum, $inputs, $device->reportedClass);
    }

    private function countField(string $path, string $key): ?int
    {
        $reply = $this->fields($path);
        $count = is_array($reply) ? ($reply[$key] ?? '') : '';

        return preg_match('/\A\d{1,4}\z/', $count) && (int) $count <= self::MAX_CHANNEL ? (int) $count : null;
    }

    public function getChannels(): Channels
    {
        if ($this->channels !== null) {
            return $this->channels;
        }
        $device = $this->identify();
        if ($device->status !== DiscoveryStatus::Ok) {
            return new Channels($device->status);
        }
        if ($device->type === 'IPC') {
            // Offer input 1 only as a candidate. Do not claim an exhaustive IPC channel list.
            return $this->channels = new Channels(DiscoveryStatus::Unknown, [1 => new Channel(1, null, null, DiscoveryStatus::Unknown)]);
        }
        if ($device->type !== 'NVR') {
            return new Channels(DiscoveryStatus::Unsupported);
        }

        [$stateStatus, $states] = $this->connections();
        $titles = $this->titles();
        $titleStatus = is_array($titles) ? DiscoveryStatus::Ok : $titles;
        $titles = is_array($titles) ? $titles : [];
        $items = [];
        foreach (array_keys($states + $titles) as $number) {
            $state = $states[$number] ?? ($stateStatus === DiscoveryStatus::Ok ? DiscoveryStatus::Unknown : $stateStatus);
            $items[$number] = new Channel($number, $titles[$number] ?? null,
                is_string($state) ? $state : null, is_string($state) ? DiscoveryStatus::Ok : $state);
        }
        ksort($items);

        return $this->channels = new Channels($this->halt ?? ($items === [] ? $stateStatus : DiscoveryStatus::Ok), $items, $titleStatus, $stateStatus);
    }

    /** @return array{DiscoveryStatus, array<int,string|DiscoveryStatus>} */
    private function connections(): array
    {
        $body = $this->read(self::STATES);
        if ($body instanceof DiscoveryStatus) {
            return [$body, []];
        }
        // Keep JSON objects distinct from arrays, including objects with numeric keys.
        $rows = json_decode($body, false, 8)->states ?? null;
        if (! is_array($rows) || count($rows) > self::MAX_CHANNEL) {
            return [DiscoveryStatus::Invalid, []];
        }
        $states = [];
        $status = $rows === [] ? DiscoveryStatus::Unknown : DiscoveryStatus::Ok;
        foreach ($rows as $row) {
            $index = $row->channel ?? null;
            $state = $row->connectionState ?? null;
            if (! is_int($index) || $index < 0 || $index >= self::MAX_CHANNEL) {
                $status = DiscoveryStatus::Invalid;

                continue;
            }
            $number = $index + 1;
            if (isset($states[$number]) || ! is_string($state)) {
                $states[$number] = $status = DiscoveryStatus::Invalid;

                continue;
            }
            $states[$number] = in_array($state, ['Connected', 'Unconnect', 'Empty', 'Disable', 'Connecting', 'UnInited', 'Hibernation'], true)
                ? $state : DiscoveryStatus::Unknown;
        }

        return [$status, $states];
    }

    /** @return array<int,string>|DiscoveryStatus */
    private function titles(): array|DiscoveryStatus
    {
        $reply = $this->fields('configManager.cgi?action=getConfig&name=ChannelTitle');
        if ($reply instanceof DiscoveryStatus) {
            return $reply;
        }
        $titles = [];
        foreach ($reply as $key => $value) {
            if (preg_match('/\Atable\.ChannelTitle\[(0|[1-9]\d{0,3})\]\.Name\z/', (string) $key, $matches)
                && (int) $matches[1] < self::MAX_CHANNEL && substr_count($value, '|') <= 1) {
                // ChannelTitle uses a pipe for a line break (§4.5.6).
                $label = DiscoveryText::label(str_replace('|', ' ', $value));
                if ($label !== null) {
                    $titles[(int) $matches[1] + 1] = $label;
                }
            }
        }

        return $titles ?: DiscoveryStatus::Unknown;
    }

    public function getChannelStatus(int $channel): Channel
    {
        if ($channel < 1 || $channel > self::MAX_CHANNEL) {
            return new Channel($channel, null, null, DiscoveryStatus::Invalid);
        }
        $channels = $this->getChannels();

        return $channels->items[$channel] ?? new Channel($channel, null, null,
            $channels->status === DiscoveryStatus::Ok ? DiscoveryStatus::Unknown : $channels->status);
    }

    /** @param (Closure(string): void)|null $onPreview Receives only a downsized JPEG, never the device payload. */
    public function getChannelSnapshot(int $channel, ?Closure $onPreview = null): SnapshotCheck
    {
        $slot = $this->getChannelStatus($channel);
        if ($this->halt !== null || ! isset($this->channels->items[$channel])) {
            return new SnapshotCheck($this->halt ?? $slot->status, $channel);
        }

        return $this->snapshotForSlot($slot, $onPreview);
    }

    /** @param (Closure(string): void)|null $onPreview Only pass slots from the server-side discovery draft. */
    public function snapshotForSlot(Channel $slot, ?Closure $onPreview = null): SnapshotCheck
    {
        $channel = $slot->number;
        if ($this->halt !== null) {
            return new SnapshotCheck($this->halt, $channel);
        }
        if ($channel < 1 || $channel > self::MAX_CHANNEL || $slot->status === DiscoveryStatus::Invalid) {
            return new SnapshotCheck(DiscoveryStatus::Invalid, $channel);
        }
        if (in_array($slot->connection, ['Empty', 'Disable', 'Unconnect'], true)) {
            return new SnapshotCheck(DiscoveryStatus::SnapshotUnavailable, $channel);
        }
        [$user, $password] = $this->credentials->getValue();
        try {
            // Detect the verified layout on this particular sample. Never change the source profile.
            $jpeg = app(DahuaClient::class)->snapshotResult($this->origin, $user, $password, $channel, DahuaJpegNormalizer::COM_PADDING);
            $preview = $onPreview === null ? null : $this->preview($jpeg);
        } catch (RequestException $e) {
            $this->httpError($e->response->status());

            return new SnapshotCheck($this->halt ?? DiscoveryStatus::SnapshotUnavailable, $channel);
        } catch (ConnectionException|UnexpectedValueException $e) {
            return new SnapshotCheck($this->failure($e), $channel);
        } catch (\RuntimeException) {
            return new SnapshotCheck(DiscoveryStatus::SnapshotUnavailable, $channel);
        }

        if ($preview !== null) {
            $onPreview($preview);
        }

        return new SnapshotCheck(DiscoveryStatus::Ok, $channel, $jpeg->info['width'], $jpeg->info['height'],
            $jpeg->correctionProfile, hash('sha256', $jpeg->original));
    }

    private function preview(#[SensitiveParameter] VerifiedDahuaJpeg $jpeg): string
    {
        ['width' => $width, 'height' => $height] = $jpeg->info;
        $scale = min(1, 320 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $validator = new CameraEventImageValidator;
        $image = $validator->decode($jpeg->bytes, $width, $height, $w * $h);
        $thumb = imagescale($image, $w, $h);
        unset($image);
        ob_start();
        try {
            if (! $thumb || ! imagejpeg($thumb, null, 80)) {
                throw new UnexpectedValueException('snapshot_preview');
            }
            $bytes = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $validator->validate($bytes, output: true);

        return $bytes;
    }

    public function getChannelRules(int $channel): ChannelRules
    {
        $slot = $this->getChannelStatus($channel);
        if ($this->halt !== null || ! isset($this->channels->items[$channel])) {
            return new ChannelRules($this->halt ?? $slot->status);
        }

        // No verified rule listing on either firmware. Never synthesize a hardware RuleID.
        return new ChannelRules(DiscoveryStatus::Unknown);
    }

    public function getAnalyticsCapabilities(): Analytics
    {
        $reply = $this->fields('eventManager.cgi?action=getExposureEvents');
        if ($reply instanceof DiscoveryStatus) {
            return new Analytics($reply);
        }
        $codes = [];
        $recognized = false;
        foreach ($reply as $key => $value) {
            if (preg_match('/\Aevents\[\d{1,4}\]\z/', (string) $key) && preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,80}\z/', $value)) {
                $recognized = true;
                if (in_array($value, [...SnapEvent::CODES, 'SmartMotionHuman', 'SmartMotionVehicle'], true)) {
                    $codes[$value] = $value;
                }
            }
        }

        return new Analytics($recognized ? DiscoveryStatus::Ok : DiscoveryStatus::Unknown, array_values($codes));
    }

    /** @return array<string,string>|DiscoveryStatus */
    private function fields(string $path): array|DiscoveryStatus
    {
        $body = $this->read($path);
        if ($body instanceof DiscoveryStatus) {
            return $body;
        }

        return DiscoveryText::fields($body);
    }

    private function read(string $path): string|DiscoveryStatus
    {
        if ($this->halt !== null) {
            return $this->halt;
        }
        $file = fopen('php://memory', 'w+b');
        if ($file === false) {
            return DiscoveryStatus::Offline;
        }
        $sink = new LimitedSnapshotStream($file, DiscoveryText::MAX_BYTES);
        [$user, $password] = $this->credentials->getValue();
        try {
            $policy = app(DahuaNetworkPolicy::class);
            $policy->check($this->origin, resolve: false);
            $request = PinnedHttp::request($this->origin,
                fn (): string => $policy->check($this->origin) ?? throw new UnexpectedValueException('destination_dns_unavailable'), $sink)
                ->withOptions(['auth' => [$user, $password, 'digest'], 'decode_content' => false, 'on_headers' => fn () => $sink->resetForResponse()])
                ->connectTimeout((int) config('services.dahua.connect_timeout'))
                ->timeout((int) config('services.dahua.timeout'));
            $url = $this->origin . '/cgi-bin/' . $path;
            $response = $path === self::STATES ? $request->post($url, ['uniqueChannels' => [-1]]) : $request->get($url);
            if ($response->status() !== 200) {
                return $this->httpError($response->status());
            }
            $length = $response->header('Content-Length');
            $body = $response->body();
            if (strlen($body) > DiscoveryText::MAX_BYTES || ($length !== '' && (! ctype_digit($length) || (int) $length !== strlen($body)))
                || ! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)) {
                return DiscoveryStatus::Invalid;
            }

            return trim($body) === '' ? DiscoveryStatus::Unknown : $body;
        } catch (RequestException $e) {
            return $this->httpError($e->response->status());
        } catch (ConnectionException|UnexpectedValueException $e) {
            return $this->failure($e);
        } finally {
            $sink->release();
        }
    }

    private function httpError(int $status): DiscoveryStatus
    {
        return match ($status) {
            401 => $this->halt = DiscoveryStatus::AuthenticationFailed,
            403 => $this->halt = DiscoveryStatus::Denied,
            404, 405, 501 => DiscoveryStatus::Unsupported,
            default => DiscoveryStatus::Unknown,
        };
    }

    private function failure(ConnectionException|UnexpectedValueException $error): DiscoveryStatus
    {
        $code = $error->getMessage();
        if (str_starts_with($code, 'dahua_')) {
            return $this->halt = DiscoveryStatus::Blocked;
        }
        if ($code === 'snapshot_byte_limit') {
            return DiscoveryStatus::Invalid;
        }

        return $error instanceof ConnectionException || $code === 'destination_dns_unavailable'
            ? DiscoveryStatus::Offline : DiscoveryStatus::Invalid;
    }
}
