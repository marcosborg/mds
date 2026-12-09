<?php

namespace App\Services;

use App\Models\Adjustment;
use App\Models\Company;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdjustmentCsvImport
{
    public function save(array $rows, User $user, int $selectedCompany, int $firstLine, bool $matchDrivers): int
    {
        if (!$rows) {
            return 0;
        }

        $companies = Company::query();
        if (!$user->hasRole('Admin') && !$user->hasRole('admin')) {
            // Use the same company access as the company selector.
            $companies->whereIn('id', Driver::where('user_id', $user->id)
                ->whereNotNull('company_id')->select('company_id'));
        }

        $availableIds = $companies->pluck('id')->map(fn ($id) => (int) $id);
        if ($selectedCompany && !$availableIds->containsStrict($selectedCompany)) {
            throw ValidationException::withMessages(['company_id' => 'A empresa selecionada não está disponível.']);
        }

        $defaultCompany = $selectedCompany ?: ($availableIds->count() === 1 ? $availableIds->first() : null);
        foreach ($rows as $i => &$row) {
            $line = 'Linha ' . ($firstLine + $i) . ': ';
            $csvCompany = trim($row['company_id'] ?? '');
            // Keep explicit IDs for company-wide adjustments when several companies are available.
            if (!$defaultCompany && ($matchDrivers || $csvCompany === '')) {
                throw ValidationException::withMessages(['company_id' => $line . ($availableIds->isEmpty()
                    ? 'não há nenhuma empresa disponível para esta importação.'
                    : 'selecione a empresa para esta importação.')]);
            }
            $company = $defaultCompany ?? (int) $csvCompany;
            if (($csvCompany !== '' && $csvCompany !== (string) $company) || !$availableIds->containsStrict($company)) {
                throw ValidationException::withMessages(['company_id' => $line . 'a empresa indicada no ficheiro não é válida para esta importação.']);
            }
            $row['company_id'] = $company;
        }
        unset($row);

        return DB::transaction(function () use ($rows, $defaultCompany, $firstLine, $matchDrivers) {
            if (!$matchDrivers) {
                foreach (array_chunk($rows, 100) as $chunk) {
                    Adjustment::insert($chunk);
                }
                return count($rows);
            }

            $drivers = Driver::where('company_id', $defaultCompany)->get(['id', 'name'])
                ->groupBy(fn ($driver) => trim($driver->name));

            foreach ($rows as $i => $row) {
                $name = trim($row['drivers'] ?? '');
                $matches = $drivers->get($name, collect());
                $line = 'Linha ' . ($firstLine + $i) . ': ';
                if ($name === '' || $matches->count() !== 1) {
                    $reason = $name === '' ? 'nome do motorista em falta' : ($matches->isEmpty()
                        ? "motorista «{$name}» não encontrado nesta empresa" : "nome de motorista ambíguo: «{$name}»");
                    throw ValidationException::withMessages(['drivers' => $line . $reason . '.']);
                }
                $validator = validator($row, [
                    'name' => 'required|string', 'type' => 'required|in:deduct,refund',
                    'amount' => 'nullable|numeric', 'percent' => 'nullable|numeric',
                    'start_date' => 'nullable|date_format:Y-m-d', 'end_date' => 'nullable|date_format:Y-m-d',
                ]);
                if ($validator->fails()) {
                    throw ValidationException::withMessages(['row' => $line . $validator->errors()->first()]);
                }
                unset($row['drivers']);
                foreach (['amount', 'percent'] as $field) {
                    if (($row[$field] ?? null) === '') $row[$field] = null;
                }
                Adjustment::create($row)->drivers()->attach($matches->first()->id);
            }
            return count($rows);
        });
    }
}
