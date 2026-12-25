import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\OAuth\ClientController::store
* @see app/Http/Controllers/OAuth/ClientController.php:19
* @route '/oauth/register'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/oauth/register',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\OAuth\ClientController::store
* @see app/Http/Controllers/OAuth/ClientController.php:19
* @route '/oauth/register'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\OAuth\ClientController::store
* @see app/Http/Controllers/OAuth/ClientController.php:19
* @route '/oauth/register'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\ClientController::store
* @see app/Http/Controllers/OAuth/ClientController.php:19
* @route '/oauth/register'
*/
const storeForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\OAuth\ClientController::store
* @see app/Http/Controllers/OAuth/ClientController.php:19
* @route '/oauth/register'
*/
storeForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

store.form = storeForm

const ClientController = { store }

export default ClientController