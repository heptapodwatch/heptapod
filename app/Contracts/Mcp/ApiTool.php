<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * An MCP tool that reads one route of the REST API. The route decides who may call it, validates the input and shapes the
 * data; the tool only names the parameters and leaves out what an assistant does not need. It is offered to tokens that
 * hold the route's abilities. An addon tags its tools: `$this->app->tag([...], ApiTool::class)`.
 */
abstract class ApiTool extends Tool
{
    /**
     * The API route's name without its `api.` prefix. A tool that picks between routes by its arguments picks between
     * routes with the same abilities.
     *
     * @param  array<string, mixed>  $arguments
     */
    abstract protected function route(array $arguments = []): string;

    /** @return array<string, mixed> every tool of this kind only reads, and only Heptapod's own data */
    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false, ...parent::annotations()];
    }

    /**
     * The route's path and query parameters.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function parameters(array $arguments): array
    {
        return $arguments;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    protected function present(array $body, array $arguments): array
    {
        return $body;
    }

    final public function handle(Request $request, ApiReads $api): Response
    {
        $arguments = $this->arguments($request);
        try {
            return Response::json($this->present($api->get($this->route($arguments), $this->parameters($arguments)), $arguments));
        } catch (ApiRefusal $refusal) {
            return Response::error(json_encode(['status' => $refusal->status, ...$refusal->error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    final public function shouldRegister(ApiReads $api): bool
    {
        return $api->allows($this->route());
    }

    /**
     * The given arguments, with the defaults of the schema. An unknown one is refused, since leaving it out could answer a
     * different question than the assistant asked.
     *
     * @return array<string, mixed>
     */
    private function arguments(Request $request): array
    {
        $schema = $this->toArray()['inputSchema'] ?? [];
        /** @var array<string, array<string, mixed>> $properties */
        $properties = (array) ($schema['properties'] ?? []);
        /** @var list<string> $required */
        $required = $schema['required'] ?? [];
        $given = array_filter($request->all(), static fn (mixed $value): bool => $value !== null);
        foreach (array_diff(array_keys($given), array_keys($properties)) as $unknown) {
            throw ValidationException::withMessages([$unknown => 'Unknown argument '.$unknown.'. This tool takes: '.($properties === [] ? 'none' : implode(', ', array_keys($properties))).'.']);
        }
        foreach (array_diff($required, array_keys($given)) as $missing) {
            throw ValidationException::withMessages([$missing => $missing.' is required.']);
        }
        $defaults = array_filter(array_map(static fn (array $property): mixed => $property['default'] ?? null, $properties), static fn (mixed $default): bool => $default !== null);

        return [...$defaults, ...$given];
    }

    /**
     * An ISO 8601 argument in the compact UTC form the compatibility routes take.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected static function apiTime(array $arguments, string $name): ?string
    {
        if (! isset($arguments[$name])) {
            return null;
        }
        Validator::make($arguments, [$name => ['string', 'date']])->validate();

        return CarbonImmutable::parse(Arr::string($arguments, $name), 'UTC')->utc()->format('YmdHis');
    }

    /** @return array{page: Type, per_page: Type} */
    protected function pageSchema(JsonSchema $schema, int $default, int $max = 100): array
    {
        return ['page' => $schema->integer()->min(1)->default(1), 'per_page' => $schema->integer()->min(1)->max($max)->default($default)];
    }

    /** @return array{limit: Type, cursor: Type} */
    protected function cursorSchema(JsonSchema $schema, int $default, int $max = 100): array
    {
        return ['limit' => $schema->integer()->min(1)->max($max)->default($default),
            'cursor' => $schema->string()->description('next_cursor of the previous page. Keep every other argument the same.')];
    }

    /**
     * A page the API cut itself (page and per_page).
     *
     * @param  array<array-key, mixed>  $body
     * @param  \Closure(array<string, mixed>): array<string, mixed>|null  $row
     * @return array<string, mixed>
     */
    protected function page(array $body, ?\Closure $row = null): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $body['data'] ?? [];
        $page = Arr::integer($body, 'meta.current_page');

        return ['data' => $row instanceof \Closure ? array_map($row, $rows) : $rows, 'page' => $page, 'total' => Arr::integer($body, 'meta.total'),
            'has_more' => $page < Arr::integer($body, 'meta.last_page')];
    }

    /**
     * One page of a list the API returns whole.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  array<string, mixed>  $arguments
     * @param  \Closure(array<string, mixed>): array<string, mixed>|null  $row
     * @return array<string, mixed>
     */
    protected function slice(array $rows, array $arguments, ?\Closure $row = null): array
    {
        $page = max(1, Arr::integer($arguments, 'page'));
        $size = max(1, Arr::integer($arguments, 'per_page'));
        /** @var list<array<string, mixed>> $cut */
        $cut = array_slice(array_values($rows), ($page - 1) * $size, $size);

        return ['data' => $row instanceof \Closure ? array_map($row, $cut) : $cut, 'page' => $page, 'total' => count($rows), 'has_more' => $page * $size < count($rows)];
    }

    /**
     * The headline of the API without its two repetitions: the parts it is built from, and the display text, which mixes text
     * of the monitored site into the sentence. The site's text stays apart in headline_data.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected static function withoutDisplayText(array $row): array
    {
        return self::without($row, ['headline_parts', 'headline_status', 'display_headline', 'display_headline_untrusted']);
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    protected static function only(array $row, array $keys): array
    {
        $kept = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $kept[$key] = $row[$key];
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    protected static function without(array $row, array $keys): array
    {
        return array_diff_key($row, array_flip($keys));
    }
}
