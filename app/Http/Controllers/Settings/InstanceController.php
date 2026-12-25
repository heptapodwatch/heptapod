<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Actions\SaveInstanceSettings;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Mail\MailDesign;
use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\InstancePageData;
use Heptapod\Data\Ui\InstanceSettingsData;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Queries\AiConnectionsReader;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InstanceController extends Controller
{
    public function edit(InstanceSettings $settings, AiConnectionsReader $reader): Response
    {
        $connections = $reader->read();

        return Inertia::render('settings/instance', new InstancePageData(
            instancePage: InstanceSettingsData::current($settings),
            connections: array_values($connections->items()),
            connections_pagination: PaginationData::fromPaginator($connections),
        ));
    }

    public function show(InstanceSettings $settings): JsonResponse
    {
        return response()->json(InstanceSettingsData::current($settings));
    }

    public function update(Request $request, SaveInstanceSettings $save): JsonResponse|RedirectResponse
    {
        /** @var array{name: string, mail_design?: string, timezone?: string, features?: array<value-of<InstanceFeature>, bool>, ai_connections?: bool, canary_mail_address?: string|null} $data */
        $data = Validator::make($request->all(), ['name' => ['required', 'string', 'max:120'], 'mail_design' => ['sometimes', 'required', Rule::enum(MailDesign::class)],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'features' => ['sometimes', 'array:'.implode(',', array_column(InstanceFeature::cases(), 'value'))], 'features.*' => ['boolean:strict'],
            'ai_connections' => ['sometimes', 'boolean:strict'],
            // A plus in the local part would make the check's subaddress ambiguous.
            'canary_mail_address' => ['sometimes', 'nullable', 'string', 'max:200', 'email:strict', 'not_regex:/\+.*@/']],
            ['canary_mail_address.not_regex' => __('instance.canary_mail.no_plus')],
            ['mail_design' => __('instance.mail_design.label'), 'canary_mail_address' => __('instance.canary_mail.address')])->validate();
        $save($data['name'], isset($data['mail_design']) ? MailDesign::from($data['mail_design']) : null, $data['timezone'] ?? null, $data['features'] ?? [],
            array_key_exists('canary_mail_address', $data) ? $data['canary_mail_address'] : false, $data['ai_connections'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['name' => $data['name'], 'mail_design' => app(InstanceSettings::class)->mail_design->value]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Instance settings saved.')]);

        return to_route('settings.instance.edit');
    }
}
