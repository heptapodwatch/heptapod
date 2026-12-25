import ProfileController from './ProfileController'
import SecurityController from './SecurityController'
import ApiTokensController from './ApiTokensController'
import AlertsController from './AlertsController'
import MembersController from './MembersController'
import InvitationResendController from './InvitationResendController'
import InvitationRevokeController from './InvitationRevokeController'
import ImportOhDearController from './ImportOhDearController'
import PlanOhDearImportController from './PlanOhDearImportController'
import StartOhDearImportController from './StartOhDearImportController'
import RetryOhDearImportController from './RetryOhDearImportController'
import InstanceController from './InstanceController'
import EndAiConnectionController from './EndAiConnectionController'
import CanaryMailSecretController from './CanaryMailSecretController'
import EmailController from './EmailController'
import EmailPreviewController from './EmailPreviewController'
import EmailLogoController from './EmailLogoController'
import SystemHealthController from './SystemHealthController'
import SystemDatabaseController from './SystemDatabaseController'
import UpdateStatusController from './UpdateStatusController'
import BackupController from './BackupController'

const Settings = {
    ProfileController: Object.assign(ProfileController, ProfileController),
    SecurityController: Object.assign(SecurityController, SecurityController),
    ApiTokensController: Object.assign(ApiTokensController, ApiTokensController),
    AlertsController: Object.assign(AlertsController, AlertsController),
    MembersController: Object.assign(MembersController, MembersController),
    InvitationResendController: Object.assign(InvitationResendController, InvitationResendController),
    InvitationRevokeController: Object.assign(InvitationRevokeController, InvitationRevokeController),
    ImportOhDearController: Object.assign(ImportOhDearController, ImportOhDearController),
    PlanOhDearImportController: Object.assign(PlanOhDearImportController, PlanOhDearImportController),
    StartOhDearImportController: Object.assign(StartOhDearImportController, StartOhDearImportController),
    RetryOhDearImportController: Object.assign(RetryOhDearImportController, RetryOhDearImportController),
    InstanceController: Object.assign(InstanceController, InstanceController),
    EndAiConnectionController: Object.assign(EndAiConnectionController, EndAiConnectionController),
    CanaryMailSecretController: Object.assign(CanaryMailSecretController, CanaryMailSecretController),
    EmailController: Object.assign(EmailController, EmailController),
    EmailPreviewController: Object.assign(EmailPreviewController, EmailPreviewController),
    EmailLogoController: Object.assign(EmailLogoController, EmailLogoController),
    SystemHealthController: Object.assign(SystemHealthController, SystemHealthController),
    SystemDatabaseController: Object.assign(SystemDatabaseController, SystemDatabaseController),
    UpdateStatusController: Object.assign(UpdateStatusController, UpdateStatusController),
    BackupController: Object.assign(BackupController, BackupController),
}

export default Settings