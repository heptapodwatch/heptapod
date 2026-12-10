import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
export const data = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: data.url(options),
    method: 'get',
})

data.definition = {
    methods: ["get","head"],
    url: '/system/data',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
data.url = (options?: RouteQueryOptions) => {
    return data.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
data.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
data.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: data.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
const dataForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
dataForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::__invoke
* @see app/Http/Controllers/Settings/SystemHealthController.php:40
* @route '/system/data'
*/
dataForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: data.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

data.form = dataForm

const health = {
    data: Object.assign(data, data),
}

export default health