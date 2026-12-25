import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
export const edit = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

edit.definition = {
    methods: ["get","head"],
    url: '/settings/ai-apps',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
edit.url = (options?: RouteQueryOptions) => {
    return edit.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
edit.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
edit.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: edit.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
const editForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
editForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::edit
* @see app/Http/Controllers/Settings/AiAppsController.php:27
* @route '/settings/ai-apps'
*/
editForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: edit.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

edit.form = editForm

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::end
* @see app/Http/Controllers/Settings/AiAppsController.php:52
* @route '/settings/ai-apps/{connection}'
*/
export const end = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: end.url(args, options),
    method: 'delete',
})

end.definition = {
    methods: ["delete"],
    url: '/settings/ai-apps/{connection}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::end
* @see app/Http/Controllers/Settings/AiAppsController.php:52
* @route '/settings/ai-apps/{connection}'
*/
end.url = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { connection: args }
    }

    if (Array.isArray(args)) {
        args = {
            connection: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        connection: args.connection,
    }

    return end.definition.url
            .replace('{connection}', parsedArgs.connection.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::end
* @see app/Http/Controllers/Settings/AiAppsController.php:52
* @route '/settings/ai-apps/{connection}'
*/
end.delete = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: end.url(args, options),
    method: 'delete',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::end
* @see app/Http/Controllers/Settings/AiAppsController.php:52
* @route '/settings/ai-apps/{connection}'
*/
const endForm = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: end.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::end
* @see app/Http/Controllers/Settings/AiAppsController.php:52
* @route '/settings/ai-apps/{connection}'
*/
endForm.delete = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: end.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'DELETE',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

end.form = endForm

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::update
* @see app/Http/Controllers/Settings/AiAppsController.php:42
* @route '/settings/ai-apps'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/ai-apps',
} satisfies RouteDefinition<["patch"]>

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::update
* @see app/Http/Controllers/Settings/AiAppsController.php:42
* @route '/settings/ai-apps'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::update
* @see app/Http/Controllers/Settings/AiAppsController.php:42
* @route '/settings/ai-apps'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

/**
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::update
* @see app/Http/Controllers/Settings/AiAppsController.php:42
* @route '/settings/ai-apps'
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
* @see \Heptapod\Http\Controllers\Settings\AiAppsController::update
* @see app/Http/Controllers/Settings/AiAppsController.php:42
* @route '/settings/ai-apps'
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

const aiApps = {
    edit: Object.assign(edit, edit),
    end: Object.assign(end, end),
    update: Object.assign(update, update),
}

export default aiApps