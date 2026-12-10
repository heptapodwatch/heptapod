import apiTokens from './api-tokens'
import notifications from './notifications'
import members from './members'
import importMethod from './import'
import alerts from './alerts'

const settings = {
    apiTokens: Object.assign(apiTokens, apiTokens),
    notifications: Object.assign(notifications, notifications),
    members: Object.assign(members, members),
    import: Object.assign(importMethod, importMethod),
    alerts: Object.assign(alerts, alerts),
}

export default settings