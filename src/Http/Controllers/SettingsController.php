<?php

declare(strict_types=1);

namespace CorePanelTenancy\Http\Controllers;

use CorePanel\Domain\ApiToken\Actions\ListApiTokensAction;
use CorePanel\Domain\Setting\Actions\GetSettingsGroupAction;
use CorePanel\Domain\Setting\Actions\UpdateSettingsGroupAction;
use CorePanel\Http\Requests\UpdateSettingsRequest;
use CorePanel\Http\Requests\UpdateStyleSettingsRequest;
use CorePanel\Models\NotificationDelivery;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Api\ApiTokenAbilityOptions;
use CorePanel\Support\Config\CorePanelConfig;
use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Settings\SettingsIndexRoute;
use CorePanel\Support\Settings\SettingsSchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class SettingsController extends Controller
{
    public function __construct(
        private readonly CorePanelConfig $corePanel,
        private readonly GetSettingsGroupAction $getSettingsGroup,
        private readonly UpdateSettingsGroupAction $updateSettingsGroup,
        private readonly ListApiTokensAction $listApiTokens,
        private readonly ActivityLogService $activityLog,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()?->canAny(['settings.view', 'settings.update']) ?? false, 403);

        return Inertia::render('Settings/Index', [
            'apiTokenManager' => $this->apiTokenManagerPayload($request),
            'currentGroup' => (string) $request->query('tab', 'general'),
            'groups' => $this->groupsPayload($request),
            'mailServerSettings' => app(MailServerSettings::class)->payload(),
            'mailTestRecipient' => $request->user()->getAttribute('email'),
            'notificationSettings' => app(NotificationSettings::class)->payload(),
            'notificationDeliveries' => NotificationDelivery::query()->latest()->limit(10)->get(['id', 'channel', 'status', 'last_error', 'created_at', 'sent_at']),
        ]);
    }

    public function update(UpdateSettingsRequest $request, string $group): HttpResponse
    {
        $actor = $request->user();
        abort_if($actor === null || ! $actor->can('settings.update'), 403);

        $definition = SettingsSchema::group($group);
        abort_if($definition === null, 404);

        $payload = $this->groupPayloadFromValues(
            $group,
            (array) $request->validated('values', []),
            $actor->can('settings.view'),
        );

        $previousInstallButton = $group === 'general' && isset($payload['pwa_install_button'])
            ? (bool) ($this->getSettingsGroup->execute($group)['pwa_install_button'] ?? config('pwa.install-button', false))
            : null;

        $updated = $this->updateSettingsGroup->execute($group, $payload);
        $installButtonChanged = $previousInstallButton !== null
            && $updated['pwa_install_button'] !== $previousInstallButton;

        $this->activityLog
            ->withCauser($request->user())
            ->log($request->user(), 'settings.updated', [
                'group' => $group,
                'keys' => array_keys($updated),
            ]);

        $tab = match ($group) {
            'i18n' => 'general',
            'ui' => 'appearance',
            default => $group,
        };

        $redirect = redirect()
            ->route(app(SettingsIndexRoute::class)->name($request), ['tab' => $tab])
            ->with('status', __('core-panel::settings.messages.saved'));

        // The PWA prompt is rendered outside Inertia's application root.
        return $installButtonChanged ? Inertia::location($redirect) : $redirect;
    }

    public function updateStyles(UpdateStyleSettingsRequest $request): RedirectResponse
    {
        abort_unless($request->user()?->can('settings.update') ?? false, 403);

        $values = (array) $request->validated('values', []);

        $updatedAppearance = $this->updateSettingsGroup->execute(
            'appearance',
            $this->groupPayloadFromValues('appearance', $values),
        );
        $updatedUi = $this->updateSettingsGroup->execute(
            'ui',
            $this->groupPayloadFromValues('ui', $values),
        );

        $this->activityLog
            ->withCauser($request->user())
            ->log($request->user(), 'settings.updated', [
                'group' => 'appearance',
                'keys' => array_values(array_unique([
                    ...array_keys($updatedAppearance),
                    ...array_keys($updatedUi),
                ])),
                'updated_groups' => ['appearance', 'ui'],
            ]);

        return redirect()
            ->route($this->tenantAwareRouteName('core-panel.settings.index'), ['tab' => 'appearance'])
            ->with('status', __('core-panel::settings.messages.saved'));
    }

    private function tenantAwareRouteName(string $routeName): string
    {
        if (! function_exists('tenancy') || ! tenancy()->initialized) {
            return $routeName;
        }

        return 'tenant.'.$routeName;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function groupsPayload(Request $request): array
    {
        $canViewSecrets = $request->user()?->can('settings.view') ?? false;
        $groups = collect(SettingsSchema::definitions())
            ->map(function (array $definition, string $group) use ($canViewSecrets): array {
                $storedValues = $this->getSettingsGroup->execute($group);

                return [
                    'description' => (string) $definition['description'],
                    'fields' => collect((array) $definition['fields'])
                        ->map(function (array $field, string $key) use ($storedValues, $canViewSecrets): array {
                            $hideSecret = ($field['is_secret'] ?? false) && ! $canViewSecrets;

                            return [
                                'help' => $hideSecret ? __('core-panel::settings.help.keep_existing_secret') : ($field['help'] ?? null),
                                'isLocalized' => $field['is_localized'],
                                'isPublic' => $field['is_public'],
                                'key' => $key,
                                'label' => (string) $field['label'],
                                'options' => $field['options'] ?? [],
                                'type' => $field['type'],
                                'value' => $hideSecret ? null : ($storedValues[$key] ?? $field['default'] ?? null),
                            ];
                        })
                        ->values()
                        ->all(),
                    'key' => $group,
                    'label' => (string) $definition['label'],
                ];
            })
            ->values()
            ->all();

        if ($this->canShowApiTokens()) {
            $groups[] = [
                'description' => (string) __('page-api-tokens.description'),
                'fields' => [],
                'key' => 'api',
                'label' => (string) __('page-settings.tab_api'),
            ];
        }

        $groups[] = ['description' => __('core-panel::notifications.description'), 'fields' => [], 'key' => 'notifications', 'label' => __('core-panel::notifications.title')];

        return $groups;
    }

    /**
     * @return array{abilities: list<array{label:string,value:mixed}>, canCreate: bool, canDelete: bool, tokens: array<int, mixed>}|null
     */
    private function apiTokenManagerPayload(Request $request): ?array
    {
        if (! $this->canShowApiTokens()) {
            return null;
        }

        $user = $request->user();
        abort_unless($user !== null, 403);

        return [
            'abilities' => ApiTokenAbilityOptions::options(),
            'canCreate' => true,
            'canDelete' => true,
            'tokens' => $this->listApiTokens->execute($user),
        ];
    }

    private function canShowApiTokens(): bool
    {
        return $this->corePanel->auth->usesPassport();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, array{is_localized: bool, is_public: bool, type: string, value: mixed}>
     */
    private function groupPayloadFromValues(string $group, array $values, bool $canViewSecrets = true): array
    {
        $definition = SettingsSchema::group($group);
        abort_if($definition === null, 404);

        $payload = [];

        foreach ((array) $definition['fields'] as $key => $field) {
            if (($field['optional'] ?? false) && ! array_key_exists($key, $values)) {
                continue;
            }

            $value = data_get($values, "{$key}.value");

            if (($field['is_secret'] ?? false) && ! $canViewSecrets && blank($value)) {
                continue;
            }

            if ($group === 'general' && $key === 'app_subtitle' && $value === null) {
                $value = '';
            }

            $payload[$key] = [
                'is_localized' => $field['is_localized'],
                'is_public' => $field['is_public'],
                'type' => $field['type'],
                'value' => $value,
            ];
        }

        return $payload;
    }
}
