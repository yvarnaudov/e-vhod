<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\SystemRole;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\AssemblyInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * The assembly as a mixed meeting (ЗУЕС чл. 16, ал. 1): a link to the video conference in the invitation and the portal, and the list of those
 * who joined online with the identity established by the manager. Building of 100 идеални части: A=40 (Мария), B=30 (Мария), C=30 (Иван, no account).
 */
class OnlineMeetingTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const LINK = 'https://meet.example.com/vhod-12';

    private $tenant;

    private User $admin;

    private User $maria;

    private User $petar;

    private Building $building;

    /** @var array<string, Unit> */
    private array $u = [];

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->maria = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create());
        $this->petar = $this->addMember($this->tenant, SystemRole::Resident, User::factory()->create());

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach (['A' => 40, 'B' => 30, 'C' => 30] as $n => $parts) {
                $this->u[$n] = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $n, 'ideal_parts' => $parts]);
            }
            $maria = Person::factory()->create(['name' => 'Мария', 'user_id' => $this->maria->id]);
            $ivan = Person::factory()->create(['name' => 'Иван']);
            Ownership::create(['unit_id' => $this->u['A']->id, 'person_id' => $maria->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Ownership::create(['unit_id' => $this->u['B']->id, 'person_id' => $maria->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Ownership::create(['unit_id' => $this->u['C']->id, 'person_id' => $ivan->id, 'share_numerator' => 1, 'share_denominator' => 1]);

            $service = app(AssemblyService::class);
            $this->assembly = $service->create([
                'building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => now()->addDay(), 'location' => 'Вход А',
                'meeting_url' => self::LINK, 'meeting_note' => 'Парола 4821',
            ], null);
            $service->syncAgenda($this->assembly, [['title' => 'Ремонт на покрива', 'decision_type' => 'majority_of_all']]);
            $service->invite($this->assembly->fresh(), CarbonImmutable::now()->subDays(10));
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/assemblies/{$this->assembly->id}{$path}";
    }

    private function start(): void
    {
        $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->start($this->assembly->fresh()));
    }

    /** @param array<string, string> $via unit => in_person|online */
    private function present(array $via)
    {
        return $this->actingAs($this->admin)->put($this->url('/attendance'), ['entries' => collect($via)->map(fn ($v, $n) => ['unit_id' => $this->u[$n]->id, 'via' => $v])->values()->all()]);
    }

    private function verify(array $entries, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->put($this->url('/online-participants'), ['entries' => collect($entries)->map(fn ($e, $n) => ['unit_id' => $this->u[$n]->id] + $e)->values()->all()]);
    }

    private function attendanceOf(string $unit)
    {
        return $this->inTenant($this->tenant, fn () => $this->assembly->attendances()->where('unit_id', $this->u[$unit]->id)->firstOrFail());
    }

    // ---- the link -----------------------------------------------------------------------------------------------

    public function test_the_link_must_be_a_secure_web_address_and_is_kept_on_the_assembly(): void
    {
        $payload = ['building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => '2026-06-15T18:00', 'location' => 'Вход А'];

        foreach (['javascript:alert(1)', 'http://meet.example.com/x', 'не е адрес', 'ftp://x.example.com/y'] as $bad) {
            $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/assemblies", $payload + ['meeting_url' => $bad])->assertSessionHasErrors('meeting_url');
        }

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/assemblies", $payload + ['meeting_url' => 'https://zoom.us/j/123', 'meeting_note' => 'ID 123'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/assemblies", $payload)->assertSessionHasNoErrors(); // no link is fine: a plain meeting

        $this->inTenant($this->tenant, function () {
            $this->assertSame(1, Assembly::where('meeting_url', 'https://zoom.us/j/123')->count());
            $this->assertSame(1, Assembly::whereNull('meeting_url')->count());
        });
    }

    public function test_the_invitation_and_the_mail_carry_the_link_and_the_note_and_a_plain_meeting_has_none(): void
    {
        $render = fn (Assembly $a) => $this->inTenant($this->tenant, fn () => view('assemblies.pdf.invitation', [
            'assembly' => $a->fresh()->load('building', 'calledBy', 'items'), 'tenant' => $this->tenant, 'rules' => app(AssemblyService::class)->rules(),
        ])->render());

        $html = $render($this->assembly);
        foreach (['Участие онлайн', self::LINK, 'Парола 4821', 'чл. 16, ал. 1'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }

        $this->inTenant($this->tenant, fn () => $this->assembly->update(['meeting_url' => null, 'meeting_note' => null]));
        $this->assertStringNotContainsString('Участие онлайн', $render($this->assembly));

        $this->inTenant($this->tenant, fn () => $this->assembly->update(['meeting_url' => self::LINK]));
        $lines = $this->inTenant($this->tenant, fn () => (new AssemblyInvitationNotification($this->assembly->fresh()->load('building', 'items'), 'Домоуправление'))->toMail(new \stdClass)->introLines);
        $this->assertContains('Онлайн участие (видеоконференция): '.self::LINK, $lines);
    }

    public function test_an_owner_sees_the_link_in_the_portal_until_the_meeting_is_closed_and_a_resident_does_not_reach_it(): void
    {
        $portal = "/app/t/{$this->tenant->slug}/portal/assemblies/{$this->assembly->id}";

        $this->actingAs($this->maria)->get($portal)->assertInertia(fn (Assert $p) => $p
            ->where('assembly.meeting_url', self::LINK)->where('assembly.meeting_note', 'Парола 4821'));
        $this->actingAs($this->petar)->get($portal)->assertNotFound();

        $this->start();
        $this->inTenant($this->tenant, fn () => $this->assembly->update(['status' => 'closed']));

        $this->actingAs($this->maria)->get($portal)->assertInertia(fn (Assert $p) => $p->where('assembly.meeting_url', null)->where('assembly.meeting_note', null));
    }

    public function test_the_repeat_session_keeps_the_link(): void
    {
        $this->start();
        $this->actingAs($this->admin)->post($this->url('/close'))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post($this->url('/repeat'))->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, function () {
            $repeat = Assembly::where('parent_assembly_id', $this->assembly->id)->sole();
            $this->assertSame(self::LINK, $repeat->meeting_url);
            $this->assertSame('Парола 4821', $repeat->meeting_note);
        });
    }

    // ---- online participants and their identity -----------------------------------------------------------------

    public function test_the_manager_marks_who_joined_online_and_it_is_listed_with_the_identity_state(): void
    {
        $this->start();
        $this->present(['A' => 'online', 'B' => 'in_person'])->assertSessionHasNoErrors();

        $this->assertSame('online', $this->attendanceOf('A')->recorded_via);
        $this->assertSame('in_person', $this->attendanceOf('B')->recorded_via);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->where('assembly.meeting_url', self::LINK)
            ->where('units', fn ($units) => collect($units)->firstWhere('label', $this->inTenant($this->tenant, fn () => $this->u['A']->label()))['via'] === 'online'
                && collect($units)->firstWhere('label', $this->inTenant($this->tenant, fn () => $this->u['A']->label()))['identity_verified'] === false));
    }

    public function test_a_save_of_the_attendance_without_a_choice_keeps_how_a_unit_took_part(): void
    {
        $this->start();
        $this->present(['A' => 'online']);

        $this->actingAs($this->admin)->put($this->url('/attendance'), ['entries' => [['unit_id' => $this->u['A']->id]]])->assertSessionHasNoErrors();

        $this->assertSame('online', $this->attendanceOf('A')->recorded_via);
    }

    public function test_identity_is_recorded_with_who_and_when_and_the_first_confirmation_is_kept(): void
    {
        $this->start();
        $this->present(['A' => 'online']);

        $this->verify(['A' => ['verified' => true, 'note' => 'лична карта пред камерата']])->assertSessionHasNoErrors();
        $row = $this->attendanceOf('A');
        $this->assertNotNull($row->identity_verified_at);
        $this->assertSame($this->admin->id, $row->identity_verified_by);
        $this->assertSame('лична карта пред камерата', $row->identity_note);

        // Another manager only changes the note: who and when stay
        $other = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create());
        $at = $row->identity_verified_at;
        $this->travel(5)->minutes();
        $this->verify(['A' => ['verified' => true, 'note' => 'сверен със списъка']], $other)->assertSessionHasNoErrors();
        $row = $this->attendanceOf('A');
        $this->assertSame($this->admin->id, $row->identity_verified_by);
        $this->assertTrue($at->equalTo($row->identity_verified_at));
        $this->assertSame('сверен със списъка', $row->identity_note);

        // Unchecking takes it all back
        $this->verify(['A' => ['verified' => false, 'note' => 'x']])->assertSessionHasNoErrors();
        $row = $this->attendanceOf('A');
        $this->assertNull($row->identity_verified_at);
        $this->assertNull($row->identity_verified_by);
        $this->assertNull($row->identity_note);
    }

    public function test_identity_is_only_established_for_a_unit_that_joined_online(): void
    {
        $this->start();
        $this->present(['A' => 'online', 'B' => 'in_person']);

        $this->verify(['B' => ['verified' => true]])->assertSessionHasErrors('identity');
        $this->verify(['C' => ['verified' => true]])->assertSessionHasErrors('identity'); // not present at all
        $this->assertNull($this->attendanceOf('B')->identity_verified_at);
    }

    public function test_a_unit_moved_back_into_the_room_loses_its_identity_record(): void
    {
        $this->start();
        $this->present(['A' => 'online']);
        $this->verify(['A' => ['verified' => true, 'note' => 'лична карта']]);

        $this->present(['A' => 'in_person'])->assertSessionHasNoErrors();

        $row = $this->attendanceOf('A');
        $this->assertSame('in_person', $row->recorded_via);
        $this->assertNull($row->identity_verified_at);
        $this->assertNull($row->identity_note);
    }

    public function test_identity_cannot_be_recorded_before_the_meeting_or_after_it_ended_or_by_a_plain_owner_or_for_another_organization(): void
    {
        $this->verify(['A' => ['verified' => true]])->assertSessionHasErrors(); // invited, not held

        $this->start();
        $this->present(['A' => 'online']);

        $this->verify(['A' => ['verified' => true]], $this->maria)->assertForbidden();

        $foreign = $this->createTenant($other = User::factory()->create());
        $foreignUnit = $this->inTenant($foreign, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));
        $this->actingAs($this->admin)->put($this->url('/online-participants'), ['entries' => [['unit_id' => $foreignUnit->id, 'verified' => true]]])->assertSessionHasErrors('entries.0.unit_id');

        $this->inTenant($this->tenant, fn () => $this->assembly->update(['meeting_ended_at' => now()]));
        $this->verify(['A' => ['verified' => true]])->assertSessionHasErrors('assembly');
        $this->assertNull($this->attendanceOf('A')->identity_verified_at);
    }

    public function test_an_owner_who_checks_in_from_the_portal_is_online_and_waits_for_the_identity_check(): void
    {
        $this->start();
        $this->actingAs($this->maria)->post("/app/t/{$this->tenant->slug}/portal/assemblies/{$this->assembly->id}/attend", ['unit_ids' => [$this->u['A']->id]])->assertSessionHasNoErrors();

        $row = $this->attendanceOf('A');
        $this->assertSame('online', $row->recorded_via);
        $this->assertNull($row->identity_verified_at);

        $this->verify(['A' => ['verified' => true, 'note' => 'познат на управителя']])->assertSessionHasNoErrors();
        $this->assertNotNull($this->attendanceOf('A')->identity_verified_at);
    }

    // ---- the protocol -------------------------------------------------------------------------------------------

    public function test_the_protocol_lists_the_online_participants_and_says_when_their_identity_was_not_established(): void
    {
        $this->start();
        $this->present(['A' => 'online', 'B' => 'online', 'C' => 'in_person']);
        $this->verify(['A' => ['verified' => true, 'note' => 'лична карта пред камерата']]);

        $html = $this->inTenant($this->tenant, function () {
            $a = $this->assembly->fresh()->load(['building', 'calledBy:id,name', 'items']);

            return view('assemblies.pdf.protocol', [
                'assembly' => $a, 'tenant' => $this->tenant, 'units' => Unit::where('building_id', $a->building_id)->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name'])->orderBy('number')->get(),
                'attendance' => $a->attendances()->with('attendee:id,name', 'verifier:id,name')->get()->keyBy('unit_id'), 'quorum' => app(AssemblyService::class)->quorum($a),
                'rules' => app(AssemblyService::class)->rules(), 'votes' => collect(), 'totalParts' => $a->totalIdealParts(), 'copy' => false,
            ])->render();
        });

        foreach (['Участие онлайн', 'смесен режим', self::LINK, 'лична карта пред камерата', 'НЕ е отбелязано установяване'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertSame(1, substr_count($html, 'НЕ е отбелязано установяване'), 'only B is unchecked; C was in the room and is not listed');
    }

    public function test_the_attendance_list_marks_online_participants_instead_of_leaving_them_a_line_to_sign(): void
    {
        $this->start();
        $this->present(['A' => 'online', 'B' => 'in_person']);

        $html = $this->inTenant($this->tenant, fn () => view('assemblies.pdf.attendance', app(AssemblyService::class)->documentData($this->assembly->fresh()))->render());

        $this->assertSame(1, substr_count($html, 'отбелязано онлайн'), 'only A took part online; B signs the paper');
        $this->assertStringContainsString('Участниците онлайн не се подписват тук', $html);
    }
}
