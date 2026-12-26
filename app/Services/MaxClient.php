<?php

namespace App\Services;

use App\Services\MaxDelivery\MaxApiException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;
use UnexpectedValueException;

class MaxClient
{
    private ?string $identity = null;

    private ?string $key = null;

    public function forDelivery(?string $identity): self
    {
        $client = clone $this;
        $client->identity = $identity ?? 'unbound';
        $client->key = $client->botKey();

        return $client;
    }

    public function __construct(private readonly MaxBotToken $botToken)
    {
        //
    }

    /**
     * @return array{user_id: int, name: string, username: string|null}
     */
    public function inspectBot(#[SensitiveParameter] string $token): array
    {
        $baseUrl = MaxNetworkPolicy::botOrigin();

        $response = $this->request($baseUrl, $token)
            ->get($baseUrl . '/me');

        self::requireSuccess($response);

        $userId = $response->json('user_id');
        $name = $response->json('first_name') ?? $response->json('name');
        $username = $response->json('username');
        $isBot = $response->json('is_bot');

        if (! is_int($userId) || $userId < 1 || ! is_string($name) || $name === '' || $isBot !== true) {
            throw new UnexpectedValueException('MAX did not return valid bot information');
        }

        if ($username !== null && ! is_string($username)) {
            throw new UnexpectedValueException('MAX did not return a valid bot username');
        }

        return [
            'user_id' => $userId,
            'name' => $name,
            'username' => $username,
        ];
    }

    public function createImageUploadUrl(): string
    {
        $baseUrl = MaxNetworkPolicy::botOrigin();

        $token = $this->botToken->get($this->identity, $this->key);

        $response = $this->request($baseUrl, $token)
            ->withQueryParameters([
                'type' => 'image',
            ])
            ->post(
                $baseUrl . '/uploads',
            );

        self::requireSuccess($response);

        $url = $response->json('url');

        if (! is_string($url) || $url === '') {
            throw new UnexpectedValueException('MAX did not return an image upload URL');
        }

        MaxNetworkPolicy::imageOrigin($url);

        return $url;
    }

    public function uploadImage(#[SensitiveParameter] string $uploadUrl, string $imageContents): string
    {
        $origin = MaxNetworkPolicy::imageOrigin($uploadUrl);
        $token = $this->botToken->get($this->identity, $this->key);

        $response = $this->request($origin, $token)
            ->attach(
                'data',
                $imageContents,
                'snapshot.jpg',
            )
            ->post($uploadUrl);

        self::requireSuccess($response);

        $mediaToken = $response->json('photos.0.token');

        if (! is_string($mediaToken) || $mediaToken === '') {
            throw new UnexpectedValueException('MAX did not return a media token for the uploaded image');
        }

        return $mediaToken;
    }

    public function sendImageMessage(
        int $chatId,
        #[SensitiveParameter] string $mediaToken,
        string $text,
    ): string {
        $baseUrl = MaxNetworkPolicy::botOrigin();

        $token = $this->botToken->get($this->identity, $this->key);

        $response = $this->request($baseUrl, $token)
            ->asJson()
            ->withQueryParameters(['chat_id' => $chatId])
            ->post($baseUrl . '/messages', [
                'text' => $text,
                'attachments' => [
                    [
                        'type' => 'image',
                        'payload' => [
                            'token' => $mediaToken,
                        ],
                    ],
                ],
            ]);

        self::requireSuccess($response);

        $messageId = $response->json('message.body.mid');

        if (! is_string($messageId) || $messageId === '') {
            throw new UnexpectedValueException('MAX did not return a message ID');
        }

        return $messageId;
    }

    private static function requireSuccess(Response $response): void
    {
        if ($response->failed()) {
            throw new MaxApiException($response);
        }
        PinnedHttp::requireSuccess($response);
    }

    public function botKey(): string
    {
        return hash_hmac('sha256', $this->botToken->get($this->identity, $this->key), (string) config('app.key'));
    }

    private function request(string $origin, #[SensitiveParameter] string $token): PendingRequest
    {
        if (preg_match('/\A[\x21-\x7e]{1,4096}\z/D', $token) !== 1) {
            throw new UnexpectedValueException('max_token_format');
        }

        if ($origin === MaxNetworkPolicy::BOT_ORIGIN) {
            // Reserve capacity for other callers of the Bot API (30 rps).
            $allowed = Cache::lock('max:window:lock', 3)->get(function () {
                $time = microtime(true);
                $recent = array_filter(Cache::get('max:window', []), fn ($at) => $at > $time - 1.05);
                if (count($recent) >= 25) {
                    return false;
                }

                return Cache::put('max:window', [...array_values($recent), $time], 3);
            });
            if (! $allowed) {
                throw new UnexpectedValueException('max_local_rate_limit');
            }
        }

        return PinnedHttp::request($origin, fn (): string => MaxNetworkPolicy::address($origin))
            ->withOptions(['verify' => MaxNetworkPolicy::tlsVerification($origin)])
            ->acceptJson()
            ->withHeaders(['Authorization' => $token])
            ->connectTimeout((int) config('services.max.connect_timeout'))
            ->timeout((int) config('services.max.timeout'));
    }
}
