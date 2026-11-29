<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Файл за изтегляне, който не остава на сървъра (29.11.2026: справките и
 * експортът за Микроинвест имат лични данни). Файлът се прави във временната
 * папка, прочита се и се изтрива веднага, още преди отговора (и при грешка),
 * а не „след изпращането“ — то не става, ако връзката прекъсне.
 */
final class Download
{
    /** @param Closure(string): void $write записва файла на дадения път */
    public static function xlsx(string $filename, Closure $write): Response
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pms-dl-'.bin2hex(random_bytes(8)).'.xlsx';
        try {
            $write($path);
            $content = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        return new Response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
