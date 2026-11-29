import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
export const rotate = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rotate.url(args, options),
    method: 'post',
})

rotate.definition = {
    methods: ["post"],
    url: '/sites/{site}/checks/{check}/mail-address/rotate',
} satisfies RouteDefinition<["post"]>

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
rotate.url = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions) => {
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

    return rotate.definition.url
            .replace('{site}', parsedArgs.site.toString())
            .replace('{check}', parsedArgs.check.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
rotate.post = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rotate.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
const rotateForm = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: rotate.url(args, options),
    method: 'post',
})

/**
* @see \Heptapod\Http\Controllers\RotateMailCanaryAddressController::__invoke
* @see app/Http/Controllers/RotateMailCanaryAddressController.php:18
* @route '/sites/{site}/checks/{check}/mail-address/rotate'
*/
rotateForm.post = (args: { site: string | number, check: string | number } | [site: string | number, check: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: rotate.url(args, options),
    method: 'post',
})

rotate.form = rotateForm

const mailAddress = {
    rotate: Object.assign(rotate, rotate),
}

export default mailAddress