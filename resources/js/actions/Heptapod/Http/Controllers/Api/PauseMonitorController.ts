import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Api\PauseMonitorController::__invoke
* @see app/Http/Controllers/Api/PauseMonitorController.php:27
* @route '/api/monitors/{monitor}/pause'
*/
const PauseMonitorController = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: PauseMonitorController.url(args, options),
    method: 'post',
})

PauseMonitorController.definition = {
    methods: ["post"],
    url: '/api/monitors/{monitor}/pause',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Api\PauseMonitorController::__invoke
* @see app/Http/Controllers/Api/PauseMonitorController.php:27
* @route '/api/monitors/{monitor}/pause'
*/
PauseMonitorController.url = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { monitor: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { monitor: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            monitor: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        monitor: typeof args.monitor === 'object'
        ? args.monitor.id
        : args.monitor,
    }

    return PauseMonitorController.definition.url
            .replace('{monitor}', parsedArgs.monitor.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\PauseMonitorController::__invoke
* @see app/Http/Controllers/Api/PauseMonitorController.php:27
* @route '/api/monitors/{monitor}/pause'
*/
PauseMonitorController.post = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: PauseMonitorController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\PauseMonitorController::__invoke
* @see app/Http/Controllers/Api/PauseMonitorController.php:27
* @route '/api/monitors/{monitor}/pause'
*/
const PauseMonitorControllerForm = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: PauseMonitorController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\PauseMonitorController::__invoke
* @see app/Http/Controllers/Api/PauseMonitorController.php:27
* @route '/api/monitors/{monitor}/pause'
*/
PauseMonitorControllerForm.post = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: PauseMonitorController.url(args, options),
    method: 'post',
})

PauseMonitorController.form = PauseMonitorControllerForm

export default PauseMonitorController