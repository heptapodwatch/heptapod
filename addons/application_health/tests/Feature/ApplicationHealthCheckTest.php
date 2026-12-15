<?php

declare(strict_types=1);

use Heptapod\Models\Check;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Pest.php';

it('rejects invalid settings before they can be persisted', function (array $settings): void {
    expect(fn (): Check => applicationHealthCheck($settings))->toThrow(ValidationException::class);
    expect(Check::query()->count())->toBe(0);
})->with([
    'unsupported URL scheme' => [['result_url' => 'ftp://fixtures.test']],
    'header injection' => [['secret' => "secret\r\nX-Other: value"]],
    'reserved secret header' => [['headers' => [['name' => 'Oh-Dear-Health-Check-Secret', 'value' => 'override']]]],
    'header name injection' => [['headers' => [['name' => "X-Test\r\n", 'value' => 'value']]]],
    'header value injection' => [['headers' => [['name' => 'X-Test', 'value' => "value\r\n"]]]],
]);
