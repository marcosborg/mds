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
    public function save(array $rows, User $user, int $selectedCompany, int $firstLine): int
    {
        $companies = Company::query();
        if (!$user->hasRole('Admin') && !$user->hasRole('admin')) {
            // Use the same company access as the company selector.
            $companies->whereIn('id', Driver::where('user_id', $user->id)
                ->whereNotNull('company_id')->select('company_id'));
        }

        if ($selectedCompany && !(clone $companies)->whereKey($selectedCompany)->exists()) {
            throw ValidationException::withMessages(['company_id' => 'A empresa selecionada não está disponível.']);
        }
        if ($selectedCompany) {
            $companies->whereKey($selectedCompany);
        }

        return DB::transaction(function () use ($rows, $companies, $firstLine) {
            $drivers = Driver::whereIn('company_id', $companies->select('id'))
                ->get(['id', 'name', 'company_id'])
                ->groupBy(fn ($driver) => trim($driver->name));

            foreach ($rows as $i => $row) {
                $name = trim($row['drivers'] ?? '');
                $matches = $drivers->get($name, collect());
                $line = 'Linha ' . ($firstLine + $i) . ': ';
                if ($name === '' || $matches->count() !== 1) {
                    $reason = $name === '' ? 'nome do motorista em falta' : ($matches->isEmpty()
                        ? "motorista «{$name}» não encontrado nas empresas disponíveis para esta importação"
                        : "nome de motorista ambíguo: «{$name}». Selecione a empresa certa ou corrija o nome no CSV");
                    throw ValidationException::withMessages(['drivers' => $line . $reason . '.']);
                }
                $driver = $matches->first();
                $company = $driver->company_id;
                if (isset($row['company_id']) && trim($row['company_id']) !== '' && trim($row['company_id']) !== (string) $company) {
                    throw ValidationException::withMessages(['company_id' => $line . 'a empresa indicada no ficheiro não corresponde à do motorista.']);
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
                $row['company_id'] = $company;
                foreach (['amount', 'percent'] as $field) {
                    if (($row[$field] ?? null) === '') $row[$field] = null;
                }
                Adjustment::create($row)->drivers()->attach($driver->id);
            }
            return count($rows);
        });
    }
}
