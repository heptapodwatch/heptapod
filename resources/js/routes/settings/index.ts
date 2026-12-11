import apiTokens from './api-tokens'
import notifications from './notifications'
import members from './members'
import importMethod from './import'
import alerts from './alerts'
import instance from './instance'
import canaryMail from './canary-mail'
import email from './email'

const settings = {
    apiTokens: Object.assign(apiTokens, apiTokens),
    notifications: Object.assign(notifications, notifications),
    members: Object.assign(members, members),
    import: Object.assign(importMethod, importMethod),
    alerts: Object.assign(alerts, alerts),
    instance: Object.assign(instance, instance),
    canaryMail: Object.assign(canaryMail, canaryMail),
    email: Object.assign(email, email),
}

export default settings