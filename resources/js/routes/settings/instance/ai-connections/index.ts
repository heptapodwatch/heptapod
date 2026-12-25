import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\EndAiConnectionController::__invoke
* @see app/Http/Controllers/Settings/EndAiConnectionController.php:15
* @route '/settings/instance/ai-connections/{connection}'
*/
export const end = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: end.url(args, options),
    method: 'delete',
})

end.definition = {
    methods: ["delete"],
    url: '/settings/instance/ai-connections/{connection}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \Heptapod\Http\Controllers\Settings\EndAiConnectionController::__invoke
* @see app/Http/Controllers/Settings/EndAiConnectionController.php:15
* @route '/settings/instance/ai-connections/{connection}'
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
* @see \Heptapod\Http\Controllers\Settings\EndAiConnectionController::__invoke
* @see app/Http/Controllers/Settings/EndAiConnectionController.php:15
* @route '/settings/instance/ai-connections/{connection}'
*/
end.delete = (args: { connection: string | number } | [connection: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: end.url(args, options),
    method: 'delete',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EndAiConnectionController::__invoke
* @see app/Http/Controllers/Settings/EndAiConnectionController.php:15
* @route '/settings/instance/ai-connections/{connection}'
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
* @see \Heptapod\Http\Controllers\Settings\EndAiConnectionController::__invoke
* @see app/Http/Controllers/Settings/EndAiConnectionController.php:15
* @route '/settings/instance/ai-connections/{connection}'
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

const aiConnections = {
    end: Object.assign(end, end),
}

export default aiConnections