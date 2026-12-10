import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
const StatusController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: StatusController.url(options),
    method: 'get',
})

StatusController.definition = {
    methods: ["get","head"],
    url: '/status',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
StatusController.url = (options?: RouteQueryOptions) => {
    return StatusController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
StatusController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: StatusController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
StatusController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: StatusController.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
const StatusControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: StatusController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
StatusControllerForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: StatusController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\StatusController::__invoke
* @see app/Http/Controllers/StatusController.php:33
* @route '/status'
*/
StatusControllerForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: StatusController.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

StatusController.form = StatusControllerForm

export default StatusController