import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
const IncidentPermalinkController = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: IncidentPermalinkController.url(args, options),
    method: 'get',
})

IncidentPermalinkController.definition = {
    methods: ["get","head"],
    url: '/incidents/{incident}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
IncidentPermalinkController.url = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { incident: args }
    }

    if (Array.isArray(args)) {
        args = {
            incident: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        incident: args.incident,
    }

    return IncidentPermalinkController.definition.url
            .replace('{incident}', parsedArgs.incident.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
IncidentPermalinkController.get = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: IncidentPermalinkController.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
IncidentPermalinkController.head = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: IncidentPermalinkController.url(args, options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
const IncidentPermalinkControllerForm = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: IncidentPermalinkController.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
IncidentPermalinkControllerForm.get = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: IncidentPermalinkController.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\IncidentPermalinkController::__invoke
* @see app/Http/Controllers/IncidentPermalinkController.php:19
* @route '/incidents/{incident}'
*/
IncidentPermalinkControllerForm.head = (args: { incident: string | number } | [incident: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: IncidentPermalinkController.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

IncidentPermalinkController.form = IncidentPermalinkControllerForm

export default IncidentPermalinkController