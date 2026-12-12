import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
const SystemDatabaseController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: SystemDatabaseController.url(options),
    method: 'get',
})

SystemDatabaseController.definition = {
    methods: ["get","head"],
    url: '/system/database',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
SystemDatabaseController.url = (options?: RouteQueryOptions) => {
    return SystemDatabaseController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
SystemDatabaseController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: SystemDatabaseController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
SystemDatabaseController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: SystemDatabaseController.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
const SystemDatabaseControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: SystemDatabaseController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
SystemDatabaseControllerForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: SystemDatabaseController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
SystemDatabaseControllerForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: SystemDatabaseController.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

SystemDatabaseController.form = SystemDatabaseControllerForm

export default SystemDatabaseController