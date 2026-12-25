<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Actions\EvaluateServerIssues;
use Heptapod\Addons\Servers\Console\ProvisionHostAgentCommand;
use Heptapod\Addons\Servers\Http\AgentResponses;
use Heptapod\Addons\Servers\Http\Api\ServersApiDocument;
use Heptapod\Addons\Servers\Mcp\GetServer;
use Heptapod\Addons\Servers\Mcp\ListServerIssues;
use Heptapod\Addons\Servers\Mcp\ListServers;
use Heptapod\Contracts\ApiDocumentPart;
use Heptapod\Contracts\HostServer;
use Heptapod\Contracts\Mcp\ApiTool;
use Heptapod\Contracts\Mcp\SnoozeTarget;
use Heptapod\Contracts\ServerIssues;
use Heptapod\Contracts\ServerSearch;
use Heptapod\Contracts\SiteServers;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class ServersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/servers.php', 'servers');
        $this->app->bind(SiteServers::class, DatabaseSiteServers::class);
        $this->app->bind(ServerSearch::class, DatabaseServerSearch::class);
        $this->app->scoped(ServerIssues::class, DatabaseServerIssues::class);
        $this->app->bind(HostServer::class, DatabaseHostServer::class);
        $this->app->tag([ServersApiDocument::class], ApiDocumentPart::class);
        $this->app->tag([ListServers::class, GetServer::class, ListServerIssues::class], ApiTool::class);
        $this->app->bind('servers.snooze-target', static fn (): SnoozeTarget => new SnoozeTarget('server', 'server', 'snoozeServer', 'unsnoozeServer', takesTime: true));
        $this->app->tag(['servers.snooze-target'], SnoozeTarget::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        // The text only the servers pages show; the browser loads it with them (scripts/page-catalogs.json).
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang/page');
        Gate::policy(Server::class, ServerPolicy::class);

        // Per IP, before any token check, to bound guessing; the per-server limit follows authentication (ServerReportController).
        RateLimiter::for('server-reports', static fn (Request $request): Limit => Limit::perMinute(300)->by('servers:ip:'.($request->ip() ?? 'unknown')));
        $this->loadRoutesFrom(__DIR__.'/../routes/servers.php');
        $this->app->make(HttpKernel::class)->prependMiddleware(AgentResponses::class);
        if ($this->app->runningInConsole()) {
            $this->commands([ProvisionHostAgentCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->call(new PruneServerSamples)->name('servers:prune-samples')->hourly()->withoutOverlapping(120);
            // Hourly: today and yesterday are recomputed (a late report lands within the hour); after a deploy the older
            // days of the retention window are filled in once.
            $schedule->call(static fn (): int => app(ServerDailyStats::class)(CarbonImmutable::now('UTC')))->name('servers:roll-up-days')
                ->hourlyAt(5)->withoutOverlapping(120);
            // "No report" on the system issue evaluator's cadence; disk, RAM and load are evaluated as samples arrive.
            $schedule->call(static fn () => app(EvaluateServerIssues::class)->noReports(CarbonImmutable::now('UTC')))->name('servers:evaluate-no-report')
                ->everyFiveMinutes()->withoutOverlapping(15);
        });
    }
}
