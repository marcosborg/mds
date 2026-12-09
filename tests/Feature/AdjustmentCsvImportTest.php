<?php

namespace Tests\Feature;

use App\Http\Controllers\Traits\CsvImportTrait;
use App\Models\Adjustment;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdjustmentCsvImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        foreach ([
            'companies' => ['name'], 'drivers' => ['name', 'company_id', 'user_id'],
            'adjustments' => ['name', 'company_id', 'amount', 'type', 'start_date', 'end_date'],
            'adjustment_driver' => ['driver_id', 'adjustment_id'],
            'roles' => ['title'], 'role_user' => ['role_id', 'user_id'],
            'permissions' => ['title'], 'permission_role' => ['permission_id', 'role_id'],
            'user_alerts' => [], 'user_user_alert' => ['user_alert_id', 'user_id', 'read'],
            'qa_topics' => ['creator_id', 'receiver_id'],
        ] as $table => $columns) {
            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $column) $t->string($column)->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        DB::table('companies')->insert([
            ['id' => 1, 'name' => 'Empresa Alfa'], ['id' => 2, 'name' => 'Empresa Beta'],
        ]);
        foreach ([[1, 'Ana', 1], [2, 'Ana', 2], [3, 'Rui', 2], [4, 'José', 1], [5, 'José', 1], [6, 'Sara', 1]] as [$id, $name, $company]) {
            DB::table('drivers')->insert(['id' => $id, 'name' => $name, 'company_id' => $company]);
        }
        DB::table('roles')->insert(['id' => 1, 'title' => 'Admin']);
        DB::table('role_user')->insert(['role_id' => 1, 'user_id' => 10]);
        DB::table('permissions')->insert(['id' => 1, 'title' => 'adjustment_create']);
        DB::table('permission_role')->insert(['permission_id' => 1, 'role_id' => 1]);
        $this->signIn(10);
        session(['company_id' => 1]);
    }

    private function signIn(int $id): void
    {
        $user = new User();
        $user->forceFill(['id' => $id, 'name' => 'Operador', 'verified' => true]);
        $this->actingAs($user);
    }

    private function import(array $names, bool $mapped = true, ?int $csvCompany = null): void
    {
        $reader = new class {
            use CsvImportTrait { importCsvFile as public read; }
        };
        $path = sys_get_temp_dir() . '/adjustment-' . bin2hex(random_bytes(12)) . '.csv';
        $fields = ['name','type','amount','start_date','end_date'];
        if ($mapped) $fields[] = 'drivers';
        if ($csvCompany !== null) $fields[] = 'company_id';
        $file = fopen($path, 'w');
        fputcsv($file, $fields);
        foreach ($names as $name) {
            $row = ['Portagens','deduct','12.50','2026-11-09','2026-11-15'];
            if ($mapped) $row[] = $name;
            if ($csvCompany !== null) $row[] = $csvCompany;
            fputcsv($file, $row);
        }
        fclose($file);
        try { $reader->read($path, true, array_flip($fields), Adjustment::class); }
        finally { unlink($path); }
    }

    public function test_exact_name_in_company_links_only_intended_driver(): void
    {
        $this->import([' Ana ']);
        $a = Adjustment::firstOrFail();
        $this->assertSame('Portagens', $a->name);
        $this->assertSame('2026-11-09', $a->getRawOriginal('start_date'));
        $this->assertEquals(12.50, $a->amount);
        $this->assertEquals([1], $a->drivers->pluck('id')->all());
        $this->import([''], false);
        $this->assertDatabaseCount('adjustments', 2);
        $this->assertDatabaseCount('adjustment_driver', 1);
    }

    public function test_invalid_second_row_rolls_back_first(): void
    {
        foreach (['Rui','José','','ana'] as $name) {
            try { $this->import(['Ana', $name]); $this->fail('Expected a row error'); }
            catch (ValidationException $e) { $this->assertStringContainsString('Linha 3:', $e->errors()['drivers'][0]); }
            $this->assertDatabaseCount('adjustments', 0);
            $this->assertDatabaseCount('adjustment_driver', 0);
        }
    }

    public function test_upload_preview_and_import_resolve_companies_without_selection(): void
    {
        $index = route('admin.adjustments.index');
        $this->withSession(['company_id' => 0])->from($index);
        $csv = UploadedFile::fake()->createWithContent('ajustes.csv',
            "name,type,amount,drivers\nPortagens,deduct,12.50,Sara\nPortagens,deduct,4.00,Rui\n");

        $preview = $this->post(route('admin.adjustments.parseCsvImport', ['model' => 'Adjustment']), [
            'header' => 'on',
            'csv_files' => [$csv],
        ])->assertOk()->assertSee('Motorista (nome)')->assertSee('Todas as empresas');
        $this->assertDatabaseCount('adjustments', 0);
        $this->post(route('admin.adjustments.processCsvImport'), [
            'modelName' => 'Adjustment',
            'hasHeader' => '1',
            'filenames' => $preview->viewData('filenames'),
            'fields' => ['name', 'type', 'amount', 'drivers'],
            'redirect' => $index,
        ])->assertRedirect($index)->assertSessionHas('message', '1 ficheiros CSV importados com sucesso');

        $adjustments = Adjustment::with('drivers')->orderBy('id')->get();
        $this->assertEquals([1, 2], $adjustments->pluck('company_id')->all());
        $this->assertEquals([[6], [3]], $adjustments->map(fn ($a) => $a->drivers->pluck('id')->all())->all());
    }

    public function test_ambiguous_names_across_companies_roll_back_the_file(): void
    {
        session()->forget('company_id');
        try {
            $this->import(['Rui', 'Ana']);
            $this->fail('Expected a row error');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Linha 3: nome de motorista ambíguo', $e->errors()['drivers'][0]);
        }
        $this->assertDatabaseCount('adjustments', 0);
        $this->assertDatabaseCount('adjustment_driver', 0);
    }

    public function test_csv_company_cannot_override_the_resolved_company(): void
    {
        session()->forget('company_id');
        try {
            $this->import(['Rui'], true, 1);
            $this->fail('Expected a company mismatch');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Linha 2:', $e->errors()['company_id'][0]);
        }
        $this->assertDatabaseCount('adjustments', 0);
    }

    public function test_company_access_is_limited_for_non_admins(): void
    {
        $this->signIn(20);
        DB::table('drivers')->where('id', 6)->update(['user_id' => 20]);
        session()->forget('company_id');
        $this->import(['Ana']);
        $this->assertDatabaseHas('adjustment_driver', ['driver_id' => 1]);

        foreach ([0, 2] as $selectedCompany) {
            session(['company_id' => $selectedCompany]);
            try {
                $this->import(['Rui']);
                $this->fail('Imported from a company the user cannot access');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($selectedCompany === 0 ? 'drivers' : 'company_id', $e->errors());
            }
        }
        $this->assertDatabaseCount('adjustments', 1);
    }
}
