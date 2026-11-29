<?php

namespace Tests;

use App\Models\Company;
use App\Models\CompanyDomain;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Празен временен файл за теста; трие се след теста. Без tempnam(): в
     * Windows той дава най-много 65 535 имена с едно начало, а оставеният от
     * него файл без разширение не се трие (29.11.2026: така временната папка се
     * пълни и тестовете с файлове падат).
     */
    protected function tempFile(string $extension = '.xlsx'): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pms-test-'.bin2hex(random_bytes(8)).$extension;
        file_put_contents($path, '');
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    /**
     * Изтегленият файл, записан във временен файл на теста (за четене).
     * Проверява и че изтеглянето не е оставило свой файл във временната папка
     * (29.11.2026: файлът не се пази на сървъра, трие се веднага).
     */
    protected function downloaded(\Closure $request): string
    {
        $before = $this->serverTempFiles();
        /** @var \Illuminate\Testing\TestResponse $response */
        $response = $request();
        $response->assertOk();
        $after = $this->serverTempFiles();
        $this->assertSame([], array_values(array_diff($after, $before)), 'след изтеглянето във временната папка не остава файл');

        $path = $this->tempFile();
        file_put_contents($path, $response->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? file_get_contents($response->baseResponse->getFile()->getPathname())
            : $response->getContent());

        return $path;
    }

    /** @return list<string> временните файлове на приложението (без тези на тестовете) */
    protected function serverTempFiles(): array
    {
        clearstatcache();

        return array_values(array_filter(scandir(sys_get_temp_dir()) ?: [],
            fn ($f) => str_starts_with($f, 'pms') && ! str_starts_with($f, 'pms-test-')));
    }

    /**
     * Адресът на тестовете (localhost) е адресът на фирмата, а без фирма — на
     * администратора на приложението (27.11.2026: фирмата се определя по адреса).
     */
    protected function onAddressOf(?Company $company): void
    {
        if ($company === null) {
            config(['pms.admin_host' => 'localhost']);

            return;
        }
        CompanyDomain::query()->withoutGlobalScopes()->where('host', 'localhost')->delete();
        (new CompanyDomain)->forceFill(['company_id' => $company->id, 'host' => 'localhost'])->save();
    }
}
