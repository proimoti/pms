<?php

namespace App\Services\Demo;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\Broker;
use App\Models\Company;
use App\Models\Owner;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Charges\Issuer;
use App\Services\Charges\Month;
use App\Services\Charges\MonthWorksheet;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityImporter;
use App\Support\Xlsx\XlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Голямо количество измислени данни в новата демо фирма (pms:demo-data
 * --large=N), за да се мери бързината в реалния размер: до N имота общо, по
 * два абоната (ток и вода) на всеки нов имот, общи абонати за парно и „по
 * суми“, платени сметки за 4 месеца (М-4, М-3 и М-2 издадени, М-1 генериран).
 * Всеки 7-и нов имот е празен, всеки 11-и договор за наем е прекратен в М-4:
 * така „Искат решение“ не е празен. Неразпознати номера отиват във „Внос“.
 *
 * Само при ALLOW_DEMO_DATA=true и само в демо фирма („Демо Имоти …“). Всичко
 * минава през същите услуги като екраните (внос, генериране, издаване).
 */
class DemoVolumeBuilder
{
    /** Имотите на трудните случаи (DemoCompanyBuilder), преди новите. */
    public const HARD_CASES = 15;

    private Company $company;

    private CarbonImmutable $month;

    private int $phone = 0;

    public function __construct(
        private readonly OwnerContractService $managements,
        private readonly LeaseContractService $leases,
        private readonly UtilityAccountService $accounts,
        private readonly UtilityImporter $importer,
        private readonly MonthWorksheet $sheet,
        private readonly Issuer $issuer,
    ) {}

    /** @return array{properties: int, accounts: int, bills: int} колко е добавено */
    public function add(Company $company, int $totalProperties): array
    {
        if (! config('app.allow_demo_data')) {
            throw new LogicException('Демо данните не са разрешени (ALLOW_DEMO_DATA).');
        }
        if (! str_starts_with((string) $company->name, 'Демо Имоти ')) {
            throw new LogicException('Голямото количество се добавя само в демо фирма.');
        }
        if ($totalProperties < self::HARD_CASES + 1) {
            throw new LogicException('Имотите трябва да са поне '.(self::HARD_CASES + 1).'.');
        }

        $this->company = $company;
        $this->month = CarbonImmutable::now()->startOfMonth()->addMonth(); // М, както в DemoCompanyBuilder
        $staff = User::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('is_company_admin', true)->orderBy('id')->firstOrFail();

        Auth::setUser($staff); // услугите работят от името на служителя на фирмата
        try {
            $properties = $this->properties($totalProperties - self::HARD_CASES);
            $this->contracts($properties);
            $numbers = $this->utilityAccounts($properties);
            $bills = $this->bills($numbers);
        } finally {
            Auth::forgetUser();
        }

        return ['properties' => count($properties), 'accounts' => count($numbers), 'bills' => $bills];
    }

    /** @return list<Property> */
    private function properties(int $count): array
    {
        $type = PropertyType::query()->where('name', 'Апартамент')->value('id');
        $brokers = Broker::query()->pluck('id')->all();

        $properties = [];
        for ($i = 1; $i <= $count; $i++) {
            $properties[] = $this->save(new Property, [
                'property_type_id' => $type, 'broker_id' => $brokers[$i % count($brokers)],
                'city' => 'София', 'district' => 'Измислен квартал '.(($i % 9) + 1), 'street' => 'бул. Измислен',
                'street_number' => (string) (100 + intdiv($i, 12)), 'floor' => (string) (($i % 8) + 1), 'apartment' => (string) $i,
            ]);
        }

        return $properties;
    }

    /** Договори за управление по три имота; наем за всички без всеки 7-и. */
    private function contracts(array $properties): void
    {
        $since = $this->month->subMonths(6)->toDateString();

        foreach (array_chunk($properties, 3) as $n => $group) {
            $owner = $this->party(new Owner, 'Собственик Измислен '.($n + 1));
            $percent = $n % 2 === 0;
            $this->managements->create([
                'company_id' => $this->company->id, 'owner_id' => $owner->id, 'signed_on' => $since,
                'type' => $percent ? OwnerContractType::RepresentativePercent : OwnerContractType::RepresentativeFixed,
                'payment_method' => PaymentMethod::Cash, 'commission_percent' => $percent ? '10' : null,
                'lines' => array_map(fn (Property $p) => ['property_id' => $p->id] + ($percent ? [] : ['fixed_amount' => '400']), $group),
            ]);
        }

        foreach ($properties as $i => $property) {
            if (($i + 1) % 7 === 0) {
                continue; // празен имот
            }
            $tenant = $this->party(new Tenant, 'Наемател Измислен '.($i + 1));
            $lease = $this->leases->create([
                'company_id' => $this->company->id, 'tenant_id' => $tenant->id, 'signed_on' => $since,
                'lines' => [['property_id' => $property->id, 'rent' => (string) (400 + ($i % 10) * 30), 'deposit' => '800']],
            ]);
            if (($i + 1) % 11 === 0) {
                $lease->update(['terminated_on' => $this->month->subMonths(4)->addDays(14)]);
            }
        }
    }

