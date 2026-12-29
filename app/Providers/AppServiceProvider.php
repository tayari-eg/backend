<?php

namespace App\Providers;

use App\Contracts\PushSender;
use App\Contracts\SmsSender;
use App\Contracts\WhatsAppSender;
use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\UserNotification;
use App\Domains\Accounts\Policies\BusinessProfilePolicy;
use App\Domains\Accounts\Policies\MediaPolicy;
use App\Domains\Accounts\Policies\UserNotificationPolicy;
use App\Domains\Accounts\Policies\UserPolicy;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Orders\Policies\OrderOfferPolicy;
use App\Domains\Orders\Policies\OrderPolicy;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Policies\TayarProfilePolicy;
use App\Http\ClientContext;
use App\Models\User;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Sms\LogSmsSender;
use App\Services\WhatsApp\LogWhatsAppSender;
use App\Services\WhatsApp\MetaCloudWhatsAppSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope is a dev dependency, so it must not be registered outside local.
        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        $this->app->scoped(ClientContext::class, fn (Application $app): ClientContext => ClientContext::fromRequest($app->make('request')));

        $this->app->bind(SmsSender::class, fn (): SmsSender => match (config('tayari.sms.driver')) {
            'log' => new LogSmsSender,
            default => throw new InvalidArgumentException('Unsupported SMS driver ['.config('tayari.sms.driver').'].'),
        });

        $this->app->bind(WhatsAppSender::class, fn (): WhatsAppSender => match (config('tayari.whatsapp.driver')) {
            'log' => new LogWhatsAppSender,
            'meta' => $this->makeMetaCloudWhatsAppSender(),
            default => throw new InvalidArgumentException('Unsupported WhatsApp driver ['.config('tayari.whatsapp.driver').'].'),
        });

        $this->app->bind(PushSender::class, fn (): PushSender => $this->makePushSender());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Gate::define('viewApiDocs', fn (User $user): bool => in_array($user->email, config('scramble.allowed_emails'), true));

        Gate::before(fn (User $user): ?bool => $user->hasRole(StaffRole::SuperAdmin->value) ? true : null);

        Gate::policy(BusinessProfile::class, BusinessProfilePolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(UserNotification::class, UserNotificationPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);
        Gate::policy(TayarProfile::class, TayarProfilePolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(OrderOffer::class, OrderOfferPolicy::class);

        // Admin customer routes never reach staff and staff routes never reach customers (404). Bound here, not in
        // the route file, so the scopes still apply when routes are cached.
        Route::bind('customer', fn (string $value): User => User::query()->customers()->findOrFail($value));
        Route::bind('staff', fn (string $value): User => User::query()->staff()->findOrFail($value));
        Route::bind('tayar', fn (string $value): TayarProfile => TayarProfile::query()->approved()->findOrFail($value));

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        $otpLimits = function (string $name, Request $request): array {
            $decayMinutes = config('tayari.otp.rate_limits.decay_minutes');
            $phone = $this->phoneLimiterKey($request);

            return [
                Limit::perMinutes($decayMinutes, config('tayari.otp.rate_limits.per_phone'))->by("{$name}:phone:{$phone}"),
                Limit::perMinutes($decayMinutes, config('tayari.otp.rate_limits.per_ip'))->by("{$name}:ip:{$request->ip()}"),
            ];
        };

        RateLimiter::for('otp-send', fn (Request $request): array => $otpLimits('otp-send', $request));
        RateLimiter::for('otp-verify', fn (Request $request): array => $otpLimits('otp-verify', $request));

        RateLimiter::for('tayar-location', fn (Request $request): Limit => Limit::perMinute(config('tayari.tayars.location_updates_per_minute'))
            ->by('tayar-location:'.$request->user()->id));

        RateLimiter::for('delivery-codes', fn (Request $request): Limit => Limit::perMinute(config('tayari.tracking.code_requests_per_minute'))->by('delivery-codes:'.$request->user()->id));

        RateLimiter::for('order-messages', fn (Request $request): Limit => Limit::perMinute(config('tayari.chat.messages_per_minute'))->by('order-messages:'.$request->user()->id));

        RateLimiter::for('tracking', fn (Request $request): Limit => Limit::perMinute(config('tayari.tracking.requests_per_minute'))
            ->by('tracking:'.$request->ip()));

        // Per order, so nobody can flood one receiver with SMS.
        RateLimiter::for('tracking-resend-codes', fn (Request $request): Limit => Limit::perHour(config('tayari.tracking.resend_codes_per_hour'))
            ->by('tracking-resend-codes:'.$request->route('trackingToken')));

        // Per order code as well, so the four digits can't be tried one by one from many addresses.
        RateLimiter::for('tracking-lookup', function (Request $request): array {
            $limits = [Limit::perMinute(config('tayari.tracking.lookup_requests_per_minute'))->by('tracking-lookup:ip:'.$request->ip())];
            $code = Order::normalizeCode($request->input('code'));

            if ($code !== null) {
                $limits[] = Limit::perDay(config('tayari.tracking.lookup_requests_per_code_per_day'))->by('tracking-lookup:code:'.$code);
            }

            return $limits;
        });

        RateLimiter::for('login', function (Request $request): array {
            $phone = $this->phoneLimiterKey($request);

            return [
                Limit::perMinute(config('tayari.auth.login_attempts_per_minute'))->by("login:{$phone}|{$request->ip()}"),
                Limit::perHour(config('tayari.auth.login_attempts_per_phone_per_hour'))->by("login:phone:{$phone}"),
            ];
        });
    }

    private function makeMetaCloudWhatsAppSender(): MetaCloudWhatsAppSender
    {
        $phoneNumberId = config('services.whatsapp.phone_number_id');
        $accessToken = config('services.whatsapp.access_token');

        if (blank($phoneNumberId) || blank($accessToken)) {
            throw new InvalidArgumentException('The meta WhatsApp driver needs WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_ACCESS_TOKEN.');
        }

        return new MetaCloudWhatsAppSender((string) $phoneNumberId, (string) $accessToken, config()->string('services.whatsapp.graph_version'));
    }

    /**
     * Missing or unreadable credentials (local and tests) fall back to logging, so nothing crashes and nothing is sent.
     */
    private function makePushSender(): PushSender
    {
        $path = config('services.firebase.credentials');

        if (blank($path)) {
            return new LogPushSender('FIREBASE_CREDENTIALS is empty');
        }

        if (! is_file($path) || ! is_readable($path)) {
            return new LogPushSender('the FIREBASE_CREDENTIALS file is missing or unreadable');
        }

        $credentials = json_decode((string) file_get_contents($path), true);

        if (! is_array($credentials) || ! isset($credentials['project_id'], $credentials['client_email'], $credentials['private_key'])) {
            return new LogPushSender('the FIREBASE_CREDENTIALS file is not a service account JSON');
        }

        return new FcmPushSender($credentials);
    }

    /**
     * Runs before validation, so the input may be anything (e.g. phone[]=x); only a scalar is ever cast to a string.
     */
    private function phoneLimiterKey(Request $request): string
    {
        $phone = $request->input('phone');

        return PhoneNumber::tryFrom($phone)?->value ?? (is_scalar($phone) ? (string) $phone : '');
    }
}
