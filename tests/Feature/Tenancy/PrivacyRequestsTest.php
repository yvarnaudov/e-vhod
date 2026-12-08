<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Privacy\PrivacyService;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\Building;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\PrivacyRequest;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\PrivacyRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** An owner's self-service: download their data, ask for erasure; staff answer. */
class PrivacyRequestsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $maria;

    private User $georgi;

    private Person $mariaPerson;

    private Person $georgiPerson;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->maria = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'maria@example.com']));
        $this->georgi = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'georgi@example.com']));

        $this->inTenant($this->tenant, function () {
            $b = Building::factory()->create();
            $this->mariaPerson = Person::factory()->create(['name' => 'Мария Иванова', 'email' => 'maria@example.com', 'phone' => '0888111222', 'user_id' => $this->maria->id]);
            $this->georgiPerson = Person::factory()->create(['name' => 'Георги Георгиев', 'email' => 'georgi@example.com', 'user_id' => $this->georgi->id]);
            Ownership::create(['unit_id' => Unit::factory()->create(['building_id' => $b->id, 'number' => '1'])->id, 'person_id' => $this->mariaPerson->id]);
            Occupancy::create(['unit_id' => Unit::factory()->create(['building_id' => $b->id, 'number' => '2'])->id, 'person_id' => $this->georgiPerson->id, 'kind' => 'tenant']);
        });
    }

    private function url(string $path): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function ask(User $as, Person $person, string $message = 'Моля, изтрийте ме.')
    {
        return $this->actingAs($as)->post($this->url('/portal/privacy/erasure'), ['person_id' => $person->id, 'message' => $message]);
    }

    public function test_the_page_lists_only_the_users_own_person(): void
    {
        $this->actingAs($this->maria)->get($this->url('/portal/privacy'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('persons', 1)->where('persons.0.name', 'Мария Иванова')->where('persons.0.still_active', true)->where('persons.0.open_request', false));
    }

    public function test_the_download_holds_only_the_users_data_and_is_journaled(): void
    {
        $response = $this->actingAs($this->maria)->get($this->url('/portal/privacy/export'))->assertOk();
        $json = json_decode($response->streamedContent(), true);

        $this->assertCount(1, $json['people']);
        $this->assertSame('Мария Иванова', $json['people'][0]['person']['name']);
        $this->assertStringNotContainsString('Георги', $response->streamedContent());
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => AuditLog::where('action', 'person_exported')->where('auditable_id', $this->mariaPerson->id)->count()));
    }

    public function test_the_staff_export_of_a_person_with_a_portal_account_works(): void
    {
        $json = json_decode($this->actingAs($this->admin)->get($this->url("/persons/{$this->mariaPerson->id}/export"))->assertOk()->streamedContent(), true);

        $this->assertSame('maria@example.com', $json['person']['portal_account']['email']);
    }

    public function test_a_user_without_a_linked_person_has_nothing_to_download(): void
    {
        $stranger = $this->addMember($this->tenant, SystemRole::Resident, User::factory()->create());

        $this->actingAs($stranger)->get($this->url('/portal/privacy'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('persons', 0));
        $this->actingAs($stranger)->get($this->url('/portal/privacy/export'))->assertNotFound();
    }

    public function test_an_erasure_request_notifies_the_data_handlers_once(): void
    {
        Notification::fake();

        $this->ask($this->maria, $this->mariaPerson)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->ask($this->maria, $this->mariaPerson)->assertSessionHas('error');   // one open request per person

        $request = $this->inTenant($this->tenant, fn () => PrivacyRequest::firstOrFail());
        $this->assertSame('open', $request->status);
        $this->assertSame($this->maria->id, $request->user_id);
        Notification::assertSentToTimes($this->admin, PrivacyRequestNotification::class, 1);
        Notification::assertNotSentTo($this->maria, PrivacyRequestNotification::class);
    }

    public function test_nobody_can_request_erasure_for_somebody_else(): void
    {
        $this->ask($this->maria, $this->georgiPerson)->assertNotFound();
        $this->ask($this->maria, $this->mariaPerson, str_repeat('x', 2001))->assertSessionHasErrors('message');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => PrivacyRequest::count()));
    }

    public function test_staff_answer_requests_and_residents_cannot(): void
    {
        $this->ask($this->maria, $this->mariaPerson);
        $request = $this->inTenant($this->tenant, fn () => PrivacyRequest::firstOrFail());
        $manager = $this->addMember($this->tenant, SystemRole::Manager);   // no privacy.manage

        $this->actingAs($this->admin)->get($this->url('/privacy-requests'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('requests', 1)->where('requests.0.person', 'Мария Иванова'));
        $this->actingAs($manager)->get($this->url('/privacy-requests'))->assertForbidden();
        $this->actingAs($this->maria)->get($this->url('/privacy-requests'))->assertForbidden();
        $this->actingAs($manager)->put($this->url("/privacy-requests/{$request->id}"), ['status' => 'done', 'response' => 'x'])->assertForbidden();

        $this->actingAs($this->admin)->put($this->url("/privacy-requests/{$request->id}"), ['status' => 'declined', 'response' => ''])->assertSessionHasErrors('response');
        $this->actingAs($this->admin)->put($this->url("/privacy-requests/{$request->id}"), ['status' => 'declined', 'response' => 'Вие сте текущ собственик.'])->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('declined', $request->status);
        $this->assertSame($this->admin->id, $request->handled_by);
        $this->actingAs($this->admin)->put($this->url("/privacy-requests/{$request->id}"), ['status' => 'done', 'response' => 'late'])->assertStatus(422);   // answered once

        // the person sees the answer and may ask again
        $this->actingAs($this->maria)->get($this->url('/portal/privacy'))->assertInertia(fn (Assert $p) => $p
            ->where('requests.0.response', 'Вие сте текущ собственик.')->where('persons.0.open_request', false));
        $this->ask($this->maria, $this->mariaPerson)->assertSessionHas('success');
    }

    public function test_anonymising_the_person_closes_the_request_and_removes_what_they_wrote(): void
    {
        $this->ask($this->georgi, $this->georgiPerson, 'Аз съм Георги Георгиев, тел. 0888 000 111');
        // he is only a tenant: end the occupancy so that anonymising is allowed
        $this->inTenant($this->tenant, function () {
            Occupancy::where('person_id', $this->georgiPerson->id)->update(['valid_to' => '2020-01-01']);
            app(PrivacyService::class)->anonymise($this->georgiPerson->fresh());
        });

        $request = $this->inTenant($this->tenant, fn () => PrivacyRequest::firstOrFail());
        $this->assertSame('done', $request->status);
        $this->assertNull($request->message);
        $this->assertNotNull($request->response);
    }

    public function test_other_organizations_cannot_see_or_answer_requests(): void
    {
        $this->ask($this->maria, $this->mariaPerson);
        $request = $this->inTenant($this->tenant, fn () => PrivacyRequest::firstOrFail());
        $other = $this->createTenant($otherAdmin = User::factory()->create());

        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/privacy-requests")->assertInertia(fn (Assert $p) => $p->has('requests', 0));
        $this->actingAs($otherAdmin)->put("/app/t/{$other->slug}/privacy-requests/{$request->id}", ['status' => 'done', 'response' => 'x'])->assertNotFound();
        $this->assertSame('open', $request->fresh()->status);
    }

    public function test_the_portal_pages_need_the_paid_plan(): void
    {
        $this->tenant->update(['plan_id' => Plan::where('code', 'free')->value('id')]);

        $this->actingAs($this->maria)->get($this->url('/portal/privacy'))->assertRedirect();
    }
}
