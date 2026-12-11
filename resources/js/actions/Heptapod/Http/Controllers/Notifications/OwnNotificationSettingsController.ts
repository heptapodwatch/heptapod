import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/settings/notifications/data',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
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

const OwnNotificationSettingsController = { show }

export default OwnNotificationSettingsController