import Fortify from './Fortify'
import Passkeys from './Passkeys'
import Mcp from './Mcp'
import Sanctum from './Sanctum'

const Laravel = {
    Fortify: Object.assign(Fortify, Fortify),
    Passkeys: Object.assign(Passkeys, Passkeys),
    Mcp: Object.assign(Mcp, Mcp),
    Sanctum: Object.assign(Sanctum, Sanctum),
}

export default Laravel