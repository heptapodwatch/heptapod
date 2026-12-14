<?php

declare(strict_types=1);

namespace Heptapod\Http\Requests;

use Heptapod\Actions\StartDeploy;
use Heptapod\Concerns\AlertSensitivityValidationRules;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Enum;

final class UpdateSiteAlertSensitivityRequest extends FormRequest
{
    use AlertSensitivityValidationRules;

    public function authorize(): bool
    {
        $site = $this->route('site');

        return $site instanceof Site && (Gate::allows('update', $site) || ($this->has('client_id') && Gate::allows('move', $site)));
    }

    /** @return array<string, list<string|Enum>> */
    public function rules(): array
    {
        $site = $this->route('site');
        if (! $site instanceof Site) {
            throw new \LogicException('Site timing validation requires a bound site.');
        }

        // Switched off, the deploy grace answers like an unknown site setting (UpdateSite).
        return [...$this->alertSensitivityRules($site->alert_after_minutes, true),
            ...(InstanceFeature::Deploys->enabled() ? ['deploy_grace_minutes' => ['sometimes', 'required', 'integer', 'between:0,'.StartDeploy::MaxGraceMinutes]] : [])];
    }
}
