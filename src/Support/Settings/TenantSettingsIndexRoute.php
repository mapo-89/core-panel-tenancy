<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Settings;

use CorePanel\Support\Settings\SettingsIndexRoute;
use Illuminate\Http\Request;

final class TenantSettingsIndexRoute extends SettingsIndexRoute
{
    public function name(Request $request): string
    {
        return $request->routeIs('tenant.*') ? 'tenant.core-panel.settings.index' : parent::name($request);
    }
}
