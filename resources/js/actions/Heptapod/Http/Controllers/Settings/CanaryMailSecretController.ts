import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
const CanaryMailSecretController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: CanaryMailSecretController.url(options),
    method: 'post',
})

CanaryMailSecretController.definition = {
    methods: ["post"],
    url: '/system/settings/canary-mail/secret',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
CanaryMailSecretController.url = (options?: RouteQueryOptions) => {
    return CanaryMailSecretController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
CanaryMailSecretController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: CanaryMailSecretController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
const CanaryMailSecretControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: CanaryMailSecretController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
CanaryMailSecretControllerForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: CanaryMailSecretController.url(options),
    method: 'post',
})

CanaryMailSecretController.form = CanaryMailSecretControllerForm

export default CanaryMailSecretController