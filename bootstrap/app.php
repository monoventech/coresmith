<?php

use App\Exceptions\PlanRefusal;
use App\Http\Middleware\CanonicalAddress;
use App\Http\Middleware\CloudflareVisitorAddress;
use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\EnforcePlan;
use App\Http\Middleware\EnforceTokenAbility;
use App\Http\Middleware\EnsureCloudEdition;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureSelfHostedEdition;
use App\Http\Middleware\EnsureTeamContext;
use App\Http\Middleware\FrontDoorVisitorAddress;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordLastActive;
use App\Http\Middleware\RequireSetupToken;
use App\Http\Middleware\ResolveTeamUrl;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\ThrottleSignups;
use App\Http\Responses\ErrorPage;
use App\Http\Responses\RefusedForm;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->preventRequestsDuringMaintenance(except: ['api/up/release']);

        $middleware->prepend([FrontDoorVisitorAddress::class, CloudflareVisitorAddress::class]);

        $middleware->append(ResolveTeamUrl::class);

        $middleware->authenticateSessions();

        $middleware->alias([
            'token.can' => EnforceTokenAbility::class,
            'setup.token' => RequireSetupToken::class,
            'cloud' => EnsureCloudEdition::class,
            'self-hosted' => EnsureSelfHostedEdition::class,
            'verified' => EnsureEmailIsVerified::class,
            'plan' => EnforcePlan::class,
        ]);

        $middleware->web(prepend: [ContentSecurityPolicy::class, EnsureInstalled::class]);
        $middleware->web(replace: [LaravelStartSession::class => StartSession::class]);
        $middleware->api(prepend: [EnsureInstalled::class]);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnforceTokenAbility::class);

        $middleware->web(append: [
            EnsureTeamContext::class,
            RecordLastActive::class,
            CanonicalAddress::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            ThrottleSignups::class,
            EnforcePlan::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_token', 'token', 'variables', 'data_from', 'secret_access_key']);
        $exceptions->dontReport([PlanRefusal::class]);
        $exceptions->shouldRenderJsonWhen(fn(Request $request): bool => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn(NotFoundHttpException $e, Request $request) => $request->is('api/v1/*') && ($e->getMessage() === '' || str_starts_with($e->getMessage(), 'No query results')) ? response()->json(['message' => "There's nothing with that ID that this token can see."], 404) : null);
        $exceptions->respond(new ErrorPage(new RefusedForm));
        Integration::handles($exceptions);
    })->create();
