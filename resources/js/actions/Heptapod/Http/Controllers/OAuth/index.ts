import AuthorizationController from './AuthorizationController'
import TokenController from './TokenController'

const OAuth = {
    AuthorizationController: Object.assign(AuthorizationController, AuthorizationController),
    TokenController: Object.assign(TokenController, TokenController),
}

export default OAuth