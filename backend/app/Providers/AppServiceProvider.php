<?php

namespace App\Providers;

use App\Contracts\AssistantModel;
use App\Models\Center;
use App\Models\User;
use App\Services\Assistant\DisabledAssistantModel;
use App\Services\Assistant\GeminiAssistantModel;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AssistantModel::class, function ($app): AssistantModel {
            return match (config('services.assistant.provider', 'disabled')) {
                'gemini' => $app->make(GeminiAssistantModel::class),
                'disabled' => $app->make(DisabledAssistantModel::class),
                default => throw new \InvalidArgumentException('Unsupported assistant provider.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Public assistant limits are keyed per center and per visitor, not
        // per route signature alone. Behind the Next.js rewrite proxy the
        // resolved client IP (trusted X-Forwarded-For, see bootstrap/app.php)
        // separates visitors; an established conversation cookie separates
        // returning visitors who share one NAT/proxy address even further.
        RateLimiter::for('public-assistant', function (Request $request): Limit {
            return Limit::perMinute(10)->by($this->publicAssistantRateLimitKey($request));
        });

        RateLimiter::for('public-assistant-read', function (Request $request): Limit {
            return Limit::perMinute(60)->by($this->publicAssistantRateLimitKey($request));
        });

        // Configure strict password security policy.
        Password::defaults(function () {
            return Password::min(12)
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols()
                ->uncompromised();
        });

        // Configure frontend password reset URL.
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

            return "{$frontendUrl}/reset-password?token=".urlencode($token).'&email='.urlencode($user->email);
        });
    }

    private function publicAssistantRateLimitKey(Request $request): string
    {
        $center = $request->route('center');
        $centerKey = $center instanceof Center
            ? (string) $center->getKey()
            : (is_string($center) && $center !== '' ? $center : 'unknown');

        $visitor = $request->ip() ?? 'unknown-address';

        foreach ($request->cookies->all() as $name => $value) {
            if (is_string($value) && $value !== '' && str_starts_with((string) $name, 'ecole_assistant_')) {
                // Hashing keeps the raw conversation token out of limiter keys/logs.
                $visitor .= '|conversation:'.substr(hash('sha256', $value), 0, 16);
                break;
            }
        }

        return 'public-assistant:'.$centerKey.':'.$visitor;
    }
}
