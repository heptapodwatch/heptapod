import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
export const canary = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: canary.url(options),
    method: 'post',
})

canary.definition = {
    methods: ["post"],
    url: '/mail/canary',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
canary.url = (options?: RouteQueryOptions) => {
    return canary.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
canary.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: canary.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
const canaryForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: canary.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
canaryForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: canary.url(options),
    method: 'post',
})

canary.form = canaryForm

const mail = {
    canary: Object.assign(canary, canary),
}

export default mail