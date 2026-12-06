<?php

namespace Plugin\MobileApp;

use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public static array $lifecycle = [];

    /** Plugins re-boot on every request under Octane (PluginManager is request-scoped): keep a bounded window. */
    private static function record(string $event): void
    {
        if (!(function_exists('app') && app()->environment('testing')) && count(self::$lifecycle) >= 50) {
            array_shift(self::$lifecycle);
        }
        self::$lifecycle[] = $event;
    }

    public function install(): void
    {
        self::record('install');
    }

    public function boot(): void
    {
        self::record('boot');
        app()->instance('mobile_app.plugin', $this);
    }

    public function cleanup(): void
    {
        self::record('cleanup');
    }

    public function update(string $oldVersion, string $newVersion): void
    {
        self::record("update:$oldVersion:$newVersion");
    }
}
