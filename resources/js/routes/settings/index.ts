import apiTokens from './api-tokens'
import aiApps from './ai-apps'
import alerts from './alerts'
import notifications from './notifications'
import members from './members'
import importMethod from './import'
import instance from './instance'
import canaryMail from './canary-mail'
import email from './email'

const settings = {
    apiTokens: Object.assign(apiTokens, apiTokens),
    aiApps: Object.assign(aiApps, aiApps),
    alerts: Object.assign(alerts, alerts),
    notifications: Object.assign(notifications, notifications),
    members: Object.assign(members, members),
    import: Object.assign(importMethod, importMethod),
    instance: Object.assign(instance, instance),
    canaryMail: Object.assign(canaryMail, canaryMail),
    email: Object.assign(email, email),
}

export default settings