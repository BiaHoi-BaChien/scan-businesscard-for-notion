<?php

namespace App\Providers;

use App\Services\PendingCardPhotos;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            // Capture at login, before the first protected request can occur.
            session()->put(
                'password_hash_'.$event->guard,
                Auth::guard($event->guard)->hashPasswordForCookie($event->user->getAuthPassword())
            );
        });

        Event::listen([Logout::class, CurrentDeviceLogout::class], function (): void {
            // Both events run before the session is flushed. Cleanup must never prevent logout.
            rescue(fn () => app(PendingCardPhotos::class)->discard(session('analysis_submission_id')));
        });

        RateLimiter::for('login', function (Request $request) {
            $username = Str::lower(trim((string) $request->input('username')));

            return [
                Limit::perMinute(5)->by($username.'|'.$request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('passkeyLogin', function (Request $request) {
            $username = Str::lower(trim((string) $request->input('username')));

            return [
                Limit::perMinute(5)->by($username.'|'.$request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('passkeyRegistration', function (Request $request) {
            $userId = (string) $request->user()?->getAuthIdentifier();

            return [
                Limit::perMinute(5)->by($userId.'|'.$request->ip()),
                Limit::perMinute(10)->by($userId),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('cardAnalysis', function (Request $request) {
            $userId = (string) $request->user()?->getAuthIdentifier();

            return [
                Limit::perMinute(3)->by('user-minute|'.$userId),
                Limit::perHour(30)->by('user-hour|'.$userId),
                Limit::perMinute(10)->by('ip-minute|'.$request->ip()),
                Limit::perHour(60)->by('ip-hour|'.$request->ip()),
            ];
        });

        RateLimiter::for('notionPageCreation', function (Request $request) {
            $userId = (string) $request->user()?->getAuthIdentifier();

            return [
                Limit::perMinute(5)->by('user-minute|'.$userId),
                Limit::perHour(30)->by('user-hour|'.$userId),
                Limit::perMinute(15)->by('ip-minute|'.$request->ip()),
                Limit::perHour(60)->by('ip-hour|'.$request->ip()),
            ];
        });

        $appUrl = config('app.url');

        if (is_string($appUrl) && $appUrl !== '') {
            $forcedRootUrl = rtrim($appUrl, '/');
            $appPath = parse_url($appUrl, PHP_URL_PATH);

            if (is_string($appPath) && trim($appPath, '/') !== '') {
                URL::forceRootUrl($forcedRootUrl);
            } elseif ($this->app->bound('request')) {
                $requestBaseUrl = request()->getBaseUrl();

                if (is_string($requestBaseUrl) && trim($requestBaseUrl, '/') !== '') {
                    $forcedRootUrl .= '/'.trim($requestBaseUrl, '/');
                }

                URL::forceRootUrl($forcedRootUrl);
            } else {
                URL::forceRootUrl($forcedRootUrl);
            }

            if ($scheme = parse_url($appUrl, PHP_URL_SCHEME)) {
                URL::forceScheme($scheme);
            }
        }
    }
}
