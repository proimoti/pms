<?php

namespace App\Support;

/**
 * Скрит вид на телефон и имейл за журнала и записа на писмата (PROJECT.md,
 * т. 8, 01.12.2026): там те не се пазят открито. Имейл: първите два знака и
 * домейнът (iv***@abv.bg). Телефон: само последните три цифри (***301).
 */
final class Mask
{
    public static function email(?string $email): ?string
    {
        $email = trim((string) $email);
        if ($email === '') {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        $local = substr($email, 0, $at);

        return mb_substr($local, 0, mb_strlen($local) > 2 ? 2 : 1).'***'.substr($email, $at);
    }

    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (trim((string) $phone) === '') {
            return null;
        }

        return strlen($digits) > 3 ? '***'.substr($digits, -3) : '***';
    }
}
