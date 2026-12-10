import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
export const edit = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

edit.definition = {
    methods: ["get","head"],
    url: '/system/settings/email',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
edit.url = (options?: RouteQueryOptions) => {
    return edit.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
edit.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
edit.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: edit.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
const editForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
*/
editForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: edit.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::edit
* @see app/Http/Controllers/Settings/EmailController.php:21
* @route '/system/settings/email'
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
* @see \Heptapod\Http\Controllers\Settings\EmailController::update
* @see app/Http/Controllers/Settings/EmailController.php:32
* @route '/system/settings/email'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/system/settings/email',
} satisfies RouteDefinition<["patch"]>

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::update
* @see app/Http/Controllers/Settings/EmailController.php:32
* @route '/system/settings/email'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::update
* @see app/Http/Controllers/Settings/EmailController.php:32
* @route '/system/settings/email'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailController::update
* @see app/Http/Controllers/Settings/EmailController.php:32
* @route '/system/settings/email'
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
* @see \Heptapod\Http\Controllers\Settings\EmailController::update
* @see app/Http/Controllers/Settings/EmailController.php:32
* @route '/system/settings/email'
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

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
export const preview = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: preview.url(options),
    method: 'get',
})

preview.definition = {
    methods: ["get","head"],
    url: '/system/settings/email/preview',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
preview.url = (options?: RouteQueryOptions) => {
    return preview.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
preview.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: preview.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
preview.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: preview.url(options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
const previewForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: preview.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
previewForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: preview.url(options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailPreviewController::__invoke
* @see app/Http/Controllers/Settings/EmailPreviewController.php:26
* @route '/system/settings/email/preview'
*/
previewForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: preview.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

preview.form = previewForm

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
export const logo = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: logo.url(args, options),
    method: 'get',
})

logo.definition = {
    methods: ["get","head"],
    url: '/system/settings/email/logo/{variant}/{file}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
logo.url = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            variant: args[0],
            file: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        variant: args.variant,
        file: args.file,
    }

    return logo.definition.url
            .replace('{variant}', parsedArgs.variant.toString())
            .replace('{file}', parsedArgs.file.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
logo.get = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: logo.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
logo.head = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: logo.url(args, options),
    method: 'head',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
const logoForm = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: logo.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
logoForm.get = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: logo.url(args, options),
    method: 'get',
})

/**
* @see \Heptapod\Http\Controllers\Settings\EmailLogoController::__invoke
* @see app/Http/Controllers/Settings/EmailLogoController.php:16
* @route '/system/settings/email/logo/{variant}/{file}'
*/
logoForm.head = (args: { variant: string | number, file: string | number } | [variant: string | number, file: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: logo.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

logo.form = logoForm

const email = {
    edit: Object.assign(edit, edit),
    update: Object.assign(update, update),
    preview: Object.assign(preview, preview),
    logo: Object.assign(logo, logo),
}

export default email