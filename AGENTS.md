Content inside the laravel-boost-guidelines block and Boost-tracked skills are generated; don't edit them by hand.

<!-- Project workflow rules adapted from emdash-cms/emdash AGENTS.md (MIT). -->

# Heptapod contributor rules

These rules take precedence over generated guidance below. Keep private machine settings in ignored `AGENTS.local.md`, not tracked instructions.

## Runtime and tooling
- Run PHP/Artisan, Composer, npm and worker Git commands via `docker compose exec app …`. Compose lifecycle runs on the host. Never use lerd. In linked worktrees, pass `GIT_DIR`/`GIT_WORK_TREE` to Compose exec; Composer can strip them.
- Demo login on every dev/review stack: `test@example.test` / `password` at `/login`. Never create other review accounts. Hand a stack back on `attention` with the demo owner in EN.
- Dev stacks: `scripts/dev-up.sh <calm|attention|incident|empty|many-sites|maintenance|stopped|agency>`, then `scripts/smoke.sh`. Both refuse non-local targets. Live updates through a host alias need that exact origin in the stack's `REVERB_APP_ALLOWED_ORIGINS`.
- The public demo (https://demo.heptapod.watch) is a recording of the `agency` scenario, made after each release. A new page, tab or check type needs data in that scenario, or the demo shows it empty. See `demo/README.md`.
- Agent docs live only in `AGENTS.md` and `.agents/skills/`. Regenerate and commit Wayfinder, laravel-data types and Boost output; keep `boost.json` tracked.
- Keep hooks enabled; never bypass them. Conventional Commits, no trailing period.

## Code
- Maintained packages before own code, Spatie first; justify own implementations of package-covered behaviour. Caret constraints.
- Namespace `Heptapod\`. Addons live in `addons/*` and depend on core only through `Heptapod\Contracts\*`. Fakes only at the seams in `Heptapod\Testing\*`.
- Fail loud: no silent fallbacks or reflexive try/catch; handle failures at system boundaries.
- Comments only for non-obvious why. Keep scope narrow: no drive-by refactors; report systemic issues separately.
- `docs/` (except `docs/deploy/operations.md`) is user-facing and synced to the public website; no internal or development notes there. Write and review it by `.agents/skills/heptapod-docs`: last in a change, by a fresh agent, not by the implementer.

## Product and UI
- Scope is monitoring, reporting and opt-in notifications. Never add assignees, owners, claiming, acknowledgement, on-call or task tracking. "Follow" means only "send me these alerts". Keep permission roles, engine claims/leases and record ownership distinct.
- Wording: Down = an uptime outage; Failed = a check result; Check error = we could not check. Never call a non-uptime failure "Down". Webhook `severity` is urgency, not cause.
- All user-facing text uses `lang/` JSON keys in EN and DE. German uses the formal "Sie"; buttons stay infinitives.
- Build UI only from the shared components and rules in `.agents/skills/heptapod-ui-rules`: page container, page header, form section / sheet form, section tabs vs segmented control, table, empty state, filter bar. No per-page layout variants. A new pattern goes into the skill first, as one short rule.
- Live updates buffer foreign changes behind "N new changes"; the user's own successful action shows its result immediately.

## Delivery
- Issues state the outcome, acceptance criteria, non-goals, affected files and the required evidence. New requirements are scope changes.
- Proof matches risk:
  - copy/layout: the representative screen EN 1440 + DE 390 plus the rollout sheet;
  - behaviour, data, permissions or delivery: the named action reproduced on a dev scenario EN/DE 1440/390, a clean console and smoke;
  - infra/performance: before/after measurements.
  - Backend/CLI: one copy-paste effect command with its real output.
- UI proof uses `.agents/skills/heptapod-frontend-verify` (own agent-browser session).
- Reviewers read the diff, open every claimed artifact themselves and rerun the scenario or command. Handoff text is not proof. A claimed but unperformed proof is a blocking finding.
- Done means proven: changed files, actual commands and output, deviations, open issues.

## Verification gates
- Merge gate: the required checks `gate` (CI: static, PHP, architecture, Vitest, development image) and `production-gate` (Production images: production image/OPS/security, skipped only where the changed paths select no production job) green on the exact candidate SHA. A changed SHA needs fresh CI; local success never substitutes. Fix real failures; never dismiss them as pre-existing.
- Route, login or landing changes update the `tests/Deployment` OPS contracts in the same change. Assert the canonical HTTPS origin and raw headers, not normalized URLs.

## Tests
- Follow [CONTRIBUTING.md](CONTRIBUTING.md#checks-and-hooks): non-quarantined Feature/Unit tests, architecture tests and Vitest block merges; Browser runs in CI without blocking merges yet. Never run a frontend build concurrently with Pest in the same checkout.
- Read `.agents/skills/test-audit` before changing tests. Use feature entry points, fixed clocks, isolated database state and fake external seams; no new unit tests, real network, sleeps or retries.
- Record the random seed and actual output. Quarantine failures without a code cause in a separate commit and public issue with a responsible maintainer; never hide them with skips. Gate re-entry requires five green isolated runs.
- Bug fixes include reproduction and verification evidence.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-react-development` when working with Inertia client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v13 rules ===

# Laravel 13

- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== laravel-octane/core rules ===

# Laravel Octane

This application uses Laravel Octane, a long-running PHP server. The application bootstraps once and handles many requests within the same process.

- Never store request-specific state in singletons or static properties, because it can leak across requests.
- Use `config('octane.server')` to detect the active driver (`swoole`, `roadrunner`, or `frankenphp`).
- Prefer scoped bindings (`$this->app->scoped()`) over singletons for per-request services.

When working on Octane-specific features (concurrency, shared tables, memory, driver configuration, testing), invoke `octane-development` for detailed rules.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-react/core rules ===

# Inertia + React

- IMPORTANT: Activate `inertia-react-development` when working with Inertia React client-side patterns.

</laravel-boost-guidelines>
