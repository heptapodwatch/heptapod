import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../wayfinder'
import authorizations from './authorizations'
/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:20
* @route '/oauth/token'
*/
export const token = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: token.url(options),
    method: 'post',
})

token.definition = {
    methods: ["post"],
    url: '/oauth/token',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:20
* @route '/oauth/token'
*/
token.url = (options?: RouteQueryOptions) => {
    return token.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:20
* @route '/oauth/token'
*/
token.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: token.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:20
* @route '/oauth/token'
*/
const tokenForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: token.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\TokenController::__invoke
* @see app/Http/Controllers/OAuth/TokenController.php:20
* @route '/oauth/token'
*/
tokenForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: token.url(options),
    method: 'post',
})

token.form = tokenForm

const passport = {
    authorizations: Object.assign(authorizations, authorizations),
    token: Object.assign(token, token),
}

export default passport