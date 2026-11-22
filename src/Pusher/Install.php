<?php declare(strict_types=1);

/**
 * Copyright © 2016-2026 Localzet Group. All rights reserved.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Triangle\Pusher;

/**
 * Класс Install
 * Этот класс предназначен для установки и обновления плагина.
 */
class Install
{
    public const TRIANGLE_PLUGIN = true;

    /**
     * @var array
     */
    protected static array $pathRelation = [
        'Config' => 'config/plugin/triangle/pusher',
    ];

    /**
     * Установка плагина
     * @return void
     */
    public static function install(): void
    {
        static::installByRelation();
    }

    /**
     * Обновление плагина
     * @return void
     */
    public static function update(): void
    {
        static::installByRelation();
    }

    /**
     * Удаление плагина
     * @return void
     */
    public static function uninstall(): void
    {
        self::uninstallByRelation();
    }

    /**
     * @return void
     */
    public static function installByRelation(): void
    {
        foreach (static::$pathRelation as $source => $target) {
            $sourceFile = __DIR__ . "/$source";
            $targetFile = base_path($target);

            if ($pos = strrpos($target, '/')) {
                $parentDir = base_path(substr($target, 0, $pos));
                if (!is_dir($parentDir)) {
                    create_dir($parentDir);
                }
            }

            copy_dir($sourceFile, $targetFile);
            echo "Создан $targetFile\r\n";
        }
    }

    /**
     * @return void
     */
    public static function uninstallByRelation(): void
    {
        foreach (static::$pathRelation as $source => $target) {
        $targetFile = base_path($target);

            remove_dir($targetFile);
            echo "Удалён $target\r\n";
        }
    }
}
