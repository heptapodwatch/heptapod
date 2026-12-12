import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/system/server',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::show
* @see addons/servers/src/Http/HostServerController.php:31
* @route '/system/server'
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

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::update
* @see addons/servers/src/Http/HostServerController.php:53
* @route '/system/server'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/system/server',
} satisfies RouteDefinition<["patch"]>

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::update
* @see addons/servers/src/Http/HostServerController.php:53
* @route '/system/server'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::update
* @see addons/servers/src/Http/HostServerController.php:53
* @route '/system/server'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::update
* @see addons/servers/src/Http/HostServerController.php:53
* @route '/system/server'
*/
const updateForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: update.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'PATCH',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \Heptapod\Addons\Servers\Http\HostServerController::update
* @see addons/servers/src/Http/HostServerController.php:53
* @route '/system/server'
*/
updateForm.patch = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: update.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'PATCH',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

update.form = updateForm

const server = {
    show: Object.assign(show, show),
    update: Object.assign(update, update),
}

export default server