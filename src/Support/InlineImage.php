<?php

namespace D3Creative\Sentinel\Support;

/**
 * A PNG for an email: embedded as an inline attachment (`cid:`) when the
 * email is being sent, which Gmail, Outlook and Apple Mail all show without
 * fetching anything (Gmail drops `data:` images). A render that isn't being
 * sent (a CP preview, the Sent archive snapshot) has no message to attach
 * to, so it gets a `data:` URI, which a browser shows. Null when the file
 * can't be read.
 */
class InlineImage
{
    /**
     * @param  mixed  $message  the `$message` a mail view gets while sending, if any
     */
    public static function src(?string $path, $message = null): ?string
    {
        try {
            if ($path === null || ! is_file($path)) {
                return null;
            }

            if (is_object($message) && method_exists($message, 'embed')) {
                return $message->embed($path);
            }

            return 'data:image/png;base64,' . base64_encode((string) file_get_contents($path));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * One of Sentinel's own images, from resources/img.
     *
     * @param  mixed  $message
     */
    public static function bundled(string $file, $message = null): ?string
    {
        return self::src(dirname(__DIR__, 2) . '/resources/img/' . $file, $message);
    }
}
