<?php

declare(strict_types=1);

use Heptapod\Actions\CreateApiToken;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Every case runs through the generic switch, so a new InstanceFeature case is covered here without another core change.
it('switches every instance feature by its environment line and, where it has one, the Owner toggle', function (InstanceFeature $feature): void {
    /** @var array{features: array<string, mixed>} $config */
    $config = require base_path('config/heptapod.php');
    expect($config['features'])->toHaveKey($feature->value)->and($config['features'][$feature->value])->toBeBool();
    Route::middleware(['web', 'feature:'.$feature->value])->get('instance-feature-probe', static fn (): string => 'on');
    // The other cases stay off, so the exact lists below hold whatever their defaults.
    foreach (InstanceFeature::cases() as $other) {
        config(['heptapod.features.'.$other->value => false]);
    }
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);
    $toggles = fn (): array => $this->getJson('/settings/instance/data')->assertOk()->json('feature_toggles');

    config(['heptapod.features.'.$feature->value => false]);
    $this->get('/instance-feature-probe')->assertNotFound();
    $this->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page->where('features', []));
    expect(array_column($toggles(), 'feature'))->not->toContain($feature->value);
    $this->patchJson('/settings/instance', ['name' => 'Heptapod', 'features' => [$feature->value => true]])
        ->assertUnprocessable()->assertJsonPath('code', $feature->value.'_disabled_by_server');

    config(['heptapod.features.'.$feature->value => true]);
    if (! $feature->hasOwnerToggle()) {
        $this->get('/instance-feature-probe')->assertOk();

        return;
    }
    $this->get('/instance-feature-probe')->assertNotFound();
    foreach ($feature->toggleKeys() as $key) {
        expect(__($key, locale: 'en'))->not->toBe($key)->and(__($key, locale: 'de'))->not->toBe($key);
    }
    expect($toggles())->toBe([['feature' => $feature->value, 'enabled' => false, ...$feature->toggleKeys()]]);

    $this->patch('/settings/instance', ['name' => 'Heptapod', 'features' => [$feature->value => true]])->assertRedirect('/settings/instance');
    $this->get('/instance-feature-probe')->assertOk()->assertContent('on');
    $this->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page->where('features', [$feature->value]));
    // The toggles have their own settings group: a General save names none and writes none back.
    $this->patch('/settings/instance', ['name' => 'Renamed'])->assertRedirect('/settings/instance');
    $this->get('/instance-feature-probe')->assertOk();

    $this->patch('/settings/instance', ['name' => 'Renamed', 'features' => [$feature->value => false]])->assertRedirect('/settings/instance');
    $this->get('/instance-feature-probe')->assertNotFound();
})->with(InstanceFeature::cases());

it('refuses a toggle for a feature that does not exist', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $this->actingAs($owner)->patchJson('/settings/instance', ['name' => 'Heptapod', 'features' => ['nonexistent' => true]])
        ->assertUnprocessable()->assertJsonValidationErrors('features');
});

// InstanceFeature::abilities is the one binding: a new experimental ability is covered here without another test.
it('offers and documents each feature\'s API abilities only while it is on, the admin-only ones to Owners and Admins only', function (InstanceFeature $feature): void {
    foreach (InstanceFeature::cases() as $other) {
        config(['heptapod.features.'.$other->value => true]);
        $other->turn($other !== $feature);
    }
    $owner = User::factory()->owner()->create();
    $member = User::factory()->member()->create();
    $create = app(CreateApiToken::class);
    $document = static fn (): string => (string) app(HttpKernel::class)->handle(Request::create('/api/openapi.json'))->getContent();
    $abilities = $feature->abilities();

    $off = $document();
    foreach (array_keys($abilities) as $ability) {
        expect($create->allowedAbilities($owner))->not->toContain($ability)
            ->and($off)->not->toContain($ability);
    }

    $feature->turn(true);
    $on = $document();
    foreach ($abilities as $ability => $adminOnly) {
        expect($create->allowedAbilities($owner))->toContain($ability)
            ->and($on)->toContain($ability)
            ->and(in_array($ability, $create->allowedAbilities($member), true))->toBe(! $adminOnly);
    }
})->with(array_filter(InstanceFeature::cases(), static fn (InstanceFeature $feature): bool => $feature->abilities() !== []));
