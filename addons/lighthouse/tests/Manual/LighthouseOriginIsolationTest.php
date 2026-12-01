<?php

declare(strict_types=1);

use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\ChromiumRenderer;
use Heptapod\Contracts\LighthouseReport;
use Heptapod\Contracts\RunResult;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Pest.php';

it('passes native CPU and desktop settings without sending credentials to redirected or third-party origins', function (): void {
    $server = new Process(['node', __DIR__.'/../Support/origin-server.mjs']);
    $server->setTimeout(150);
    $server->start();
    try {
        expect($server->waitUntil(fn (string $type, string $output): bool => preg_match('/^\d+\n$/', $output) === 1))->toBeTrue();
        $port = (int) strtok($server->getOutput(), "\n");
        $check = lighthouseCheck(['device_emulation' => 'desktop', 'cpu_slowdown_modifier' => 2.5,
            'http_client_headers' => [['name' => 'X-Lighthouse-Probe', 'value' => 'origin-only-probe']]]);
        $check->site->update(['url' => 'http://heptapod-app:'.$port.'/redirect']);
        // The report is no longer stored; capture the service's answer to prove it applied the settings.
        $reports = new ArrayObject;
        app()->extend(ChromiumRenderer::class, static fn (ChromiumRenderer $renderer): ChromiumRenderer => new readonly class($renderer, $reports) implements ChromiumRenderer
        {
            /** @param ArrayObject<int, LighthouseReport> $reports */
            public function __construct(private ChromiumRenderer $renderer, private ArrayObject $reports) {}

            public function lighthouse(string $url, CheckContext $context, array $options = []): LighthouseReport
            {
                return $this->reports[] = $this->renderer->lighthouse($url, $context, $options);
            }
        });

        $run = runLighthouse($check);

        expect($run->result)->toBe(RunResult::Succeeded, $run->error ?? '');
        expect($server->getOutput())->toContain('origin:expected', 'same-origin-asset:expected', 'redirect:absent', 'other-port-asset:absent');
        expect($server->getOutput())->not->toContain('origin-only-probe', 'unexpected');
        expect($server->getOutput())->not->toContain('private-connect');
        expect(json_encode(DB::table('lighthouse_reports')->get()))->not->toContain('origin-only-probe', 'X-Lighthouse-Probe');
        expect($server->getOutput())->toContain('script-ran:absent')->not->toContain('rtc-enabled');
        expect($reports[0]->raw['configSettings']['throttling']['cpuSlowdownMultiplier'])->toBe(2.5)
            ->and($reports[0]->raw['configSettings']['formFactor'])->toBe('desktop');
        expect($run->metrics)->toHaveKeys(['performance_score', 'accessibility_score', 'best_practices_score', 'seo_score']);
    } finally {
        $server->stop();
        expect($server->isRunning())->toBeFalse();
    }
});
