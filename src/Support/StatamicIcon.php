<?php

namespace D3Creative\Sentinel\Support;

/**
 * The Statamic favicon for the reports' Statamic row, taken from the site's
 * installed statamic/cms (Sentinel doesn't ship a copy of Statamic's logo).
 *
 * Embedded the way InlineImage embeds any PNG: `cid:` when sent, `data:`
 * in a preview. Null when the file can't be found.
 */
class StatamicIcon
{
    const FILE = 'resources/img/favicon-32x32.png';

    /**
     * @param  mixed  $message  the `$message` a mail view gets while sending, if any
     */
    public static function src($message = null): ?string
    {
        try {
            return InlineImage::src(self::path(), $message);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function path(): ?string
    {
        $root = null;

        if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('statamic/cms')) {
            $root = \Composer\InstalledVersions::getInstallPath('statamic/cms');
        }

        $path = rtrim((string) ($root ?? base_path('vendor/statamic/cms')), '/') . '/' . self::FILE;

        return is_file($path) ? $path : null;
    }
}
