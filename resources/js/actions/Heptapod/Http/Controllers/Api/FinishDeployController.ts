import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\Api\FinishDeployController::__invoke
* @see app/Http/Controllers/Api/FinishDeployController.php:22
* @route '/api/deploys/{deploy}/finish'
*/
const FinishDeployController = (args: { deploy: number | { id: number } } | [deploy: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: FinishDeployController.url(args, options),
    method: 'post',
})

FinishDeployController.definition = {
    methods: ["post"],
    url: '/api/deploys/{deploy}/finish',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\Api\FinishDeployController::__invoke
* @see app/Http/Controllers/Api/FinishDeployController.php:22
* @route '/api/deploys/{deploy}/finish'
*/
FinishDeployController.url = (args: { deploy: number | { id: number } } | [deploy: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { deploy: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { deploy: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            deploy: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        deploy: typeof args.deploy === 'object'
        ? args.deploy.id
        : args.deploy,
    }

    return FinishDeployController.definition.url
            .replace('{deploy}', parsedArgs.deploy.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\Api\FinishDeployController::__invoke
* @see app/Http/Controllers/Api/FinishDeployController.php:22
* @route '/api/deploys/{deploy}/finish'
*/
FinishDeployController.post = (args: { deploy: number | { id: number } } | [deploy: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: FinishDeployController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\FinishDeployController::__invoke
* @see app/Http/Controllers/Api/FinishDeployController.php:22
* @route '/api/deploys/{deploy}/finish'
*/
const FinishDeployControllerForm = (args: { deploy: number | { id: number } } | [deploy: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: FinishDeployController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\Api\FinishDeployController::__invoke
* @see app/Http/Controllers/Api/FinishDeployController.php:22
* @route '/api/deploys/{deploy}/finish'
*/
FinishDeployControllerForm.post = (args: { deploy: number | { id: number } } | [deploy: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: FinishDeployController.url(args, options),
    method: 'post',
})

FinishDeployController.form = FinishDeployControllerForm

export default FinishDeployController