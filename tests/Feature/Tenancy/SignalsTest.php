<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SignalStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Document;
use App\Models\Person;
use App\Models\Signal;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\SignalNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class SignalsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    private Person $reporter;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '7']);
            $this->reporter = Person::factory()->create(['name' => 'Мария Иванова', 'email' => 'maria@example.com']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function report(array $o = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post($this->url('/signals'), [
            'building_id' => $this->building->id, 'category' => 'elevator', 'title' => 'Асансьорът е спрял', 'priority' => 'normal', ...$o,
        ]);
    }

    private function latest(): Signal
    {
        return $this->inTenant($this->tenant, fn () => Signal::latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_staff_can_report_edit_and_delete_a_signal(): void
    {
        $this->report(['unit_id' => $this->unit->id, 'reporter_person_id' => $this->reporter->id, 'location' => 'вход А', 'description' => 'От сутринта'])->assertRedirect();
        $s = $this->latest();

        $this->assertTrue(Str::isUuid($s->id));
        $this->assertSame([SignalStatus::New, 'normal', $this->admin->id], [$s->status, $s->priority->value, $s->reported_by_user_id]);

        $this->actingAs($this->admin)->put($this->url("/signals/{$s->id}"), [
            'building_id' => $this->building->id, 'category' => 'lighting', 'title' => 'Изгоряла лампа', 'priority' => 'low',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Изгоряла лампа', 'lighting', 'low', null], [$s->fresh()->title, $s->fresh()->category->value, $s->fresh()->priority->value, $s->fresh()->unit_id]);

        $this->actingAs($this->admin)->delete($this->url("/signals/{$s->id}"))->assertRedirect($this->url('/signals'));
        $this->assertSoftDeleted('signals', ['id' => $s->id]);
    }

    public function test_validation_and_cross_tenant_references(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        [$foreignBuilding, $foreignPerson, $foreignSupplier] = $this->inTenant($other, fn () => [Building::factory()->create(), Person::factory()->create(), Supplier::factory()->create()]);
        $otherBuildingUnit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));

        $this->report(['title' => ''])->assertSessionHasErrors('title');
        $this->report(['category' => 'ufo'])->assertSessionHasErrors('category');
        $this->report(['priority' => 'meh'])->assertSessionHasErrors('priority');
        $this->report(['building_id' => $foreignBuilding->id])->assertSessionHasErrors('building_id');
        $this->report(['reporter_person_id' => $foreignPerson->id])->assertSessionHasErrors('reporter_person_id');
        $this->report(['supplier_id' => $foreignSupplier->id])->assertSessionHasErrors('supplier_id');
        $this->report(['unit_id' => $otherBuildingUnit->id])->assertSessionHasErrors('unit_id');   // a unit of another building
        $this->report(['assigned_to_user_id' => $otherAdmin->id])->assertSessionHasErrors('assigned_to_user_id'); // not a member here

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Signal::count()));
    }

    public function test_the_list_defaults_to_open_signals_most_urgent_first_and_filters(): void
    {
        $this->report(['title' => 'Обикновен', 'priority' => 'normal']);
        $this->report(['title' => 'Спешен теч', 'priority' => 'urgent', 'category' => 'leak']);
        $this->report(['title' => 'Ниско', 'priority' => 'low', 'location' => 'двор']);
        $this->report(['title' => 'Приключен']);
        $this->actingAs($this->admin)->post($this->url("/signals/{$this->latest()->id}/status"), ['status' => 'resolved']);

        $get = fn (string $q = '') => $this->actingAs($this->admin)->get($this->url("/signals$q"));
        $get()->assertInertia(fn (Assert $p) => $p->has('signals.data', 3)->where('signals.data.0.title', 'Спешен теч')->where('signals.data.2.title', 'Ниско'));
        $get('?status=all')->assertInertia(fn (Assert $p) => $p->has('signals.data', 4));
        $get('?status=resolved')->assertInertia(fn (Assert $p) => $p->has('signals.data', 1)->where('signals.data.0.title', 'Приключен'));
        $get('?category=leak')->assertInertia(fn (Assert $p) => $p->has('signals.data', 1));
        $get('?priority=low')->assertInertia(fn (Assert $p) => $p->has('signals.data', 1));
        $get('?q=двор')->assertInertia(fn (Assert $p) => $p->has('signals.data', 1)->where('signals.data.0.title', 'Ниско'));
        $get('?mine=1')->assertInertia(fn (Assert $p) => $p->has('signals.data', 0));
    }

    public function test_status_changes_stamp_resolution_and_notify_the_reporter(): void
    {
        $this->report(['reporter_person_id' => $this->reporter->id]);
        $s = $this->latest();
        $change = fn (string $status) => $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/status"), ['status' => $status]);

        $change('in_progress')->assertSessionHas('success');
        $this->assertSame(SignalStatus::InProgress, $s->fresh()->status);
        $this->assertNull($s->fresh()->resolved_at);

        $change('resolved');
        $this->assertNotNull($s->fresh()->resolved_at);

        $change('in_progress');                   // reopened
        $this->assertNull($s->fresh()->resolved_at);

        $change('in_progress');                   // same status: nothing happens, no mail
        Notification::assertSentOnDemandTimes(SignalNotification::class, 3);
        Notification::assertSentOnDemand(SignalNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'maria@example.com');

        $change('banana')->assertSessionHasErrors('status');
    }

    public function test_no_mail_without_a_reporter_address_or_when_the_plan_has_no_email(): void
    {
        $this->report();                                        // nobody to tell
        $this->actingAs($this->admin)->post($this->url("/signals/{$this->latest()->id}/status"), ['status' => 'acknowledged']);
        Notification::assertNothingSent();

        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => 'feature.email_notifications', 'value' => false]);
        $this->report(['reporter_person_id' => $this->reporter->id]);
        $this->actingAs($this->admin)->post($this->url("/signals/{$this->latest()->id}/status"), ['status' => 'resolved'])->assertSessionHas('success');
        Notification::assertNothingSent();
    }

    public function test_assigning_notifies_the_assignee_and_only_members_can_be_assigned(): void
    {
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $supplier = $this->inTenant($this->tenant, fn () => Supplier::factory()->create());
        $this->report();
        $s = $this->latest();

        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/assign"), ['assigned_to_user_id' => $manager->id, 'supplier_id' => $supplier->id])->assertSessionHas('success');
        $this->assertSame([$manager->id, $supplier->id], [$s->fresh()->assigned_to_user_id, $s->fresh()->supplier_id]);
        Notification::assertSentTo($manager, SignalNotification::class);

        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/assign"), ['assigned_to_user_id' => $manager->id])->assertSessionHas('success'); // unchanged -> no second mail
        Notification::assertSentToTimes($manager, SignalNotification::class, 1);

        $stranger = User::factory()->create();
        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/assign"), ['assigned_to_user_id' => $stranger->id])->assertSessionHasErrors('assigned_to_user_id');

        $this->actingAs($manager)->get($this->url('/signals?mine=1'))->assertInertia(fn (Assert $p) => $p->has('signals.data', 1));
        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/assign"), ['assigned_to_user_id' => null]);
        $this->assertNull($s->fresh()->assigned_to_user_id);
    }

    public function test_comments_internal_notes_are_for_managers_only(): void
    {
        $this->report();
        $s = $this->latest();
        $board = $this->addMember($this->tenant, SystemRole::Board);   // signals.view, no signals.manage

        $this->actingAs($board)->post($this->url("/signals/{$s->id}/comments"), ['body' => 'Видях го и аз', 'internal' => true])->assertSessionHas('success');
        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/comments"), ['body' => 'Обадих се на фирмата', 'internal' => true]);
        $this->actingAs($this->admin)->post($this->url("/signals/{$s->id}/comments"), ['body' => ''])->assertSessionHasErrors('body');

        $comments = $this->inTenant($this->tenant, fn () => $s->comments()->get());
        $this->assertSame([false, true], $comments->pluck('internal')->all());   // the board's "internal" flag was ignored

        $this->actingAs($this->admin)->get($this->url("/signals/{$s->id}"))->assertInertia(fn (Assert $p) => $p->has('signal.comments', 2)->where('signal.comments.1.body', 'Обадих се на фирмата'));
    }

    public function test_photos_are_documents_attached_to_the_signal(): void
    {
        $this->report();
        $s = $this->latest();

        $this->actingAs($this->admin)->post($this->url('/documents'), [
            'name' => 'Снимка на теча', 'category' => 'photo', 'visibility' => 'staff', 'target_type' => 'signal', 'target_id' => $s->id,
            'file' => UploadedFile::fake()->create('leak.jpg', 80, 'image/jpeg'),
        ])->assertRedirect($this->url("/signals/{$s->id}"));

        $doc = $this->inTenant($this->tenant, fn () => Document::firstOrFail());
        $this->assertSame(['signal', $s->id, $this->building->id], [$doc->documentable_type, $doc->documentable_id, $doc->building_id]);
        $this->actingAs($this->admin)->get($this->url("/signals/{$s->id}"))->assertInertia(fn (Assert $p) => $p->has('signal.photos', 1)->where('signal.photos.0.name', 'Снимка на теча'));
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $this->report();
        $s = $this->latest();
        $board = $this->addMember($this->tenant, SystemRole::Board);
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $owner = $this->addMember($this->tenant, SystemRole::Owner);

        $this->actingAs($board)->get($this->url('/signals'))->assertOk();
        $this->actingAs($board)->get($this->url("/signals/{$s->id}"))->assertOk();
        $this->report(as: $board)->assertForbidden();
        $this->actingAs($board)->post($this->url("/signals/{$s->id}/status"), ['status' => 'resolved'])->assertForbidden();
        $this->actingAs($cashier)->get($this->url('/signals'))->assertForbidden();
        $this->actingAs($owner)->get($this->url('/signals'))->assertForbidden();
        $this->report(as: $manager)->assertRedirect();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/signals/{$s->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/signals/{$s->id}/status", ['status' => 'resolved'])->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/signals/{$s->id}/comments", ['body' => 'x'])->assertNotFound();
        $this->assertSame(SignalStatus::New, $s->fresh()->status);
    }

    public function test_the_dashboard_counts_open_signals(): void
    {
        $this->report();
        $this->report(['title' => 'Втори']);
        $this->actingAs($this->admin)->post($this->url("/signals/{$this->latest()->id}/status"), ['status' => 'rejected']);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.open_signals', 1));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.open_signals'));
    }
}
