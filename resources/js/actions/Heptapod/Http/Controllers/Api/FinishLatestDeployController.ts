import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Api\FinishLatestDeployController::__invoke
* @see app/Http/Controllers/Api/FinishLatestDeployController.php:26
* @route '/api/deploys/latest/finish'
*/
const FinishLatestDeployController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: FinishLatestDeployController.url(options),
    method: 'post',
})

FinishLatestDeployController.definition = {
    methods: ["post"],
    url: '/api/deploys/latest/finish',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Api\FinishLatestDeployController::__invoke
* @see app/Http/Controllers/Api/FinishLatestDeployController.php:26
* @route '/api/deploys/latest/finish'
*/
FinishLatestDeployController.url = (options?: RouteQueryOptions) => {
    return FinishLatestDeployController.definition.url + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\FinishLatestDeployController::__invoke
* @see app/Http/Controllers/Api/FinishLatestDeployController.php:26
* @route '/api/deploys/latest/finish'
*/
FinishLatestDeployController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: FinishLatestDeployController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\FinishLatestDeployController::__invoke
* @see app/Http/Controllers/Api/FinishLatestDeployController.php:26
* @route '/api/deploys/latest/finish'
*/
const FinishLatestDeployControllerForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: FinishLatestDeployController.url(options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\FinishLatestDeployController::__invoke
* @see app/Http/Controllers/Api/FinishLatestDeployController.php:26
* @route '/api/deploys/latest/finish'
*/
FinishLatestDeployControllerForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: FinishLatestDeployController.url(options),
    method: 'post',
})

FinishLatestDeployController.form = FinishLatestDeployControllerForm

export default FinishLatestDeployController