import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
import team from './team'
/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
export const data = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: data.url(options),
    method: 'get',
})

data.definition = {
    methods: ["get","head"],
    url: '/settings/notifications/data',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
data.url = (options?: RouteQueryOptions) => {
    return data.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
data.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
data.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: data.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
const dataForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
*/
dataForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: data.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController::data
* @see app/Http/Controllers/Notifications/OwnNotificationSettingsController.php:16
* @route '/settings/notifications/data'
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

const notifications = {
    data: Object.assign(data, data),
    team: Object.assign(team, team),
}

export default notifications