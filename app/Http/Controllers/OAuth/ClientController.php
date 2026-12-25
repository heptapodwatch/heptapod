<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\OAuth;

use Heptapod\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

final class ClientController extends Controller
{
    public function store(Request $request, OAuthRegisterController $register): JsonResponse
    {
        // The user judges an app by this address on the consent page. A URI is visible ASCII (RFC 3986), so nothing in it
        // can be invisible or reorder the text, and it carries no fragment (RFC 6749, 3.1.2).
        foreach ($request->array('redirect_uris') as $address) {
            if (is_string($address) && preg_match('/^[!-~]+$/D', $address) === 1 && ! str_contains($address, '#')) {
                continue;
            }

            return response()->json(['error' => 'invalid_redirect_uri', 'error_description' => 'A redirect URI must be plain ASCII without spaces or a fragment.'], 400);
        }

        return $register($request);
    }
}
