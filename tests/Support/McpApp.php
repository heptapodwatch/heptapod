<?php

declare(strict_types=1);

namespace Tests\Support;

use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** An AI app as the instance sees one: it registers, sends its user to the consent page, and keeps the tokens it gets. */
final class McpApp
{
    public const string Redirect = 'http://127.0.0.1:47811/callback';

    public const string Verifier = 'a-code-verifier-of-at-least-forty-three-characters';

    public string $accessToken = '';

    public string $refreshToken = '';

    private function __construct(private readonly TestCase $test, public readonly string $clientId) {}

    public static function switchOn(): void
    {
        config(['heptapod.features.mcp' => true]);
        InstanceFeature::Mcp->turn(true);
    }

    public static function register(TestCase $test, string $name = 'Test app'): self
    {
        $clientId = $test->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [self::Redirect]])->assertCreated()->json('client_id');

        return new self($test, $clientId);
    }

    /** @param array<string, string|null> $changes null leaves a parameter out */
    public function authorizeUrl(array $changes = []): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([...['response_type' => 'code', 'client_id' => $this->clientId, 'redirect_uri' => self::Redirect, 'scope' => 'mcp:use', 'state' => 'the-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::Verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'], ...$changes], static fn (?string $value): bool => $value !== null));
    }

    /** Opens the consent page as the user; returns what its form sends back. */
    public function ask(User $user): string
    {
        return $this->test->actingAs($user)->get($this->authorizeUrl())->assertOk()->inertiaProps('auth_token');
    }

    /** @param array<string, mixed> $choice */
    public function allow(User $user, array $choice = []): TestResponse
    {
        return $this->test->from($this->authorizeUrl())->post('/oauth/authorize', ['auth_token' => $this->ask($user), 'access' => 'read', 'reach' => 'all', ...$choice]);
    }

    /**
     * The whole way from the consent page to the tokens.
     *
     * @param  array<string, mixed>  $choice
     */
    public function connect(User $user, array $choice = []): self
    {
        return $this->keep($this->exchange(self::code($this->allow($user, $choice)))->assertOk());
    }

    public static function code(TestResponse $answer): string
    {
        parse_str((string) parse_url((string) $answer->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return is_string($query['code'] ?? null) ? $query['code'] : throw new \LogicException('The redirect carries no code: '.$answer->headers->get('Location'));
    }

    public function exchange(string $code, string $verifier = self::Verifier): TestResponse
    {
        return $this->test->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $this->clientId, 'redirect_uri' => self::Redirect, 'code' => $code, 'code_verifier' => $verifier]);
    }

    public function renew(?string $refreshToken = null): TestResponse
    {
        return $this->test->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $refreshToken ?? $this->refreshToken]);
    }

    public function keep(TestResponse $tokens): self
    {
        $this->accessToken = $tokens->json('access_token');
        $this->refreshToken = $tokens->json('refresh_token');

        return $this;
    }

    /** @param array<string, mixed> $params */
    public static function send(TestCase $test, string $token, string $method, array $params = []): TestResponse
    {
        return $test->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $token === '' ? [] : ['Authorization' => 'Bearer '.$token]);
    }

    public function status(?string $accessToken = null): int
    {
        return self::send($this->test, $accessToken ?? $this->accessToken, 'ping')->getStatusCode();
    }

    /**
     * A tool's answer, decoded.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public static function tool(TestCase $test, string $token, string $name, array $arguments = [], bool $refused = false): array
    {
        $result = self::send($test, $token, 'tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk()->json('result');
        expect($result['isError'])->toBe($refused, $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true) ?? ['text' => $result['content'][0]['text']];
    }

    /** @return list<string> */
    public static function tools(TestCase $test, string $token): array
    {
        return array_column(self::send($test, $token, 'tools/list')->assertOk()->json('result.tools'), 'name');
    }
}
