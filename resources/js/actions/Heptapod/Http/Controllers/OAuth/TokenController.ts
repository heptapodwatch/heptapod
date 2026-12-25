import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:16
* @route '/oauth/token'
*/
const TokenController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: TokenController.url(options),
    method: 'post',
})

TokenController.definition = {
    methods: ["post"],
    url: '/oauth/token',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:16
* @route '/oauth/token'
*/
TokenController.url = (options?: RouteQueryOptions) => {
    return TokenController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:16
* @route '/oauth/token'
*/
TokenController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: TokenController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:16
* @route '/oauth/token'
*/
const TokenControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: TokenController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:16
* @route '/oauth/token'
*/
TokenControllerForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: TokenController.url(options),
    method: 'post',
})

TokenController.form = TokenControllerForm

export default TokenController