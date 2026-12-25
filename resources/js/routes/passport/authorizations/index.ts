import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
export const authorize = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: authorize.url(options),
    method: 'get',
})

authorize.definition = {
    methods: ["get","head"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
authorize.url = (options?: RouteQueryOptions) => {
    return authorize.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
authorize.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: authorize.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
authorize.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: authorize.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
const authorizeForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: authorize.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
authorizeForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: authorize.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::authorize
* @see app/Http/Controllers/OAuth/AuthorizationController.php:40
* @route '/oauth/authorize'
*/
authorizeForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: authorize.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

authorize.form = authorizeForm

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::approve
* @see app/Http/Controllers/OAuth/AuthorizationController.php:79
* @route '/oauth/authorize'
*/
export const approve = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(options),
    method: 'post',
})

approve.definition = {
    methods: ["post"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::approve
* @see app/Http/Controllers/OAuth/AuthorizationController.php:79
* @route '/oauth/authorize'
*/
approve.url = (options?: RouteQueryOptions) => {
    return approve.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::approve
* @see app/Http/Controllers/OAuth/AuthorizationController.php:79
* @route '/oauth/authorize'
*/
approve.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::approve
* @see app/Http/Controllers/OAuth/AuthorizationController.php:79
* @route '/oauth/authorize'
*/
const approveForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: approve.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::approve
* @see app/Http/Controllers/OAuth/AuthorizationController.php:79
* @route '/oauth/authorize'
*/
approveForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: approve.url(options),
    method: 'post',
})

approve.form = approveForm

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::deny
* @see app/Http/Controllers/OAuth/AuthorizationController.php:97
* @route '/oauth/authorize'
*/
export const deny = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deny.url(options),
    method: 'delete',
})

deny.definition = {
    methods: ["delete"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["delete"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::deny
* @see app/Http/Controllers/OAuth/AuthorizationController.php:97
* @route '/oauth/authorize'
*/
deny.url = (options?: RouteQueryOptions) => {
    return deny.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::deny
* @see app/Http/Controllers/OAuth/AuthorizationController.php:97
* @route '/oauth/authorize'
*/
deny.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deny.url(options),
    method: 'delete',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::deny
* @see app/Http/Controllers/OAuth/AuthorizationController.php:97
* @route '/oauth/authorize'
*/
const denyForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: deny.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::deny
* @see app/Http/Controllers/OAuth/AuthorizationController.php:97
* @route '/oauth/authorize'
*/
denyForm.delete = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: deny.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

deny.form = denyForm

const authorizations = {
    authorize: Object.assign(authorize, authorize),
    approve: Object.assign(approve, approve),
    deny: Object.assign(deny, deny),
}

export default authorizations