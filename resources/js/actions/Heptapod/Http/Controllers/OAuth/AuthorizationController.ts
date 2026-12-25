import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::show
* @see app/Http/Controllers/OAuth/AuthorizationController.php:36
* @route '/oauth/authorize'
*/
showForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

show.form = showForm

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::store
* @see app/Http/Controllers/OAuth/AuthorizationController.php:73
* @route '/oauth/authorize'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::store
* @see app/Http/Controllers/OAuth/AuthorizationController.php:73
* @route '/oauth/authorize'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::store
* @see app/Http/Controllers/OAuth/AuthorizationController.php:73
* @route '/oauth/authorize'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::store
* @see app/Http/Controllers/OAuth/AuthorizationController.php:73
* @route '/oauth/authorize'
*/
const storeForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::store
* @see app/Http/Controllers/OAuth/AuthorizationController.php:73
* @route '/oauth/authorize'
*/
storeForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

store.form = storeForm

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::destroy
* @see app/Http/Controllers/OAuth/AuthorizationController.php:85
* @route '/oauth/authorize'
*/
export const destroy = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/oauth/authorize',
} satisfies RouteDefinition<["delete"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::destroy
* @see app/Http/Controllers/OAuth/AuthorizationController.php:85
* @route '/oauth/authorize'
*/
destroy.url = (options?: RouteQueryOptions) => {
    return destroy.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::destroy
* @see app/Http/Controllers/OAuth/AuthorizationController.php:85
* @route '/oauth/authorize'
*/
destroy.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::destroy
* @see app/Http/Controllers/OAuth/AuthorizationController.php:85
* @route '/oauth/authorize'
*/
const destroyForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: destroy.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\AuthorizationController::destroy
* @see app/Http/Controllers/OAuth/AuthorizationController.php:85
* @route '/oauth/authorize'
*/
destroyForm.delete = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: destroy.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

destroy.form = destroyForm

const AuthorizationController = { show, store, destroy }

export default AuthorizationController