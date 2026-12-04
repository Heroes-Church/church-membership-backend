<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

final class RouteAccess
{
    // Account administration and platform operations have separate safeguards.
    private const FUNCTIONS = [
        'members.view', 'members.update', 'members.create', 'members.archive',
        'members.restore', 'family-groups.view',
        'family-groups.manage', 'attendance.manage', 'attendance.sessions.view',
        'attendance.sessions.manage', 'attendance.check-in.record', 'attendance.visitors.register',
        'attendance.records.correct', 'attendance.credentials.issue', 'attendance.credentials.revoke',
        'attendance.reports.view', 'settings.manage',
    ];

    public static function prefix(User $user): string
    {
        return 'church:'.$user->church_id.':';
    }

    private static function ability(Route $route): ?string
    {
        $middleware = $route->gatherMiddleware();
        if (!in_array('auth:sanctum', $middleware, true)) {
            return null;
        }
        foreach (self::FUNCTIONS as $ability) {
            if (in_array('permission:'.$ability, $middleware, true)) {
                return $ability;
            }
        }
        return null;
    }

    public static function catalog(User $admin): array
    {
        $routes = [];
        foreach (Router::getRoutes() as $route) {
            $ability = self::ability($route);
            if (!$ability || !$admin->can($ability)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = $method.' '.$route->uri();
            }
        }
        return $routes;
    }

    public static function permissionPrefix(User $user, string $endpoint): string
    {
        return self::prefix($user).hash('sha256', $endpoint).':';
    }

    public static function allows(User $user, string $ability): ?bool
    {
        if (!in_array($ability, self::FUNCTIONS, true)) {
            return null;
        }
        $route = request()->route();
        if (!$route instanceof Route || self::ability($route) !== $ability) {
            return null;
        }
        $method = request()->isMethod('HEAD') ? 'GET' : request()->method();
        $prefix = self::permissionPrefix($user, $method.' '.$route->uri());
        foreach ($user->getAllPermissions() as $permission) {
            if ($permission->guard_name === 'web' && str_starts_with($permission->name, $prefix)) {
                return true;
            }
        }
        return null;
    }
}
