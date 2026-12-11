import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/settings/notifications/team/data',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController::show
* @see app/Http/Controllers/Notifications/TeamNotificationSettingsController.php:16
* @route '/settings/notifications/team/data'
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

const TeamNotificationSettingsController = { show }

export default TeamNotificationSettingsController