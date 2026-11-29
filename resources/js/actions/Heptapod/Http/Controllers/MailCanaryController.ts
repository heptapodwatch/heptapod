import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
const MailCanaryController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MailCanaryController.url(options),
    method: 'post',
})

MailCanaryController.definition = {
    methods: ["post"],
    url: '/mail/canary',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
MailCanaryController.url = (options?: RouteQueryOptions) => {
    return MailCanaryController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
MailCanaryController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MailCanaryController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
const MailCanaryControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: MailCanaryController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\MailCanaryController::__invoke
* @see app/Http/Controllers/MailCanaryController.php:45
* @route '/mail/canary'
*/
MailCanaryControllerForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: MailCanaryController.url(options),
    method: 'post',
})

MailCanaryController.form = MailCanaryControllerForm

export default MailCanaryController