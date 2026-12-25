<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Models\Client;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateClient
{
    public function __construct(private UpdateClient $update) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $attributes): array
    {
        return $this->update->validate(new Client, $attributes);
    }

    /** @param array<string, mixed> $attributes */
    public function __invoke(array $attributes): Client
    {
        return ($this->update)(new Client(['slug' => 'client-'.Str::uuid()]), $attributes);
    }
}
