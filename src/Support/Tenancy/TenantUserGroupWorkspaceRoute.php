<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Tenancy;

use CorePanel\Support\UserGroups\UserGroupWorkspaceRoute;
use Illuminate\Http\Request;

final class TenantUserGroupWorkspaceRoute extends UserGroupWorkspaceRoute
{
    public function name(Request $request): string
    {
        return $request->routeIs('tenant.core-panel.user-groups.index')
            ? 'tenant.core-panel.users.index'
            : parent::name($request);
    }
}
