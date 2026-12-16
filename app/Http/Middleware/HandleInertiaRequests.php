<?php

namespace App\Http\Middleware;

use App\Enums\Ability;
use App\Enums\Edition;
use App\Models\InstanceSetting;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\BillingPresenter;
use App\Services\Moves\MovePresenter;
use App\Services\Panel\Breadcrumbs;
use App\Services\Panel\CommandPalette;
use App\Services\Panel\ExplorerPresenter;
use App\Services\Panel\FleetSnapshot;
use App\Services\Panel\Realtime;
use App\Services\Panel\SetupProgress;
use App\Services\Panel\TopBarDeploy;
use App\Services\Teams\TeamContext;
use App\Support\ServerRenderedRoutes;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @var array<string, FleetSnapshot> */
    private array $fleets = [];

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        return StartSession::refreshes($request) && $response instanceof RedirectResponse && $request->hasSession() && $request->session()->get('_flash.new', []) !== []
            ? Inertia::location($response)
            : $response;
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $this->forwardFlash($request);

        return [
            ...parent::share($request),
            ...ServerRenderedRoutes::props($request),
            'auth' => [
                'user' => $this->signedIn($request->user()),
            ],
            'appName' => Edition::current()->isCloud() ? config('app.name') : InstanceSetting::get('instance_name', config('app.name')),
            'edition' => Edition::current()->value,
            'vaultKeyConfigured' => !empty(config('coresmith.vault_key')),
            'panel' => fn(): ?array => $this->panel($request),
            'explorer' => fn(): ?array => $this->explorer($request),
            'crumbs' => fn(): array => $this->crumbs($request),
            'subject' => fn(): ?string => app(Breadcrumbs::class)->subject($request, $request->user()),
            'app_deploy' => fn(): ?array => app(TopBarDeploy::class)->for($request, $request->user()),
            'billing' => fn(): ?array => $this->billing($request),
            'palette' => Inertia::optional(fn(): array => $request->user() === null
                ? []
                : (new CommandPalette($request->user(), app(TeamContext::class)->team()))->items()),
        ];
    }

    /**
     * @return array{id: string, name: string, email: string, email_verified_at: ?string}|null
     */
    private function signedIn(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
        ];
    }

    private function forwardFlash(Request $request): void
    {
        if (!$request->hasSession() || StartSession::refreshes($request)) {
            return;
        }

        $flash = array_filter([
            'success' => $request->session()->get('success'),
            'error' => $request->session()->get('error'),
            'plainTextToken' => $request->session()->get('plainTextToken'),
            'databasePassword' => $request->session()->get('databasePassword'),
            'databaseUser' => $request->session()->get('databaseUser'),
            'databaseUserPassword' => $request->session()->get('databaseUserPassword'),
            'passwordLink' => $request->session()->get('passwordLink'),
        ], fn(mixed $value): bool => is_string($value) && $value !== '');

        if ($flash !== []) {
            Inertia::flash($flash);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function explorer(Request $request): ?array
    {
        $user = $request->user();
        $team = $user instanceof User ? app(TeamContext::class)->team() : null;

        return $team === null ? null : app(ExplorerPresenter::class)->present($user, $team, $this->fleet($user, $team));
    }

    /**
     * @return list<array{label: string, href: ?string, mono: bool, switch: array{kind: string, id: string}|null}>
     */
    private function crumbs(Request $request): array
    {
        $user = $request->user();

        return $user instanceof User ? app(Breadcrumbs::class)->for($request, app(TeamContext::class)->team(), $user) : [];
    }

    private function fleet(User $user, Team $team): FleetSnapshot
    {
        return $this->fleets[$team->getKey()] ??= new FleetSnapshot($team, $user);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function billing(Request $request): ?array
    {
        $user = $request->user();
        $team = $user instanceof User ? app(TeamContext::class)->team() : null;

        if (!$user instanceof User || $team === null) {
            return null;
        }

        if (Edition::current()->isSelfHosted()) {
            return app(MovePresenter::class)->banner($team, $user);
        }

        return app(BillingPresenter::class)->summary($team, $user);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function panel(Request $request): ?array
    {
        $user = $request->user();

        if (!$user instanceof User) {
            return null;
        }

        $context = app(TeamContext::class);
        $teams = $user->teams()->withCount(['servers', 'members'])->orderBy('teams.name')->get();
        $team = $context->team();
        $fleet = $team === null ? null : $this->fleet($user, $team);
        [$current, $others] = $teams->partition(fn(Team $each): bool => $each->id === $team?->id);

        return [
            'team' => $team === null ? null : ['id' => $team->id, 'name' => $team->name, 'slug' => $team->slug, 'role' => $user->roleIn($team)?->label()],
            'teams' => $current->concat($others)->map(fn(Team $each): array => [
                'id' => $each->id,
                'name' => $each->name,
                'slug' => $each->slug,
                'role' => $user->roleIn($each)?->label(),
                'servers' => (int) $each->servers_count,
                'members' => (int) $each->members_count,
                'current' => $each->id === $team?->id,
            ])->values()->all(),
            'base' => $context->base(),
            'viaHost' => $context->viaHost(),
            'setup' => $team === null ? null : (new SetupProgress($team))->summary(),
            'attention' => $fleet === null ? 0 : count($fleet->attention()),
            'can' => [
                'createServer' => $team !== null && $user->hasTeamAbility($team, Ability::CreateServer),
                'auditLog' => $team !== null && $user->can('update', $team),
            ],
            'live' => [
                'streaming' => Realtime::available(),
                'refresh_seconds' => (int) config('coresmith.live.refresh_seconds'),
                'socket' => Realtime::socket(),
            ],
        ];
    }
}
