<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Inspection;
use App\Models\Rental;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleCategory;
use App\Models\VehicleModel;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class LegacyInspectionEvidenceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Inspection $inspection;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $company = Company::query()->create([
            'name' => 'Rentadora de Pruebas', 'slug' => 'legacy-evidence-test',
            'currency' => 'DOP', 'timezone' => 'America/Santo_Domingo', 'status' => 'active',
        ]);
        $branch = Branch::query()->create([
            'company_id' => $company->id, 'name' => 'Principal', 'code' => 'LEG',
            'is_primary' => true, 'is_active' => true,
        ]);
        app(TenantContext::class)->set($company, $branch);

        $customer = Customer::query()->create([
            'document_type' => 'passport', 'document_number' => 'LEG-EVIDENCE-1',
            'first_name' => 'Ejemplo', 'last_name' => 'Prueba', 'phone' => '8095550001', 'status' => 'active',
        ]);
        $brand = VehicleBrand::query()->create(['name' => 'Marca Test']);
        $category = VehicleCategory::query()->create([
            'name' => 'Compacto', 'code' => 'LEG', 'daily_rate' => 1000, 'deposit_amount' => 0,
        ]);
        $model = VehicleModel::query()->create([
            'vehicle_brand_id' => $brand->id, 'name' => 'Modelo Test', 'year' => 2026,
        ]);
        $vehicle = Vehicle::query()->create([
            'vehicle_model_id' => $model->id, 'vehicle_category_id' => $category->id,
            'code' => 'VEH-LEG', 'plate' => 'LEG1000', 'color' => 'Gris', 'mileage' => 10, 'status' => 'rented',
        ]);
        $rental = Rental::query()->create([
            'code' => 'REN-LEG', 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id,
            'start_at' => now()->subDay(), 'expected_return_at' => now()->addDay(),
            'opening_mileage' => 10, 'daily_rate' => 1000, 'deposit_amount' => 0,
            'subtotal' => 1000, 'fees' => 0, 'taxes' => 180, 'total' => 1180, 'status' => 'open',
        ]);
        $this->inspection = Inspection::query()->create([
            'rental_id' => $rental->id, 'vehicle_id' => $vehicle->id,
            'type' => 'delivery', 'inspected_at' => now(), 'mileage' => 10,
            'fuel_level' => 100, 'body_condition' => 'good',
            'interior_condition' => 'good', 'tires_condition' => 'good',
            'photos' => ['inspections/legacy-photo.jpg'], 'photo_disk' => 'local',
        ]);
    }

    public function test_default_mode_does_not_modify_database_or_files(): void
    {
        Storage::disk('public')->put('inspections/legacy-photo.jpg', 'legacy-pixels');

        $this->artisan('rentadrive:migrate-legacy-evidence')->assertExitCode(0);

        $this->assertSame(['inspections/legacy-photo.jpg'], $this->inspection->refresh()->photos);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Storage::disk('public')->assertExists('inspections/legacy-photo.jpg');
    }

    public function test_apply_migrates_verified_copy_and_can_be_rerun(): void
    {
        Storage::disk('public')->put('inspections/legacy-photo.jpg', 'legacy-pixels');

        $this->artisan('rentadrive:migrate-legacy-evidence --apply')->assertExitCode(0);
        $path = $this->inspection->refresh()->photos[0];

        $this->assertStringStartsWith(
            'rentadrive-evidence/'.$this->inspection->company_id.'/'.$this->inspection->id.'/legacy-',
            $path
        );
        $this->assertSame('local', $this->inspection->photo_disk);
        $this->assertSame('legacy-pixels', Storage::disk('local')->get($path));
        Storage::disk('public')->assertExists('inspections/legacy-photo.jpg');

        $this->artisan('rentadrive:migrate-legacy-evidence --apply')->assertExitCode(0);
        $this->assertSame([$path], $this->inspection->refresh()->photos);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_missing_source_fails_without_changing_references(): void
    {
        $this->artisan('rentadrive:migrate-legacy-evidence --apply')->assertExitCode(1);

        $this->assertSame(['inspections/legacy-photo.jpg'], $this->inspection->refresh()->photos);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_parent_traversal_and_public_target_are_rejected(): void
    {
        $this->inspection->forceFill(['photos' => ['../sensitive.jpg']])->save();

        $this->artisan('rentadrive:migrate-legacy-evidence --apply')->assertExitCode(1);
        $this->assertSame(['../sensitive.jpg'], $this->inspection->refresh()->photos);

        $this->artisan('rentadrive:migrate-legacy-evidence --apply --disk=public')->assertExitCode(1);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_corrupted_existing_private_destination_is_not_overwritten(): void
    {
        Storage::disk('public')->put('inspections/legacy-photo.jpg', 'legacy-pixels');
        $target = 'rentadrive-evidence/'.$this->inspection->company_id.'/'.$this->inspection->id
            .'/legacy-'.hash('sha256', 'inspections/legacy-photo.jpg').'.jpg';
        Storage::disk('local')->put($target, 'other-data');

        $this->artisan('rentadrive:migrate-legacy-evidence --apply')->assertExitCode(1);

        $this->assertSame('other-data', Storage::disk('local')->get($target));
        $this->assertSame(['inspections/legacy-photo.jpg'], $this->inspection->refresh()->photos);
    }
}
