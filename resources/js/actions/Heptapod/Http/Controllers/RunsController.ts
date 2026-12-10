import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
const RunsController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: RunsController.url(options),
    method: 'get',
})

RunsController.definition = {
    methods: ["get","head"],
    url: '/system/runs',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
RunsController.url = (options?: RouteQueryOptions) => {
    return RunsController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
RunsController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: RunsController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
RunsController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: RunsController.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
const RunsControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: RunsController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
RunsControllerForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: RunsController.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\RunsController::__invoke
* @see app/Http/Controllers/RunsController.php:30
* @route '/system/runs'
*/
RunsControllerForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: RunsController.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

RunsController.form = RunsControllerForm

export default RunsController