import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../wayfinder'
import healthC4695b from './health'
import runs from './runs'
import updates from './updates'
import backups from './backups'
import settings from './settings'
import canaryMail from './canary-mail'
import email from './email'
/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
export const health = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: health.url(options),
    method: 'get',
})

health.definition = {
    methods: ["get","head"],
    url: '/system',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
health.url = (options?: RouteQueryOptions) => {
    return health.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
health.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: health.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
health.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: health.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
const healthForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: health.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
healthForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: health.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemHealthController::health
* @see app/Http/Controllers/Settings/SystemHealthController.php:28
* @route '/system'
*/
healthForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: health.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

health.form = healthForm

const system = {
    health: Object.assign(health, healthC4695b),
    runs: Object.assign(runs, runs),
    updates: Object.assign(updates, updates),
    backups: Object.assign(backups, backups),
    settings: Object.assign(settings, settings),
    canaryMail: Object.assign(canaryMail, canaryMail),
    email: Object.assign(email, email),
}

export default system