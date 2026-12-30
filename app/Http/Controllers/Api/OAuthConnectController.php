<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OAuthToken;
use App\Services\GoogleCalendarOAuthService;
use App\Services\MicrosoftOAuthService;
use App\Services\MicrosoftSubscriptionService;
use App\Services\ZoomOAuthService;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OAuthConnectController extends Controller
{
    public function __construct(
        protected GoogleCalendarOAuthService $google,
        protected MicrosoftOAuthService $microsoft,
        protected MicrosoftSubscriptionService $microsoftSubscription,
        protected ZoomOAuthService $zoom,
    ) {}

    /**
     * PRD Section 113 — starts the connect flow for the CURRENT user.
     * Our API is Bearer-token authenticated, but the callback below is
     * a plain browser redirect (no Authorization header reaches it) —
     * 'state' is how the callback learns WHICH user/connection this
     * belongs to. Stored server-side (cache, 10-min TTL, random+
     * unguessable) rather than putting user_id directly in the URL, so
     * a tampered state value can't be pointed at a different account.
     */
    public function connectGoogle(Request $request)
    {
        $user = $request->user();
        $state = Str::random(40);

        Cache::put("oauth_state:{$state}", [
            'user_id' => $user->id,
            'connection' => $user->getConnectionName(),
        ], now()->addMinutes(10));

        return response()->json(['auth_url' => $this->google->buildAuthUrl($state)]);
    }

    /**
     * Public route — Google redirects the browser here directly, no
     * Bearer token available. Identity comes entirely from 'state'.
     */
    public function googleCallback(Request $request)
    {
        $frontendUrl = config('services.frontend_url');
        $code = $request->query('code');
        $state = $request->query('state');
        $error = $request->query('error');

        if ($error) {
            Log::info('Google OAuth: user denied or cancelled', ['error' => $error]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=denied");
        }

        if (!$code || !$state) {
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=malformed");
        }

        $stateData = Cache::pull("oauth_state:{$state}"); // pull = get + forget, single-use

        if (!$stateData) {
            Log::warning('Google OAuth callback: unknown or expired state', ['state' => $state]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=expired");
        }

        try {
            $tokens = $this->google->exchangeCodeForTokens($code);
        } catch (\RuntimeException $e) {
            Log::error('Google OAuth token exchange failed', ['message' => $e->getMessage()]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=exchange_failed");
        }

        // Google lets the user untick individual permissions on the consent screen. If any
        // permission LeanTal needs is missing, do not store a half-working connection.
        $granted = preg_split('/\s+/', trim((string) ($tokens['scope'] ?? ''))) ?: [];
        $required = [
            'https://www.googleapis.com/auth/calendar.events',
            'https://www.googleapis.com/auth/gmail.send',
        ];
        if (array_diff($required, $granted)) {
            Log::info('Google OAuth: required permissions missing', ['missing' => array_values(array_diff($required, $granted))]);
            try {
                $this->google->revokeToken($tokens['refresh_token'] ?? $tokens['access_token']);
            } catch (\Throwable $e) {
                Log::warning('Google OAuth: revoke after partial consent failed', ['message' => $e->getMessage()]);
            }
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=missing_permissions");
        }

        $connection = $stateData['connection'];

        $providerEmail = null;
        try {
            $providerEmail = $this->google->getUserEmail($tokens['access_token']);
        } catch (\RuntimeException $e) {
            Log::warning('Failed to fetch connected Google account email', ['message' => $e->getMessage()]);
        }

        $token = OAuthToken::on($connection)->updateOrCreate(
            ['user_id' => $stateData['user_id'], 'provider' => 'google'],
            [
                'provider_email' => $providerEmail,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? null,
                'scope' => $tokens['scope'] ?? null,
                'connected_at' => now(),
                'expires_at' => now()->addSeconds($tokens['expires_in'] ?? 3600),
                'disconnected_at' => null,
            ]
        );

        // PRD Section 65 — "Emily connected Gmail"
        $connectedUser = \App\Models\User::on($connection)->find($stateData['user_id']);
        if ($connectedUser) {
            ActivityLogger::log($connection, $connectedUser->company_id, $connectedUser->id, 'integration.connected', 'integration', (string) ($token->id ?? $connectedUser->id), [
                'provider' => 'google',
                'provider_label' => 'Gmail',
                'provider_email' => $providerEmail,
            ]);
        }

        return redirect("{$frontendUrl}/settings?tab=integrations&connected=true&provider=google");
    }

    /**
     * PRD Section 54 — Outlook/Microsoft 365 connect, same state-token
     * pattern as connectGoogle().
     */
    public function connectMicrosoft(Request $request)
    {
        // Disabled for now (MICROSOFT/ZOOM switch in config/services.php). The code below is kept so it can be switched back on.
        if (!config('services.microsoft.enabled')) {
            return response()->json(['message' => 'Microsoft integration is not available.'], 404);
        }

        $user = $request->user();
        $state = Str::random(40);

        Cache::put("oauth_state:{$state}", [
            'user_id' => $user->id,
            'connection' => $user->getConnectionName(),
        ], now()->addMinutes(10));

        return response()->json(['auth_url' => $this->microsoft->buildAuthUrl($state)]);
    }

    public function microsoftCallback(Request $request)
    {
        // Disabled for now (see config/services.php). The code below is kept so it can be switched back on.
        if (!config('services.microsoft.enabled')) {
            return redirect(config('services.frontend_url')."/settings?tab=integrations&connected=false&reason=unavailable");
        }

        $frontendUrl = config('services.frontend_url');
        $code = $request->query('code');
        $state = $request->query('state');
        $error = $request->query('error');

        if ($error) {
            Log::info('Microsoft OAuth: user denied or cancelled', ['error' => $error]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=denied");
        }

        if (!$code || !$state) {
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=malformed");
        }

        $stateData = Cache::pull("oauth_state:{$state}");

        if (!$stateData) {
            Log::warning('Microsoft OAuth callback: unknown or expired state', ['state' => $state]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=expired");
        }

        try {
            $tokens = $this->microsoft->exchangeCodeForTokens($code);
        } catch (\RuntimeException $e) {
            Log::error('Microsoft OAuth token exchange failed', ['message' => $e->getMessage()]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=exchange_failed");
        }

        $connection = $stateData['connection'];

        $providerEmail = null;
        try {
            $providerEmail = $this->microsoft->getUserEmail($tokens['access_token']);
        } catch (\RuntimeException $e) {
            Log::warning('Failed to fetch connected Microsoft account email', ['message' => $e->getMessage()]);
        }

        $token = OAuthToken::on($connection)->updateOrCreate(
            ['user_id' => $stateData['user_id'], 'provider' => 'microsoft'],
            [
                'provider_email' => $providerEmail,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? null,
                'scope' => $tokens['scope'] ?? null,
                'connected_at' => now(),
                'expires_at' => now()->addSeconds($tokens['expires_in'] ?? 3600),
                'disconnected_at' => null,
            ]
        );

        try {
            $this->microsoftSubscription->registerSubscription($token, $connection);
        } catch (\RuntimeException $e) {
            Log::warning('Microsoft subscription registration failed on connect', ['message' => $e->getMessage()]);
        }

        // PRD Section 65 — "Emily connected Gmail"
        $connectedUser = \App\Models\User::on($connection)->find($stateData['user_id']);
        if ($connectedUser) {
            ActivityLogger::log($connection, $connectedUser->company_id, $connectedUser->id, 'integration.connected', 'integration', (string) ($token->id ?? $connectedUser->id), [
                'provider' => 'microsoft',
                'provider_label' => 'Outlook',
                'provider_email' => $providerEmail,
            ]);
        }

        return redirect("{$frontendUrl}/settings?tab=integrations&connected=true&provider=microsoft");
    }

    /** Zoom connect — same state-token pattern as Google/Microsoft. */
    public function connectZoom(Request $request)
    {
        // Disabled for now (MICROSOFT/ZOOM switch in config/services.php). The code below is kept so it can be switched back on.
        if (!config('services.zoom.enabled')) {
            return response()->json(['message' => 'Zoom integration is not available.'], 404);
        }

        if (!$this->zoom->isConfigured()) {
            return response()->json(['message' => 'Zoom is not set up on this server yet.'], 503);
        }

        $user = $request->user();
        $state = Str::random(40);

        Cache::put("oauth_state:{$state}", [
            'user_id' => $user->id,
            'connection' => $user->getConnectionName(),
        ], now()->addMinutes(10));

        return response()->json(['auth_url' => $this->zoom->buildAuthUrl($state)]);
    }

    public function zoomCallback(Request $request)
    {
        // Disabled for now (see config/services.php). The code below is kept so it can be switched back on.
        if (!config('services.zoom.enabled')) {
            return redirect(config('services.frontend_url')."/settings?tab=integrations&connected=false&reason=unavailable");
        }

        $frontendUrl = config('services.frontend_url');
        $code = $request->query('code');
        $state = $request->query('state');

        if ($request->query('error')) {
            Log::info('Zoom OAuth: user denied or cancelled', ['error' => $request->query('error')]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=denied");
        }

        if (!$code || !$state) {
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=malformed");
        }

        $stateData = Cache::pull("oauth_state:{$state}");

        if (!$stateData) {
            Log::warning('Zoom OAuth callback: unknown or expired state', ['state' => $state]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=expired");
        }

        try {
            $tokens = $this->zoom->exchangeCodeForTokens($code);
        } catch (\RuntimeException $e) {
            Log::error('Zoom OAuth token exchange failed', ['message' => $e->getMessage()]);
            return redirect("{$frontendUrl}/settings?tab=integrations&connected=false&reason=exchange_failed");
        }

        $connection = $stateData['connection'];

        $providerEmail = null;
        try {
            $providerEmail = $this->zoom->getUserEmail($tokens['access_token']);
        } catch (\RuntimeException $e) {
            Log::warning('Failed to fetch connected Zoom account email', ['message' => $e->getMessage()]);
        }

        $token = OAuthToken::on($connection)->updateOrCreate(
            ['user_id' => $stateData['user_id'], 'provider' => 'zoom'],
            [
                'provider_email' => $providerEmail,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? null,
                'scope' => $tokens['scope'] ?? null,
                'connected_at' => now(),
                'expires_at' => now()->addSeconds($tokens['expires_in'] ?? 3600),
                'disconnected_at' => null,
            ]
        );

        $connectedUser = \App\Models\User::on($connection)->find($stateData['user_id']);
        if ($connectedUser) {
            ActivityLogger::log($connection, $connectedUser->company_id, $connectedUser->id, 'integration.connected', 'integration', (string) ($token->id ?? $connectedUser->id), [
                'provider' => 'zoom',
                'provider_label' => 'Zoom',
                'provider_email' => $providerEmail,
            ]);
        }

        return redirect("{$frontendUrl}/settings?tab=integrations&connected=true&provider=zoom");
    }
}
