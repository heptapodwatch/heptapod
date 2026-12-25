<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\StringType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * An MCP tool that changes something through one route of the REST API. Its hints say what a client may ask its user about:
 * nothing is assumed, so a tool that overwrites, ends or silences something is `#[IsDestructive]`, one that a repeat with
 * the same arguments leaves as it is `#[IsIdempotent]`, and one that makes Heptapod contact a website `#[IsOpenWorld]`.
 */
abstract class ApiChange extends ApiTool
{
    #[\Override]
    public function annotations(): array
    {
        return ['destructiveHint' => false, 'idempotentHint' => false, ...parent::annotations(), 'readOnlyHint' => false];
    }

    /**
     * The route's path parameters.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    #[\Override]
    protected function parameters(array $arguments): array
    {
        return [];
    }

    /**
     * The JSON body.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function body(array $arguments): array
    {
        return [];
    }

    #[\Override]
    protected function answer(ApiCalls $api, array $arguments): array
    {
        $key = $arguments['idempotency_key'] ?? null;

        return $this->present($api->call($this->route($arguments), $this->parameters($arguments), $this->body($arguments), is_string($key) ? $key : null), $arguments);
    }

    /**
     * The model makes the key up, because only it knows whether a call repeats an earlier one or is a new wish: two equal
     * calls can be either, and the message numbers of the protocol start over with every session. It is required, so a client that
     * sends a call again after a lost answer sends the key with it.
     */
    protected static function idempotencyKey(JsonSchema $schema): StringType
    {
        return $schema->string()->pattern('^[\x21-\x7E]{8,128}$')->required()
            ->description('A new random text for every new request of the user, such as a UUID. Only when a call got no answer, repeat it with the same key: it then acts once.');
    }

    /**
     * An ISO 8601 argument as a time.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected static function instant(array $arguments, string $name): ?CarbonImmutable
    {
        if (! isset($arguments[$name])) {
            return null;
        }
        // The pattern of time() lets 31 February through.
        Validator::make($arguments, [$name => ['date']])->validate();

        return CarbonImmutable::parse(Arr::string($arguments, $name))->utc();
    }
}
