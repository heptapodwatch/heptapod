import AuthorizationController from './AuthorizationController'
import TokenController from './TokenController'
import ClientController from './ClientController'

const OAuth = {
    AuthorizationController: Object.assign(AuthorizationController, AuthorizationController),
    TokenController: Object.assign(TokenController, TokenController),
    ClientController: Object.assign(ClientController, ClientController),
}

export default OAuth