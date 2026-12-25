<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\OAuth;

use Heptapod\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

final class ClientController extends Controller
{
    /** Anyone can register, so a row stays small. Known apps send at most four addresses, all far shorter. */
    private const int MaxAddresses = 5;

    private const int MaxAddressLength = 500;

    public function store(Request $request, OAuthRegisterController $register): JsonResponse
    {
        // The user judges an app by this address on the consent page. A URI is visible ASCII (RFC 3986), so nothing in it
        // can be invisible or reorder the text, and it carries no fragment (RFC 6749, 3.1.2).
        $addresses = $request->array('redirect_uris');
        if (count($addresses) > self::MaxAddresses) {
            return $this->invalidAddress('An app can register at most '.self::MaxAddresses.' redirect URIs.');
        }
        foreach ($addresses as $address) {
            if (is_string($address) && strlen($address) <= self::MaxAddressLength && preg_match('/^[!-~]+$/D', $address) === 1 && ! str_contains($address, '#')) {
                continue;
            }

            return $this->invalidAddress('A redirect URI must be plain ASCII of at most '.self::MaxAddressLength.' characters without spaces or a fragment.');
        }

        return $register($request);
    }

    private function invalidAddress(string $description): JsonResponse
    {
        return response()->json(['error' => 'invalid_redirect_uri', 'error_description' => $description], 400);
    }
}
