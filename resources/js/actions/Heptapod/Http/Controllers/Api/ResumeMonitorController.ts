import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Api\ResumeMonitorController::__invoke
* @see app/Http/Controllers/Api/ResumeMonitorController.php:24
* @route '/api/monitors/{monitor}/resume'
*/
const ResumeMonitorController = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ResumeMonitorController.url(args, options),
    method: 'post',
})

ResumeMonitorController.definition = {
    methods: ["post"],
    url: '/api/monitors/{monitor}/resume',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Api\ResumeMonitorController::__invoke
* @see app/Http/Controllers/Api/ResumeMonitorController.php:24
* @route '/api/monitors/{monitor}/resume'
*/
ResumeMonitorController.url = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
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

    return ResumeMonitorController.definition.url
            .replace('{monitor}', parsedArgs.monitor.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\ResumeMonitorController::__invoke
* @see app/Http/Controllers/Api/ResumeMonitorController.php:24
* @route '/api/monitors/{monitor}/resume'
*/
ResumeMonitorController.post = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ResumeMonitorController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\ResumeMonitorController::__invoke
* @see app/Http/Controllers/Api/ResumeMonitorController.php:24
* @route '/api/monitors/{monitor}/resume'
*/
const ResumeMonitorControllerForm = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: ResumeMonitorController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\ResumeMonitorController::__invoke
* @see app/Http/Controllers/Api/ResumeMonitorController.php:24
* @route '/api/monitors/{monitor}/resume'
*/
ResumeMonitorControllerForm.post = (args: { monitor: number | { id: number } } | [monitor: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: ResumeMonitorController.url(args, options),
    method: 'post',
})

ResumeMonitorController.form = ResumeMonitorControllerForm

export default ResumeMonitorController