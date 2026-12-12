import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../wayfinder'
import server from './server'
import healthC4695b from './health'
import runs from './runs'
import updates from './updates'
import backups from './backups'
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

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
export const database = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: database.url(options),
    method: 'get',
})

database.definition = {
    methods: ["get","head"],
    url: '/system/database',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
database.url = (options?: RouteQueryOptions) => {
    return database.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
database.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: database.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
database.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: database.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
const databaseForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: database.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
databaseForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: database.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\SystemDatabaseController::__invoke
* @see app/Http/Controllers/Settings/SystemDatabaseController.php:18
* @route '/system/database'
*/
databaseForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: database.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

database.form = databaseForm

const system = {
    server: Object.assign(server, server),
    health: Object.assign(health, healthC4695b),
    runs: Object.assign(runs, runs),
    database: Object.assign(database, database),
    updates: Object.assign(updates, updates),
    backups: Object.assign(backups, backups),
}

export default system