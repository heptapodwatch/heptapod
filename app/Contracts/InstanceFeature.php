<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Support\Str;
use LogicException;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;

/**
 * An experimental, instance-wide feature. A new one is a case here plus its line in config/heptapod.php `features`
 * (HEPTAPOD_<FEATURE>_ENABLED); with an Owner toggle also its label and description keys (Settings → General). The
 * environment is a hard off; on top of it an Owner may switch a toggled feature, stored in the `features` settings group
 * that no Settings class saves back. Routes gate with the `feature:<value>` middleware, the frontend reads the shared
 * `features` prop.
 */
enum InstanceFeature: string
{
    case Deploys = 'deploys';
    case Mcp = 'mcp';

    private const string Group = 'features';

    private const string StoredToggles = 'heptapod.instance-feature-toggles';

    public function enabled(): bool
    {
        return $this->available() && (! $this->hasOwnerToggle() || $this->isToggledOn());
    }

    /** Its addon is installed and the environment allows it: only then may an Owner switch it. */
    public function available(): bool
    {
        return $this->addonInstalled() && config()->boolean('heptapod.features.'.$this->value);
    }

    public function addonInstalled(): bool
    {
        $addon = $this->addonContract();

        return $addon === null || app()->bound($addon);
    }

    /** @return ?class-string the contract its addon binds, so the feature is off without that addon; null for a core feature */
    public function addonContract(): ?string // @phpstan-ignore return.unusedType (no addon feature now)
    {
        return match ($this) {
            self::Deploys, self::Mcp => null,
        };
    }

    public function hasOwnerToggle(): bool
    {
        return match ($this) {
            self::Deploys, self::Mcp => true,
        };
    }

    public function isToggledOn(): bool
    {
        return (self::storedToggles()[$this->value] ?? false) === true;
    }

    /** @return array{label_key: string, description_key: string} the Owner toggle's translation keys */
    public function toggleKeys(): array
    {
        return match ($this) {
            self::Deploys => ['label_key' => 'instance.deploys.label', 'description_key' => 'instance.deploys.description'],
            self::Mcp => ['label_key' => 'instance.mcp.label', 'description_key' => 'instance.mcp.description'],
        };
    }

    /**
     * The API token abilities that exist only while it is on, each with whether only Owners and Admins may hold it. The
     * one place that binds them: the token form, the token checks and the served API document all read it.
     *
     * @return array<string, bool>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::Deploys => ['deploys:read' => false, 'deploys:write' => true],
            self::Mcp => [],
        };
    }

    /** @return list<string> paths gated before routing, so every method on them answers like an unknown path while off */
    public function gatedPaths(): array
    {
        return match ($this) {
            self::Deploys => ['api/deploys', 'api/deploys/*'],
            self::Mcp => ['api/mcp', 'api/mcp/*', 'oauth', 'oauth/*', '.well-known/oauth-protected-resource', '.well-known/oauth-protected-resource/*',
                '.well-known/oauth-authorization-server', '.well-known/oauth-authorization-server/*'],
        };
    }

    /** Whether a request path is served: false for a gated path of a feature that is off. */
    public static function serves(string $path): bool
    {
        return array_all(self::cases(), static fn (self $feature): bool => ! Str::is($feature->gatedPaths(), $path) || $feature->enabled());
    }

    public function turn(bool $on): void
    {
        if (! $this->hasOwnerToggle()) {
            throw new LogicException("Instance feature {$this->value} has no Owner toggle.");
        }
        app(SettingsRepository::class)->updatePropertiesPayload(self::Group, [$this->value => $on]);
        app()->forgetInstance(self::StoredToggles);
    }

    /** @return list<self> */
    public static function enabledCases(): array
    {
        $enabled = [];
        foreach (self::cases() as $feature) {
            if ($feature->enabled()) {
                $enabled[] = $feature;
            }
        }

        return $enabled;
    }

    /**
     * Read once per request or queued job (a scoped instance: Octane and the queue worker drop it after each), so every
     * gate in it agrees and a switch-off is seen by the next one; turn() drops it at once.
     *
     * @return array<string, mixed>
     */
    private static function storedToggles(): array
    {
        if (! app()->bound(self::StoredToggles)) {
            app()->scoped(self::StoredToggles, static fn (): array => app(SettingsRepository::class)->getPropertiesInGroup(self::Group));
        }

        /** @var array<string, mixed> */
        return app(self::StoredToggles);
    }
}
