<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Models\Check;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

it('pauses and resumes a monitor as the web app does, and shows both in the answer', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-03T12:00:00Z'));
    $site = Site::factory()->create();
    $check = Check::factory()->for($site)->create();
    $incident = Incident::factory()->for($check)->create();
    $token = User::factory()->owner()->create()->createToken('contract', ['monitors:write'])->plainTextToken;
    // ApiTestCase validates against the pinned Oh Dear spec, which cannot pause.
    $post = static function (string $action, array $body = []) use ($site, $token): TestResponse {
        app('auth')->forgetGuards();

        return TestResponse::fromBaseResponse(app(HttpKernel::class)->handle(Request::create('/api/monitors/'.$site->id.'/'.$action, 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR))));
    };
    $pause = static fn (array $body = []): TestResponse => $post('pause', $body);

    $pause(['resume_at' => '2026-10-04T08:00:00+02:00'])->assertOk()->assertJsonPath('paused_at', '2026-10-03 12:00:00')->assertJsonPath('resume_at', '2026-10-04 06:00:00');
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    $this->travel(1)->hours();
    $pause()->assertOk()->assertJsonPath('paused_at', '2026-10-03 12:00:00')->assertJsonPath('resume_at', null);
    foreach ([['resume_at' => "2026-10-04T08:00:00Z\n"], ['resume_at' => '2026-10-03T12:59:00Z'], ['resume_at' => '2026-10-04 08:00'], ['resume_at' => ''], ['until' => 'tomorrow']] as $wrong) {
        $pause($wrong)->assertUnprocessable();
    }
    $post('resume', ['resume_at' => '2026-10-04T08:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('resume_at');
    foreach (range(1, 2) as $time) {
        $post('resume')->assertOk()->assertJsonPath('paused_at', null)->assertJsonPath('resume_at', null);
    }
    expect(DB::table('unmonitored_periods')->where('site_id', $site->id)->whereNull('check_id')->get(['started_at', 'ended_at'])->map(static fn (stdClass $period): string => $period->started_at.' '.$period->ended_at)->all())
        ->toHaveCount(1)->{0}->toContain('12:00:00')->toContain('13:00:00');
});
