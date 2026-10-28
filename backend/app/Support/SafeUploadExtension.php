<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * File extension for a stored upload, taken from what the file really is and never from the name the
 * client sent. Validation rules such as `mimes:` look at the content, so a PNG called "shell.php" passes
 * them; if that name were kept, the web server could run the file.
 */
final class SafeUploadExtension
{
    /** @var list<string> */
    public const IMAGES = ['png', 'jpg', 'webp'];

    /**
     * @param  list<string>  $allowed  lower-case extensions that may be stored
     *
     * @throws ValidationException when the detected type is not in $allowed
     */
    public static function for(UploadedFile $file, string $field, array $allowed = self::IMAGES): string
    {
        $detected = strtolower((string) $file->guessExtension());
        $extension = $detected === 'jpeg' ? 'jpg' : $detected;

        if ($extension === '' || ! in_array($extension, $allowed, true)) {
            throw ValidationException::withMessages([
                $field => ['The file type is not supported. Allowed: '.strtoupper(implode(', ', $allowed)).'.'],
            ]);
        }

        return $extension;
    }
}
