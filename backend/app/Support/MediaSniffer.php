<?php

namespace App\Support;

/**
 * Identifies inbound media from its magic bytes, never from the name or the type a sender claims.
 *
 * Only an allowlist of passive formats is ever recognised (raster images, PDF, common audio and
 * video containers). Anything else (HTML, SVG, scripts, unknown bytes) returns null, and callers
 * must then treat the bytes as an opaque download (application/octet-stream), never as a page.
 */
final class MediaSniffer
{
    public const KIND_IMAGE = 'image';

    public const KIND_AUDIO = 'audio';

    public const KIND_VIDEO = 'video';

    public const KIND_DOCUMENT = 'document';

    /** Number of leading bytes needed to identify every supported type. */
    public const HEAD_BYTES = 64;

    /**
     * @return array{mime: string, ext: string, kind: string}|null
     */
    public static function detect(string $bytes): ?array
    {
        $head = substr($bytes, 0, self::HEAD_BYTES);
        $len = strlen($head);
        if ($len < 4) {
            return null;
        }

        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return self::t('image/jpeg', 'jpg', self::KIND_IMAGE);
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return self::t('image/png', 'png', self::KIND_IMAGE);
        }
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            return self::t('image/gif', 'gif', self::KIND_IMAGE);
        }
        if ($len >= 12 && str_starts_with($head, 'RIFF')) {
            $form = substr($head, 8, 4);
            if ($form === 'WEBP') {
                return self::t('image/webp', 'webp', self::KIND_IMAGE);
            }
            if ($form === 'WAVE') {
                return self::t('audio/wav', 'wav', self::KIND_AUDIO);
            }

            return null;
        }
        if (str_starts_with($head, '%PDF-')) {
            return self::t('application/pdf', 'pdf', self::KIND_DOCUMENT);
        }
        if (str_starts_with($head, 'OggS')) {
            return self::t('audio/ogg', 'ogg', self::KIND_AUDIO);
        }
        if (str_starts_with($head, '#!AMR')) {
            return self::t('audio/amr', 'amr', self::KIND_AUDIO);
        }
        if (str_starts_with($head, 'ID3')) {
            return self::t('audio/mpeg', 'mp3', self::KIND_AUDIO);
        }
        if ($len >= 8 && substr($head, 4, 4) === 'ftyp') {
            $brand = substr($head, 8, 4);
            if (str_starts_with($brand, '3g')) {
                return self::t('video/3gpp', '3gp', self::KIND_VIDEO);
            }
            if ($brand === 'M4A ' || $brand === 'M4B ') {
                return self::t('audio/mp4', 'm4a', self::KIND_AUDIO);
            }

            return self::t('video/mp4', 'mp4', self::KIND_VIDEO);
        }
        // MPEG audio frame sync (MP3) and ADTS (AAC) both start with 11 set bits.
        if ($len >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) {
            if ((ord($head[1]) & 0x06) === 0x00) {
                return self::t('audio/aac', 'aac', self::KIND_AUDIO);
            }

            return self::t('audio/mpeg', 'mp3', self::KIND_AUDIO);
        }

        return null;
    }

    /**
     * Detection of the first bytes of a file on disk.
     *
     * @return array{mime: string, ext: string, kind: string}|null
     */
    public static function detectFile(string $path): ?array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $head = fread($handle, self::HEAD_BYTES);
        fclose($handle);

        return is_string($head) ? self::detect($head) : null;
    }

    /**
     * Whether the detected type may be shown inline by a browser without scripting risk
     * (raster images, audio, video). PDF and everything else is delivered as a download.
     *
     * @param  array{mime: string, ext: string, kind: string}|null  $type
     */
    public static function isInlineSafe(?array $type): bool
    {
        return $type !== null && in_array($type['kind'], [self::KIND_IMAGE, self::KIND_AUDIO, self::KIND_VIDEO], true);
    }

    /**
     * Whether bytes are a valid instance of the kind the sender claimed (audio containers such as MP4 and
     * 3GP are accepted for audio, since voice notes arrive in them).
     */
    public static function matchesKind(?array $type, string $claimedKind): bool
    {
        if ($type === null) {
            return false;
        }
        if ($claimedKind === self::KIND_AUDIO) {
            return in_array($type['kind'], [self::KIND_AUDIO, self::KIND_VIDEO], true);
        }

        return $type['kind'] === $claimedKind;
    }

    /** @return array{mime: string, ext: string, kind: string} */
    private static function t(string $mime, string $ext, string $kind): array
    {
        return ['mime' => $mime, 'ext' => $ext, 'kind' => $kind];
    }
}
