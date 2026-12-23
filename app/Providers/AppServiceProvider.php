<?php

namespace App\Providers;

use App\Broadcasting\ReverbBroadcaster;
use App\Enums\Edition;
use App\Http\Middleware\StartSession;
use App\Models\ApiToken;
use App\Models\Application;
use App\Models\DatabaseReplica;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\SqliteDatabase;
use App\Services\Address\EnvironmentFile;
use App\Services\Ai\ModelSource;
use App\Services\Ai\NoCoresmithAi;
use App\Services\Ai\OwnProviderFirst;
use App\Services\Ai\PinnedRequests;
use App\Services\Ai\TeamModelSource;
use App\Services\Billing\TeamBilling;
use App\Services\Cloud\Contracts\CloudApiFactory;
use App\Services\Cloud\HttpCloudApiFactory;
use App\Services\Database\CoresmithDatabase;
use App\Services\Dns\DnsResolver;
use App\Services\Dns\NativeDnsResolver;
use App\Services\Install\NativeProcessHandOff;
use App\Services\Install\ProcessHandOff;
use App\Services\Mail\MailManager;
use App\Services\Panel\AiPresenter;
use App\Services\Panel\QueueHeartbeat;
use App\Services\Runtime\StoredReleases;
use App\Services\Sessions\SessionManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;
use App\Services\Teams\TeamContext;
use App\Services\Updates\CompiledCodeCache;
use App\Services\Updates\UpdatePaths;
use App\Services\VaultEncryptor;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager as LaravelMailManager;
use Illuminate\Mail\Markdown;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    private const DELETED_DATABASE_ROUTES = ['servers.databases.show', 'servers.databases.backups.download', 'servers.databases.copy', 'servers.databases.back', 'servers.databases.backups.destroy'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(RouteKeys::class);

        $this->app->scoped(StoredReleases::class);

        $this->app->singleton(
            VaultEncryptor::class,
            fn(): VaultEncryptor => new VaultEncryptor(config('coresmith.vault_key')),
        );

        $this->app->singleton(SSHConnectionManager::class);

        $this->app->singleton('session', fn($app): SessionManager => new SessionManager($app));
        $this->app->singleton(StartSession::class, fn($app): StartSession => new StartSession($app->make('session'), fn() => $app->make(CacheFactory::class)));

        $this->app->alias('mail.manager', MailManager::class);
        $this->app->extend('mail.manager', fn(LaravelMailManager $manager, $app): MailManager => new MailManager($app));

        $this->app->extend(ModelSource::class, fn(ModelSource $source, $app): ModelSource => Edition::current()->isCloud()
            ? new OwnProviderFirst($source instanceof TeamModelSource ? new NoCoresmithAi : $source, $app->make(TeamModelSource::class), $app->make(TeamBilling::class))
            : $source);

        $this->app->scoped(TeamContext::class);
        $this->app->scoped(TeamAccess::class);

        $this->app->bind(DnsResolver::class, NativeDnsResolver::class);
        $this->app->bind(EnvironmentFile::class, fn(): EnvironmentFile => new EnvironmentFile($this->app->environmentFilePath()));

        $this->app->bind(UpdatePaths::class, fn(): UpdatePaths => UpdatePaths::fromConfig());

        $this->app->bind(CloudApiFactory::class, HttpCloudApiFactory::class);

        $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);

        $this->app->bind(ProcessHandOff::class, NativeProcessHandOff::class);

        $this->app->bind(CoresmithDatabase::class, fn(): CoresmithDatabase => CoresmithDatabase::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Edition::current();

        Http::globalOptions(fn(): array => PinnedRequests::options());

        if (PHP_SAPI === 'fpm-fcgi') {
            CompiledCodeCache::clearForNewRelease(base_path(), storage_path('framework'));
        }

        Queue::looping(fn() => QueueHeartbeat::beat());

        Sanctum::usePersonalAccessTokenModel(ApiToken::class);

        Markdown::withSecuredEncoding();

        Broadcast::extend('reverb', fn(Container $app, array $config): ReverbBroadcaster => new ReverbBroadcaster($app->make(BroadcastManager::class)->pusher($config)));

        $this->bindReadableKeys();

        $this->configureDefaults();

        RateLimiter::for('server-password', fn(Request $request): Limit|array => $this->serverPasswordLimits($request));
        RateLimiter::for('check-in', fn(Request $request): array => [
            Limit::perMinute(30)->by('check-in:' . sha1((string) $request->route('token'))),
            Limit::perMinute(600)->by('check-in-from:' . $request->ip()),
        ]);
        RateLimiter::for('ai', fn(Request $request): array => [
            Limit::perHour(30)->by('ai-user:' . $request->user()?->getAuthIdentifier())->response(fn() => response()->json(['status' => 'failed', 'error' => AiPresenter::LIMITED], 429)),
            Limit::perDay(300)->by('ai-team:' . app(TeamContext::class)->team()?->getKey())->response(fn() => response()->json(['status' => 'failed', 'error' => AiPresenter::LIMITED], 429)),
        ]);
    }

    /**
     * @return Limit|list<Limit>
     */
    private function serverPasswordLimits(Request $request): Limit|array
    {
        if (!$request->filled('password')) {
            return Limit::none();
        }

        $server = $request->route('server');
        $limits = [Limit::perMinutes(10, 30)->by('user:' . $request->user()?->getAuthIdentifier())];

        if ($server !== null) {
            $limits[] = Limit::perMinutes(10, 4)->by('server:' . ($server instanceof Server ? $server->getKey() : $server));
        }

        return $limits;
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        if (!app()->hasDebugModeEnabled()) {
            ini_set('zend.exception_ignore_args', '1');
        }

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(
            fn(): ?Password => app()->isProduction()
                ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
                : null,
        );
    }

    private function bindReadableKeys(): void
    {
        Route::bind('database', function (string $value, ?LaravelRoute $route = null): ManagedDatabase {
            $server = $this->parent($route, 'server', Server::class);
            $project = $this->parent($route, 'project', Project::class);

            $named = fn(Builder $query): Builder => $query
                ->when($server ?? $project, fn(Builder $query, Server|Project $parent) => $query
                    ->where($parent instanceof Server ? 'server_id' : 'project_id', $parent->getKey())
                    ->where(fn(Builder $match) => $match->where('name', $value)->orWhere('id', Str::lower($value))))
                ->unless($server ?? $project, fn(Builder $query) => $query->whereKey(Str::lower($value)));

            return $named(ManagedDatabase::query())->first()
                ?? $this->switchedAway($route, $server, $value)
                ?? (in_array($route?->getName(), self::DELETED_DATABASE_ROUTES, true) ? $named(ManagedDatabase::onlyTrashed()->latest('deleted_at'))->first() : null)
                ?? $named(SqliteDatabase::query()->whereHas('application'))->firstOrFail();
        });

        Route::bind('service', fn(string $value, ?LaravelRoute $route = null): Service => Service::query()
            ->where('server_id', $this->parent($route, 'server', Server::class)?->getKey())
            ->where(fn(Builder $match) => $match->where('slug', $value)->orWhere('id', Str::lower($value)))
            ->firstOrFail());

        Route::bind('deployment', function (string $value, ?LaravelRoute $route = null): Deployment {
            $application = $this->parent($route, 'application', Application::class);

            return Deployment::query()
                ->when($application, fn(Builder $query, Application $owner) => $query
                    ->where('application_id', $owner->getKey())
                    ->where(fn(Builder $match) => $match
                        ->where('release', $value)
                        ->orWhere('id', Str::lower($value))
                        ->when(ctype_digit($value) && strlen($value) <= 9, fn(Builder $number) => $number->orWhere('number', (int) $value))))
                ->unless($application, fn(Builder $query) => $query->whereKey(Str::lower($value)))
                ->firstOrFail();
        });
    }

    private function switchedAway(?LaravelRoute $route, ?Server $server, string $value): ?ManagedDatabase
    {
        if ($server === null || $route?->getName() !== 'servers.databases.show') {
            return null;
        }

        return DatabaseReplica::query()->where('replica_server_id', $server->getKey())->whereNotNull('switched_at')->get()
            ->map(fn(DatabaseReplica $replica): ?ManagedDatabase => ManagedDatabase::query()->where('server_id', $replica->server_id)->where('type', $replica->type)->where(fn(Builder $match) => $match->where('name', $value)->orWhere('id', Str::lower($value)))->first())
            ->filter()->first();
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @return TModel|null
     */
    private function parent(?LaravelRoute $route, string $name, string $class): ?Model
    {
        $parent = $route?->parameter($name);

        if ($parent instanceof $class || !is_string($parent)) {
            return $parent instanceof $class ? $parent : null;
        }

        return (new $class)->resolveRouteBinding($parent);
    }
}
