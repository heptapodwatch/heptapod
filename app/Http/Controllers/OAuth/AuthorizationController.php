<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\OAuth;

use Heptapod\Actions\ConnectOAuthApp;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Data\Ui\OAuthConsentPageData;
use Heptapod\Enums\Capability;
use Heptapod\Exceptions\ExpectedRefusal;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\OAuthClient;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Laravel\Passport\Http\Responses\SimpleViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/** The consent of an AI app's connection. Passport checks the request and issues the code; its access and reach are chosen here. */
final class AuthorizationController extends Controller
{
    private const string ClientKey = 'oauthClientId';

    /** The abilities the shown page could grant: what the user allowed can never be more. */
    private const string ShownKey = 'oauthShownAbilities';

    public function show(#[CurrentUser] User $user, Request $request, ServerRequestInterface $psrRequest, ResponseInterface $psrResponse,
        PassportAuthorizationController $passport, SitePolicy $policy, InstanceSettings $instance, CreateApiToken $tokens): Response|AuthorizationViewResponse
    {
        $consent = new SimpleViewResponse(static function (array $parameters) use ($user, $request, $policy, $instance, $tokens): Response {
            $client = $parameters['client'] ?? null;
            $authToken = $parameters['authToken'] ?? null;
            if (! $client instanceof OAuthClient || ! is_string($authToken)) {
                throw new \LogicException('Passport must name the client and the token of a consent.');
            }
            $request->session()->put([self::ClientKey => $client->id, self::ShownKey => $tokens->allowedAbilities($user)]);

            return Inertia::render('auth/authorize-app', new OAuthConsentPageData(
                app_name: $client->displayName(),
                redirect_uri: $request->string('redirect_uri', $client->redirect_uris[0] ?? '')->toString(),
                account: $user->email,
                has_clients: Capability::ViewInstance->allows($user) && $policy->visibleClients($user, includeArchived: true)->getQuery()->exists(),
                servers_available: app(ServersAccess::class)->allows($user),
                manages: Capability::Manage->allows($user),
                access: $request->old('access') === 'write' ? 'write' : 'read',
                reach: $request->old('reach') === 'client' ? 'client' : 'all',
                auth_token: $authToken,
                csrf_token: $request->session()->token(),
                instance: $instance->name,
                host: $request->getHttpHost(),
            ))->toResponse($request);
        });

        // The metadata promises S256 alone. The library would also take a challenge that is the secret itself.
        if ($request->query('code_challenge_method') !== 'S256') {
            throw $this->invalid();
        }
        try {
            return $passport->authorize($psrRequest, $request, $psrResponse, $consent);
        } catch (OAuthServerException $exception) {
            // Without a valid client and address there is nowhere to send the answer: the user reads it here.
            throw $exception->getResponse()->isRedirect() ? $exception : $this->invalid();
        }
    }

    public function store(#[CurrentUser] User $user, Request $request, ResponseInterface $psrResponse, ApproveAuthorizationController $passport, ConnectOAuthApp $connect, CreateApiToken $tokens): Response
    {
        $this->ensurePending($request);
        /** @var array{access: 'read'|'write', reach: 'all'|'client', client_id?: int|string|null} $data */
        $data = Validator::make($request->all(), ['access' => ['required', 'in:read,write'], 'reach' => ['required', 'in:all,client'],
            'client_id' => ['exclude_unless:reach,client', 'required', 'integer']])->validate();
        $client = OAuthClient::query()->whereKey($request->session()->get(self::ClientKey))->first() ?? throw $this->expired();
        /** @var list<string> $shown */
        $shown = $request->session()->get(self::ShownKey, []);
        if (array_diff($tokens->allowedAbilities($user), $shown) !== []) {
            // A wider role or feature since: the user has to read what the choices cover now, and starts from the narrow one.
            return back()->withErrors(['access' => __('oauth.access.changed')])->withInput($request->only('reach'));
        }

        return $connect($user, $client, $data['access'] === 'write' ? $shown : CreateApiToken::readAbilities($shown), isset($data['client_id']) ? (int) $data['client_id'] : null,
            static fn (): Response => $passport->approve($request, $psrResponse));
    }

    public function destroy(Request $request, ResponseInterface $psrResponse, DenyAuthorizationController $passport): Response
    {
        $this->ensurePending($request);

        return $passport->deny($request, $psrResponse);
    }

    /** The consent the user answers must be the one this session was last asked for. */
    private function ensurePending(Request $request): void
    {
        $asked = $request->session()->get('authToken');
        if (! is_string($asked) || ! hash_equals($asked, $request->string('auth_token')->toString())) {
            throw $this->expired();
        }
    }

    private function invalid(): ExpectedRefusal
    {
        return new ExpectedRefusal(410, 'oauth.invalid_request.description', titleKey: 'oauth.invalid_request.title');
    }

    private function expired(): ExpectedRefusal
    {
        return new ExpectedRefusal(410, 'oauth.expired_request.description', titleKey: 'oauth.expired_request.title');
    }
}
