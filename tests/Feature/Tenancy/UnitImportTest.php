<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Import\UnitCsvImporter;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class UnitImportTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private $tenant;

    private $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->building = $this->inTenant($this->tenant, fn () => Building::factory()->create());
    }

    private function url(string $path): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function csv(string $content, string $name = 'units.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function preview(string $content, ?Building $building = null)
    {
        return $this->actingAs($this->admin)->post($this->url('/units/import/preview'), [
            'building_id' => ($building ?? $this->building)->id,
            'file' => $this->csv($content),
        ]);
    }

    private const VALID = "entrance;floor;type;number;area;ideal_parts;owner_name;owner_phone;owner_email\n"
        ."А;1;Апартамент;1;65,50;1,5;Иван Петров;0888;ivan@example.com\n"
        ."А;1;Апартамент;2;72;2,25;Мария Георгиева;;\n"
        ."А;-1;Мазе;1;6,2;0,1;Иван Петров;;ivan@example.com\n";

    public function test_preview_validates_rows_and_stores_nothing_yet(): void
    {
        $this->preview(self::VALID)->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Units/Import')
            ->where('preview.can_commit', true)
            ->where('preview.error_count', 0)
            ->has('preview.rows', 3)
            ->where('preview.new_entrances', ['А'])
            ->where('preview.rows.0.data.area', '65.50')
            ->where('preview.ideal_parts_sum', '3.850000'));

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Unit::count()));
    }

    public function test_commit_creates_entrances_units_persons_and_ownerships(): void
    {
        $token = $this->preview(self::VALID)->viewData('page')['props']['preview']['token'];

        $this->actingAs($this->admin)->post($this->url('/units/import'), ['building_id' => $this->building->id, 'token' => $token])
            ->assertRedirect($this->url("/units?building={$this->building->id}"));

        $this->inTenant($this->tenant, function () {
            $this->assertSame(3, Unit::count());
            $this->assertSame(1, Entrance::count());
            // Ivan appears twice (matched by email) -> 2 persons in total.
            $this->assertSame(2, Person::count());
            $this->assertSame(3, Ownership::count());
            $this->assertSame('1.500000', Unit::where('number', '1')->whereHas('type', fn ($q) => $q->where('code', 'apartment'))->value('ideal_parts'));
        });

        Storage::disk('local')->assertDirectoryEmpty('imports/'.$this->tenant->id);
    }

    public function test_row_errors_are_reported_and_block_the_commit(): void
    {
        $csv = "number;type;area;ideal_parts;owner_email;floor\n"
            .";Апартамент;;;;\n"
            ."2;Подводница;;;;\n"
            ."3;Апартамент;abc;;;\n"
            ."4;Апартамент;;-1;;\n"
            ."5;Апартамент;;;not-mail;\n"
            ."6;Апартамент;;;;x\n";

        $response = $this->preview($csv);
        $response->assertInertia(fn (Assert $p) => $p->where('preview.can_commit', false)->where('preview.error_count', 6));

        $token = $response->viewData('page')['props']['preview']['token'];
        $this->actingAs($this->admin)->post($this->url('/units/import'), ['building_id' => $this->building->id, 'token' => $token])
            ->assertSessionHas('error');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Unit::count()));
    }

    public function test_duplicates_in_file_and_in_database_are_errors(): void
    {
        $this->inTenant($this->tenant, fn () => Unit::factory()->create([
            'building_id' => $this->building->id, 'number' => '7',
        ]));

        $csv = "number;type\n7;Апартамент\n8;Апартамент\n8;Апартамент\n";

        $this->preview($csv)->assertInertia(fn (Assert $p) => $p
            ->where('preview.rows.0.errors.0', __('import.exists'))
            ->where('preview.rows.1.errors', [])
            ->where('preview.rows.2.errors.0', __('import.duplicate_in_file', ['line' => 3])));
    }

    public function test_bulgarian_headers_comma_delimiter_bom_and_default_type(): void
    {
        $csv = "\xEF\xBB\xBFвход,етаж,номер,площ,идеални_части,собственик\nБ,2,5,\"55,5\",\"1,25\",Петър\n";

        $this->preview($csv)->assertInertia(fn (Assert $p) => $p
            ->where('preview.can_commit', true)
            ->where('preview.rows.0.data.entrance', 'Б')
            ->where('preview.rows.0.data.area', '55.5')
            ->where('preview.rows.0.data.ideal_parts', '1.25')
            ->where('preview.rows.0.data.owner_name', 'Петър'));
    }

    public function test_windows_1251_files_are_decoded(): void
    {
        $csv = mb_convert_encoding("number;type;owner_name\n1;Апартамент;Иван Петров\n", 'Windows-1251', 'UTF-8');

        $this->preview($csv)->assertInertia(fn (Assert $p) => $p
            ->where('preview.can_commit', true)
            ->where('preview.rows.0.data.owner_name', 'Иван Петров'));
    }

    public function test_file_level_errors(): void
    {
        $this->preview("floor;type\n1;Апартамент\n")
            ->assertInertia(fn (Assert $p) => $p->where('preview.file_error', __('import.missing_column', ['column' => 'number'])));
        $this->preview("number\n")
            ->assertInertia(fn (Assert $p) => $p->where('preview.file_error', __('import.empty_file')));
    }

    public function test_existing_persons_are_reused_not_duplicated(): void
    {
        $this->inTenant($this->tenant, fn () => Person::factory()->create(['name' => 'Стара Фирма', 'email' => 'ivan@example.com']));

        $token = $this->preview("number;owner_name;owner_email\n1;Иван;ivan@example.com\n")->viewData('page')['props']['preview']['token'];
        $this->actingAs($this->admin)->post($this->url('/units/import'), ['building_id' => $this->building->id, 'token' => $token]);

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Person::count()));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Ownership::count()));
    }

    public function test_cannot_import_into_another_tenants_building_or_reuse_its_token(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $foreign = $this->inTenant($other, fn () => Building::factory()->create());

        $this->preview(self::VALID, $foreign)->assertSessionHasErrors('building_id');

        // A token issued in the other tenant does not exist in ours.
        $token = $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/units/import/preview", [
            'building_id' => $foreign->id, 'file' => $this->csv(self::VALID),
        ])->viewData('page')['props']['preview']['token'];

        $this->actingAs($this->admin)->post($this->url('/units/import'), ['building_id' => $this->building->id, 'token' => $token])->assertNotFound();
    }

    public function test_template_download_and_permissions(): void
    {
        $this->actingAs($this->admin)->get($this->url('/units/import/template'))
            ->assertOk()->assertDownload('units-import-example.csv');

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->get($this->url('/units/import'))->assertForbidden();
        $this->actingAs($cashier)->post($this->url('/units/import/preview'), [
            'building_id' => $this->building->id, 'file' => $this->csv(self::VALID),
        ])->assertForbidden();

        // Manager has both units.manage and persons.manage.
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $this->actingAs($manager)->get($this->url('/units/import'))->assertOk();
    }

    public function test_template_itself_is_a_valid_import(): void
    {
        $this->preview(UnitCsvImporter::template()['content'])
            ->assertInertia(fn (Assert $p) => $p->where('preview.can_commit', true)->has('preview.rows', 3));
    }
}
