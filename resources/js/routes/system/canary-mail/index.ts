import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
export const secret = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: secret.url(options),
    method: 'post',
})

secret.definition = {
    methods: ["post"],
    url: '/system/settings/canary-mail/secret',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
secret.url = (options?: RouteQueryOptions) => {
    return secret.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
secret.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: secret.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
const secretForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: secret.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Settings\CanaryMailSecretController::__invoke
* @see app/Http/Controllers/Settings/CanaryMailSecretController.php:14
* @route '/system/settings/canary-mail/secret'
*/
secretForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: secret.url(options),
    method: 'post',
})

secret.form = secretForm

const canaryMail = {
    secret: Object.assign(secret, secret),
}

export default canaryMail