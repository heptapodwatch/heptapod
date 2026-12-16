<?php

declare(strict_types=1);

use Heptapod\Models\User;
use Illuminate\Support\Facades\Vite;

it('does not redisclose an issued token after navigation and history return', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    config(['broadcasting.default' => 'null']);
    $user = User::factory()->create();
    $user->assignRole('Member');
    $this->actingAs($user);
    $page = visit('/settings/api-tokens')->click('Add token');
    $page->script('const style = document.createElement("style"); style.textContent = "#one-time-secret { opacity: 0 !important; }"; document.head.append(style);');
    $page->fill('token-name', 'Navigation token')->click('[role="radio"][value="all"]')->keys('token-name', 'Enter')->assertSee('Copy your token now');
    try {
        $page->script('document.querySelector("a[href$=\\"/settings/profile\\"]").click();');
        $page->assertSee('Language')->assertDontSee('Copy your token now');
        $page->script('history.back();');
        $page->assertSee('Navigation token')->assertDontSee('Copy your token now')->assertNoJavaScriptErrors();
        expect($page->script('document.querySelector("#one-time-secret") === null'))->toBeTrue();
    } finally {
        $page->script('document.querySelector("#one-time-secret")?.remove();');
    }
});
