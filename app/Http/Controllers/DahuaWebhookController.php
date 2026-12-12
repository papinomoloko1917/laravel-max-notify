<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\IngestionResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DahuaWebhookController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        Request $request,
        CameraEventIngestion $ingestion,
    ): Response {
        $receivedAt = CarbonImmutable::now();
        $username = $request->getUser();

        $password = $request->getPassword();

        $authorization = $request->header('Authorization');
        $authorizationScheme = match (true) {
            $authorization === null => 'none',
            preg_match('/^Basic[ \t]/i', $authorization) === 1 => 'basic',
            default => 'unsupported',
        };

        $rules = [
            'event' => ['required', 'in:ivs'],
            'channel' => ['required', 'integer', 'between:1,2147483647'],
            'rule' => ['required', 'string', 'max:100'],
        ];

        $camera = null;

        if (is_string($authorization)) {
            if (! is_string($username) || ! is_string($password)) {
                Log::warning('Dahua webhook rejected', [
                    'reason' => 'credentials_missing_or_unsupported',
                    'authorization_scheme' => $authorizationScheme,
                ]);

                return $this->unauthorizedResponse();
            }

            $camera = Camera::query()
                ->where('webhook_username', $username)
                ->where('is_active', true)
                ->first();

            $storedPassword = $camera?->webhook_password;

            if (! is_string($storedPassword) || ! Hash::check($password, $storedPassword)) {
                Log::warning('Dahua webhook rejected', [
                    'reason' => 'credentials_invalid',
                    'authorization_scheme' => $authorizationScheme,
                ]);

                return $this->unauthorizedResponse();
            }
        } else {
            $cameraId = filter_var(
                $request->query('camera'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            );
            $token = $request->query('token');

            if ($cameraId !== false && is_string($token)) {
                $camera = Camera::query()
                    ->whereKey($cameraId)
                    ->where('is_active', true)
                    ->first();
            }

            $storedToken = $camera?->webhook_token;

            if (! is_string($token) || ! is_string($storedToken) || ! hash_equals($storedToken, $token)) {
                $hasTokenCredentials = $cameraId !== false || is_string($token);

                Log::warning('Dahua webhook rejected', [
                    'reason' => $hasTokenCredentials ? 'credentials_invalid' : 'credentials_missing_or_unsupported',
                    'authorization_scheme' => $hasTokenCredentials ? 'token' : 'none',
                ]);

                return $this->unauthorizedResponse();
            }
        }

        $validator = Validator::make($request->query(), $rules);

        if ($validator->fails()) {
            Log::warning('Dahua webhook rejected', [
                'reason' => 'query_invalid',
                'invalid_fields' => array_keys($validator->errors()->messages()),
            ]);

            return response('Invalid webhook request', 400)
                ->header('Content-Type', 'text/plain');
        }

        $validated = $validator->validated();

        $source = $camera->eventSources()->where('transport', 'legacy_webhook')->first();
        $result = $source === null ? IngestionResult::Unavailable : $ingestion->ingest(
            $source->id,
            [
                'event_type' => $validated['event'],
                'source_channel' => (int) $validated['channel'],
                'source_rule_code' => $validated['rule'],
            ],
            $receivedAt,
            expectedCameraId: $camera->id,
        );

        if ($result !== IngestionResult::Accepted) {
            [$message, $status] = match ($result) {
                IngestionResult::Invalid, IngestionResult::Conflict => ['Invalid webhook request', 400],
                IngestionResult::Ignored => ['Ignored', 200],
                IngestionResult::Unavailable => ['Snapshot unavailable', 503],
            };

            return response($message, $status)->header('Content-Type', 'text/plain');
        }

        Log::info('Dahua IVS webhook accepted', [
            'camera_id' => $camera->id,
            'camera_name' => $camera->name,
            'event' => $validated['event'],
            'channel' => (int) $validated['channel'],
            'rule' => $validated['rule'],
        ]);

        return response('OK', 200)
            ->header('Content-Type', 'text/plain');
    }

    private function unauthorizedResponse(): Response
    {
        return response('Unauthorized', 401)
            ->header('Content-Type', 'text/plain')
            ->header('WWW-Authenticate', 'Basic realm="max-notify"');
    }
}
