<?php

namespace Masstech\Opotopo;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;
use CAgent;

final class Installation
{
    public const VERSION = 'installed_version';

    private const LOCK = Settings::PREFIX.'_installation';

    public const SCRIPTS = '/bitrix/js';

    private const CORE_SCRIPTS = '/vendor-prefixed/vendor/opotopo/seller-api/assets';

    public static function ensure(): void
    {
        $version = (string) ModuleManager::getVersion(Settings::MODULE);
        if (Settings::get(self::VERSION) === $version) {
            return;
        }
        $connection = Application::getConnection();
        if (! $connection->lock(self::LOCK)) {
            return;
        }
        try {
            Schema::install();
            DeleteDirFilesEx(self::SCRIPTS.'/'.Settings::MODULE);
            CopyDirFiles(dirname(__DIR__).'/install/js', Application::getDocumentRoot().self::SCRIPTS, true, true);
            CopyDirFiles(dirname(__DIR__).self::CORE_SCRIPTS, Application::getDocumentRoot().self::SCRIPTS.'/'.Settings::MODULE);
            Events::register();
            Sync::schedule();
            Settings::set(self::VERSION, $version);
        } finally {
            $connection->unlock(self::LOCK);
        }
    }

    public static function remove(): void
    {
        CAgent::RemoveModuleAgents(Settings::MODULE);
        Events::unregister();
        DeleteDirFilesEx(self::SCRIPTS.'/'.Settings::MODULE);
        Option::delete(Settings::MODULE, ['name' => self::VERSION]);
    }
}
