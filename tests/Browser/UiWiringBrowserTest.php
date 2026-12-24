<?php

declare(strict_types=1);

use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\User;
use Illuminate\Support\Facades\Vite;

it('buffers a new check-history row until the reader applies it', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = Check::factory()->create();
    CheckRun::factory()->for($check)->create(['started_at' => now()->subSeconds(61), 'ended_at' => now()->subMinute()]);
    $this->actingAs($owner);
    $page = visit('/sites/'.$check->site_id.'/checks/'.$check->id);
    // assertCount() waits for the rows; script() would read the page once, possibly before they render.
    $rows = '[data-check-history] > ol > li';
    $page->assertCount($rows, 1);

    // A different result opens a new history row; an equal one would fold into the first.
    CheckRun::factory()->for($check)->create(['result' => RunResult::Failed]);
    $page->script('document.dispatchEvent(new Event("visibilitychange"))');
    $page->wait(1)->assertSee('1 new change ↑')->assertCount($rows, 1);
    $page->click('button:has-text("1 new change ↑")')->assertNoJavaScriptErrors()->assertCount($rows, 2);
});
