import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/api/deploys',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
const indexForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
indexForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::index
* @see app/Http/Controllers/Api/DeployController.php:28
* @route '/api/deploys'
*/
indexForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

index.form = indexForm

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::store
* @see app/Http/Controllers/Api/DeployController.php:40
* @route '/api/deploys'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/api/deploys',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::store
* @see app/Http/Controllers/Api/DeployController.php:40
* @route '/api/deploys'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::store
* @see app/Http/Controllers/Api/DeployController.php:40
* @route '/api/deploys'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::store
* @see app/Http/Controllers/Api/DeployController.php:40
* @route '/api/deploys'
*/
const storeForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\DeployController::store
* @see app/Http/Controllers/Api/DeployController.php:40
* @route '/api/deploys'
*/
storeForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

store.form = storeForm

const DeployController = { index, store }

export default DeployController