    /**
     * Ток и вода за всеки нов имот; парно 50/50 за двойки имоти; няколко общи
     * абоната за вода „по суми“.
     *
     * @return list<array{number: string, merchant: string}>
     */
    private function utilityAccounts(array $properties): array
    {
        $providers = Provider::query()->whereNotNull('easypay_name')->pluck('id', 'easypay_name');
        $since = $this->month->subMonths(6)->toDateString();
        $numbers = [];
        $seq = 0;

        $create = function (string $merchant, string $kind, array $lines, array $extra = []) use ($providers, $since, &$numbers, &$seq) {
            $number = (string) (($this->company->id * 100000) + (++$seq)) . '7';
            $this->accounts->create(array_merge([
                'company_id' => $this->company->id, 'provider_id' => $providers[$merchant], 'number' => $number, 'kind' => $kind,
                'billing' => 'actual', 'valid_from' => $since, 'properties' => $lines,
            ], $extra));
            $numbers[] = ['number' => $number, 'merchant' => $merchant];
        };

        foreach ($properties as $property) {
            $create('IZMISLENO ELEKTRO AD', 'electricity', [['property_id' => $property->id]]);
            $create('IZMISLENA VODA EAD', 'water', [['property_id' => $property->id]]);
        }

        $pairs = array_chunk($properties, 2);
        foreach (array_slice($pairs, 0, intdiv(count($pairs), 4)) as $pair) {
            if (count($pair) === 2) {
                $create('IZMISLENA TOPLOFIKACIA', 'heating', [['property_id' => $pair[0]->id, 'share' => '50'], ['property_id' => $pair[1]->id, 'share' => '50']]);
            }
        }
        foreach (array_slice($pairs, -max(1, intdiv(count($pairs), 12))) as $pair) {
            if (count($pair) === 2) {
                $create('IZMISLENA VODA EAD', 'water', [['property_id' => $pair[0]->id], ['property_id' => $pair[1]->id]], ['split_method' => 'amounts']);
            }
        }

        return $numbers;
    }

    /**
     * По един файл EasyPay за всеки от 4-те месеца (около 1 от 7 сметки се
     * пропуска, плюс неразпознати номера); М-4…М-2 се генерират и издават, М-1
     * само се генерира.
     */
    private function bills(array $numbers): int
    {
        $count = 0;
        foreach ([4, 3, 2, 1] as $back) {
            $paid = $this->month->subMonths($back);
            $rows = [['Номер на превода', 'Дата', 'Кл.рег.', 'Абонатен номер', 'Търговец', 'Сума']];
            foreach ($numbers as $i => $account) {
                if (($i + $back) % 7 === 0) {
                    continue;
                }
                $rows[] = [$this->reference($back, $i), $paid->addDays($i % 25)->setTime(9 + $i % 8, $i % 60),
                    4401, (int) $account['number'], $account['merchant'], round(15 + (($i * 37 + $back * 11) % 9000) / 100, 2)];
                $count++;
            }
            for ($u = 0; $u < 10; $u++) { // непознати номера: „Внос“
                $rows[] = [$this->reference($back, 90000 + $u), $paid->addDays($u)->setTime(12, $u), 4401, 99000 + $u, 'IZMISLENO ELEKTRO AD', 20 + $u];
            }

            $folder = "demo/{$this->company->id}";
            Storage::disk('local')->makeDirectory($folder);
            $path = Storage::disk('local')->path("{$folder}/easypay-volume-{$back}.xlsx");
            (new XlsxWriter)->write($path, $rows);
            $this->importer->import($path, basename($path));

            $key = Month::key($paid);
            $this->sheet->generate($key);
            if ($back > 1) {
                $this->issuer->issueMonth($key);
            }
        }

        return $count;
    }

    private function reference(int $back, int $i): int
    {
        return 50_000_000 + $this->company->id * 1_000_000 + $back * 100_000 + $i;
    }

    private function party(Owner|Tenant $party, string $name): Owner|Tenant
    {
        $this->phone++;

        return $this->save($party, ['name' => $name, 'phone' => '0888 200 '.str_pad((string) $this->phone, 3, '0', STR_PAD_LEFT),
            'email' => 'volume-'.$this->company->id.'-'.$this->phone.'@example.test']);
    }

    private function save($model, array $attributes)
    {
        $model->forceFill($attributes + ['company_id' => $this->company->id])->save();

        return $model;
    }
}
