<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\IntegerType;
use Illuminate\JsonSchema\Types\StringType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator as SchemaValidator;

/**
 * An MCP tool over one route of the REST API. The route decides who may call it, validates the input and does the work;
 * the tool only names the parameters and leaves out what an assistant does not need. It is offered to tokens that hold
 * the route's abilities. This class reads; a tool that changes something is an ApiChange. An addon tags its tools:
 * `$this->app->tag([...], ApiTool::class)`.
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

    /** @return array<string, mixed> a tool that only reads, and only Heptapod's own data */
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

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     *
     * @throws ApiRefusal
     */
    protected function answer(ApiCalls $api, array $arguments): array
    {
        return $this->present($api->call($this->route($arguments), $this->parameters($arguments)), $arguments);
    }

    /** Whether the caller is offered the tool: when its token may call the route. */
    protected function offered(ApiCalls $api): bool
    {
        return $api->allows($this->route());
    }

    final public function handle(Request $request, ApiCalls $api): Response
    {
        $arguments = $this->arguments($request);
        try {
            return Response::json($this->answer($api, $arguments));
        } catch (ApiRefusal $refusal) {
            return Response::error(json_encode(['status' => $refusal->status, ...$refusal->error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    final public function shouldRegister(ApiCalls $api): bool
    {
        return $this->offered($api);
    }

    /** The declared input is complete: an argument it does not name is refused. */
    #[\Override]
    public function toArray(): array
    {
        $tool = parent::toArray();

        return [...$tool, 'inputSchema' => [...$tool['inputSchema'] ?? [], 'additionalProperties' => false]];
    }

    /**
     * The given arguments, checked against the declared input, with its defaults. What does not fit is refused before
     * anything reads it, in words the assistant can correct its call by. Null means not given.
     *
     * @return array<string, mixed>
     */
    private function arguments(Request $request): array
    {
        $schema = $this->toArray()['inputSchema'] ?? [];
        /** @var array<string, array<string, mixed>> $properties */
        $properties = (array) ($schema['properties'] ?? []);
        $given = array_filter($request->all(), static fn (mixed $value): bool => $value !== null);
        $sent = array_map(Helper::toJSON(...), $given);
        foreach ($sent as $name => $value) {
            // Decoded JSON cannot tell {} from [].
            $sent[$name] = $value === [] && ($properties[$name]['type'] ?? null) === 'object' ? new \stdClass : $value;
        }
        $error = new SchemaValidator()->validate((object) $sent, json_encode($schema, JSON_THROW_ON_ERROR))->error();
        if ($error instanceof ValidationError) {
            /** @var array<string, string> $messages by JSON pointer */
            $messages = new ErrorFormatter()->format($error, false);
            throw ValidationException::withMessages(['arguments' => implode(' ', array_map(static fn (string $at, string $message): string => ($at === '/' ? '' : ltrim($at, '/').': ').$message.'.',
                array_keys($messages), $messages)).' This tool takes: '.($properties === [] ? 'nothing' : implode(', ', array_keys($properties))).'.']);
        }
        $defaults = array_filter(array_map(static fn (array $property): mixed => $property['default'] ?? null, $properties), static fn (mixed $default): bool => $default !== null);

        return [...$defaults, ...array_map(self::wholeNumbers(...), $given)];
    }

    /** JSON has one kind of number, so 2.0 is an integer to the schema, but a float to PHP. */
    private static function wholeNumbers(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::wholeNumbers(...), $value) : (is_float($value) && floor($value) === $value && abs($value) <= 9_007_199_254_740_991 ? (int) $value : $value);
    }

    /** An ID, within the numbers every JSON client keeps exact. */
    protected static function id(JsonSchema $schema): IntegerType
    {
        return $schema->integer()->min(1)->max(9_007_199_254_740_991);
    }

    protected static function url(JsonSchema $schema): StringType
    {
        return $schema->string()->min(1)->max(4096)->pattern('^[^\x00-\x20]+$');
    }

    protected static function time(JsonSchema $schema, bool $withOffset = false): StringType
    {
        return $schema->string()->pattern('^\d{4}-\d{2}-\d{2}'.($withOffset ? 'T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$' : '(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?)?$'))
            ->description($withOffset ? 'ISO 8601 time with an offset, such as 2026-01-31T00:00:00Z.' : 'ISO 8601 day or time.');
    }

    protected static function cursor(JsonSchema $schema, string $from = 'next_cursor of the previous page. Keep every other argument the same.'): StringType
    {
        return $schema->string()->min(1)->max(16384)->description($from);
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
        // The pattern of time() lets 31 February through.
        Validator::make($arguments, [$name => ['date']])->validate();

        return CarbonImmutable::parse(Arr::string($arguments, $name), 'UTC')->utc()->format('YmdHis');
    }

    /** @return array{page: Type, per_page: Type} */
    protected function pageSchema(JsonSchema $schema, int $default, int $max = 100): array
    {
        return ['page' => $schema->integer()->min(1)->max(100_000)->default(1), 'per_page' => $schema->integer()->min(1)->max($max)->default($default)];
    }

    /** @return array{limit: Type, cursor: Type} */
    protected function cursorSchema(JsonSchema $schema, int $default, int $max = 100): array
    {
        return ['limit' => $schema->integer()->min(1)->max($max)->default($default),
            'cursor' => self::cursor($schema)];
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
            ...$this->next($page, $page < Arr::integer($body, 'meta.last_page'))];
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

        return ['data' => $row instanceof \Closure ? array_map($row, $cut) : $cut, 'page' => $page, 'total' => count($rows), ...$this->next($page, $page * $size < count($rows))];
    }

    /** @return array{has_more: bool, next_page: int|null} the page argument of the next call, as next_cursor is for the other lists */
    private function next(int $page, bool $hasMore): array
    {
        return ['has_more' => $hasMore, 'next_page' => $hasMore ? $page + 1 : null];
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
