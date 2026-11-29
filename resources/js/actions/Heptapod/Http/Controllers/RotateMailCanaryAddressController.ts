import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
const RotateMailCanaryAddressController = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RotateMailCanaryAddressController.url(args, options),
    method: 'post',
})

RotateMailCanaryAddressController.definition = {
    methods: ["post"],
    url: '/sites/{site}/checks/{check}/mail-address/rotate',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
RotateMailCanaryAddressController.url = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            site: args[0],
            check: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        site: args.site,
        check: args.check,
    }

    return RotateMailCanaryAddressController.definition.url
            .replace('{site}', parsedArgs.site.toString())
            .replace('{check}', parsedArgs.check.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
RotateMailCanaryAddressController.post = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RotateMailCanaryAddressController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
const RotateMailCanaryAddressControllerForm = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: RotateMailCanaryAddressController.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
RotateMailCanaryAddressControllerForm.post = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: RotateMailCanaryAddressController.url(args, options),
    method: 'post',
})

RotateMailCanaryAddressController.form = RotateMailCanaryAddressControllerForm

export default RotateMailCanaryAddressController