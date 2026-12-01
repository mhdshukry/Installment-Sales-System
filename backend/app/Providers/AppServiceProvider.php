<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Stricter login rate limiting with progressive delays
        RateLimiter::for('login', function (Request $request) {
            return [
                // Global IP limit: 5 attempts per minute (was 10)
                Limit::perMinute(5)->by($request->ip())->response(function () {
                    return response()->json([
                        'message' => 'Too many login attempts from this IP. Please try again in 1 minute.',
                        'retry_after' => 60,
                    ], 429);
                }),
                // Per email+IP limit: 3 attempts per minute (was 5)
                Limit::perMinute(3)->by(strtolower((string) $request->input('email')).'|'.$request->ip())->response(function () {
                    return response()->json([
                        'message' => 'Too many login attempts for this account. Please try again in 1 minute.',
                        'retry_after' => 60,
                    ], 429);
                }),
                // Daily limit: 20 attempts per day per IP
                Limit::perDay(20)->by($request->ip())->response(function () {
                    return response()->json([
                        'message' => 'Daily login attempt limit exceeded. Please try again tomorrow.',
                        'retry_after' => 86400,
                    ], 429);
                }),
            ];
        });

        // API rate limiting: 120 requests per minute per authenticated user
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip())->response(function () {
            return response()->json([
                'message' => 'API rate limit exceeded. Please slow down your requests.',
                'retry_after' => 60,
            ], 429);
        }));

        // Stricter rate limiting for sensitive endpoints
        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perHour(3)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Too many password reset requests. Please try again in 1 hour.',
                    'retry_after' => 3600,
                ], 429);
            });
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perHour(5)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Too many registration attempts. Please try again in 1 hour.',
                    'retry_after' => 3600,
                ], 429);
            });
        });
    }
}
