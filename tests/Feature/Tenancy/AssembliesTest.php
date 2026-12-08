<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyRules;
use App\Domain\Assemblies\AssemblyService;
use App\Domain\Assemblies\DominantOwner;
use App\Domain\Assemblies\RestDays;
use App\Enums\AssemblyStatus;
use App\Enums\SystemRole;
use App\Models\AgendaItem;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Models\Vote;
use App\Notifications\AssemblyInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Building of 100 идеални части: units A=40, B=30, C=20, D=10. */
class AssembliesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    /** @var array<string, Unit> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(); // a test that moved the clock must not leak into the next one

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach (['A' => 40, 'B' => 30, 'C' => 20, 'D' => 10] as $number => $parts) {
                $this->u[$number] = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $number, 'ideal_parts' => $parts]);
                Ownership::create([
                    'unit_id' => $this->u[$number]->id, 'share_numerator' => 1, 'share_denominator' => 1,
                    'person_id' => Person::factory()->create(['name' => "Собственик $number", 'email' => strtolower($number).'@example.com'])->id,
                ]);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function service(): AssemblyService
    {
        return app(AssemblyService::class);
    }

    private function payload(array $o = []): array
    {
        return ['building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => '2026-06-15T18:00', 'location' => 'Вход А, партер', ...$o];
    }

    private function make(array $o = []): Assembly
    {
        $this->actingAs($this->admin)->post($this->url('/assemblies'), $this->payload($o))->assertSessionHasNoErrors();

        return $this->inTenant($this->tenant, fn () => Assembly::latest('created_at')->latest('id')->firstOrFail());
    }

    /** @param list<array<string, mixed>> $items */
    private function agenda(Assembly $a, array $items): void
    {
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => $items])->assertSessionHasNoErrors();
    }

    /** An assembly made through the service: `make()` finds the newest by time, which ties when several are made within a second. */
    private function direct(string $scheduledAt): Assembly
    {
        return $this->inTenant($this->tenant, fn () => $this->service()->create(['building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => $scheduledAt, 'location' => 'Вход А'], $this->admin));
    }

    private function item(string $title, string $type = 'majority_of_all'): array
    {
        return ['title' => $title, 'decision_type' => $type];
    }

    /** Assembly with an agenda, posted long enough ago, started. */
    private function held(array $items = [], array $o = []): Assembly
    {
        $a = $this->make($o);
        $this->agenda($a, $items ?: [$this->item('Точка 1')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:00'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/start"))->assertSessionHasNoErrors();

        return $a->fresh();
    }

    private function present(Assembly $a, array $numbers, array $extra = [])
    {
        return $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/attendance"), [
            'entries' => array_map(fn ($n) => ['unit_id' => $this->u[$n]->id] + ($extra[$n] ?? []), $numbers),
        ]);
    }

    private function vote(Assembly $a, AgendaItem $item, array $choices)
    {
        $votes = [];
        foreach ($choices as $n => $c) {
            $votes[$this->u[$n]->id] = $c;
        }

        return $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/items/{$item->id}/votes"), ['votes' => $votes]);
    }

    private function items(Assembly $a)
    {
        return $this->inTenant($this->tenant, fn () => AgendaItem::where('assembly_id', $a->id)->orderBy('position')->get());
    }

    // ---- preparation ------------------------------------------------------------------------------------------

    public function test_creating_an_assembly_snapshots_the_current_rules(): void
    {
        $this->tenant->update(['settings' => ['assembly' => ['quorum_pct' => 66.67, 'majority_pct' => 60, 'notice_days' => 10]]]);

        $a = $this->make();

        $this->assertTrue(Str::isUuid($a->id));
        $this->assertSame(AssemblyStatus::Draft, $a->status);
        $this->assertSame([6667, 6000, 10], [$a->quorum_required_bp, $a->majority_bp, $a->notice_days]);

        // Changing the settings later never rewrites an existing assembly.
        $this->tenant->update(['settings' => []]);
        $this->assertSame(6667, $a->fresh()->quorum_required_bp);
        $this->assertSame(5100, $this->make()->quorum_required_bp); // ЗУЕС чл. 15: at least 51%
    }

    public function test_validation_and_cross_tenant_references(): void
    {
        $other = $this->createTenant();
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $foreignPerson = $this->inTenant($other, fn () => Person::factory()->create());
        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/assemblies'), $this->payload($o));

        $post(['building_id' => $foreignBuilding->id])->assertSessionHasErrors('building_id');
        $post(['called_by_person_id' => $foreignPerson->id])->assertSessionHasErrors('called_by_person_id');
        $post(['type' => 'wild'])->assertSessionHasErrors('type');
        $post(['location' => ''])->assertSessionHasErrors('location');
        $post(['scheduled_at' => 'someday'])->assertSessionHasErrors('scheduled_at');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Assembly::count()));
    }

    public function test_agenda_is_synced_by_diff_so_items_keep_their_ids(): void
    {
        $a = $this->make();
        $this->agenda($a, [$this->item('Първа'), $this->item('Втора', 'two_thirds_of_all'), $this->item('Трета', 'informational')]);

        [$first, $second, $third] = $this->items($a)->all();
        $this->assertSame([1, 2, 3], [$first->position, $second->position, $third->position]);

        // Reorder, rename, drop the third, add a new one.
        $this->agenda($a, [
            ['id' => $second->id, 'title' => 'Втора (преименувана)', 'decision_type' => 'unanimous'],
            ['id' => $first->id, 'title' => 'Първа', 'decision_type' => 'majority_of_all'],
            $this->item('Нова'),
        ]);

        $items = $this->items($a);
        $this->assertSame(['Втора (преименувана)', 'Първа', 'Нова'], $items->pluck('title')->all());
        $this->assertSame([$second->id, $first->id], $items->take(2)->pluck('id')->all()); // same rows, not recreated
        $this->assertSame('unanimous', $items[0]->decision_type->value);
        $this->assertNull(AgendaItem::withoutGlobalScopes()->find($third->id));
    }

    public function test_agenda_validation(): void
    {
        $a = $this->make();
        $put = fn (array $items) => $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => $items]);

        $put([['title' => '', 'decision_type' => 'majority_of_all']])->assertSessionHasErrors('items.0.title');
        $put([['title' => 'x', 'decision_type' => 'coin_flip']])->assertSessionHasErrors('items.0.decision_type');
        $put([['title' => 'x', 'decision_type' => 'majority_of_all', 'related_fee_schedule_id' => Str::uuid()->toString()]])->assertSessionHasErrors('items.0.related_fee_schedule_id');
        $put([])->assertSessionHasNoErrors(); // an empty agenda is allowed while drafting
    }

    public function test_invitation_needs_an_agenda_and_enough_notice(): void
    {
        $a = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $invite = fn (array $o) => $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), $o);

        $invite(['posted_at' => '2026-06-01T10:00'])->assertSessionHasErrors('assembly');   // no agenda yet

        $this->agenda($a, [$this->item('Точка')]);
        $invite(['posted_at' => '2026-06-10T10:00'])->assertSessionHasErrors('posted_at');   // 5 days < 7
        $this->assertSame(AssemblyStatus::Draft, $a->fresh()->status);
        $invite(['posted_at' => '2026-06-10T10:00', 'urgent_reason' => 'Авария във водопровода'])->assertSessionHasNoErrors();   // an urgent case
        $this->assertSame(AssemblyStatus::Invited, $a->fresh()->status);

        $b = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $this->agenda($b, [$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/invite"), ['posted_at' => '2026-06-08T10:00'])->assertSessionHasNoErrors(); // exactly 7 days is fine
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/invite"), ['posted_at' => now('Europe/Sofia')->addDay()->format('Y-m-d\TH:i')])->assertSessionHasErrors('posted_at'); // not in the future
    }

    public function test_the_hour_of_posting_is_kept(): void
    {
        $a = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $this->agenda($a, [$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:45'])->assertSessionHasNoErrors();

        $this->assertSame('2026-06-01 10:45', $this->inTenant($this->tenant, fn () => $a->fresh()->invitation_posted_at->format('Y-m-d H:i')));
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.invitation_posted_at', '2026-06-01 10:45'));
    }

    public function test_an_urgent_invitation_is_still_posted_24_hours_before_and_keeps_its_reason(): void
    {
        $a = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $this->agenda($a, [$this->item('Точка')]);
        $invite = fn (array $o) => $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), $o);

        $invite(['posted_at' => '2026-06-14T19:00', 'urgent_reason' => 'Авария'])->assertSessionHasErrors('posted_at');   // 23 hours
        $invite(['posted_at' => '2026-06-14T18:00', 'urgent_reason' => 'Авария'])->assertSessionHasNoErrors();           // exactly 24 hours
        $this->assertSame('Авария', $this->inTenant($this->tenant, fn () => $a->fresh()->urgent_reason));

        $invite(['posted_at' => '2026-06-01T10:00', 'urgent_reason' => 'Не е нужно'])->assertSessionHasNoErrors();      // posted in time: nothing urgent
        $this->assertNull($this->inTenant($this->tenant, fn () => $a->fresh()->urgent_reason));
    }

    public function test_no_assembly_on_a_holiday_or_a_declared_rest_day_unless_urgent(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['extra_rest_days' => "2026-05-02\n04.05.2026"]])->assertSessionHasNoErrors();

        foreach (['2026-12-25T11:00' => 'Коледа', '2026-04-13T11:00' => 'Великден', '2026-05-02T11:00' => 'Министерския съвет', '2026-05-04T11:00' => 'Министерския съвет'] as $when => $name) {
            $a = $this->direct($when);
            $this->agenda($a, [$this->item('Точка')]);
            $url = $this->url("/assemblies/{$a->id}/invite");

            $this->actingAs($this->admin)->post($url, ['posted_at' => '2026-03-01T10:00'])->assertSessionHasErrors('posted_at');
            $this->assertStringContainsString($name, session('errors')->first('posted_at'), $when);
            $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.rest_day', fn ($v) => str_contains((string) $v, $name)));

            $this->actingAs($this->admin)->post($url, ['posted_at' => '2026-03-01T10:00', 'urgent_reason' => 'Неотложен ремонт'])->assertSessionHasNoErrors();
            $this->assertSame('Неотложен ремонт', $this->inTenant($this->tenant, fn () => $a->fresh()->urgent_reason));
        }
    }

    public function test_an_ordinary_day_and_a_weekend_are_fine(): void
    {
        foreach (['2026-06-13T11:00', '2026-06-14T11:00', '2026-06-16T11:00'] as $when) {   // a Saturday, a Sunday, a Tuesday
            $a = $this->direct($when);
            $this->agenda($a, [$this->item('Точка')]);
            $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:00'])->assertSessionHasNoErrors();
        }
    }

    public function test_the_rest_days_are_calculated_and_listed(): void
    {
        foreach ([2024 => '2024-05-05', 2025 => '2025-04-20', 2026 => '2026-04-12', 2027 => '2027-05-02', 2030 => '2030-04-28'] as $year => $easter) {
            $this->assertSame($easter, RestDays::orthodoxEaster($year)->toDateString(), "Orthodox Easter $year");
        }

        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-01-01')));
        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-03-03')));
        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-04-10')), 'Good Friday');
        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-04-11')), 'Holy Saturday');
        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-04-13')), 'Easter Monday');
        $this->assertNull(RestDays::name(CarbonImmutable::parse('2026-04-14')));
        $this->assertNull(RestDays::name(CarbonImmutable::parse('2026-06-14')), 'a Sunday is not on the list');
        $this->assertNotNull(RestDays::name(CarbonImmutable::parse('2026-06-12'), ['2026-06-12']), 'a day declared by the Council of Ministers');

        $invalid = [];
        $this->assertSame(['2026-05-02', '2026-05-04'], RestDays::parse("04.05.2026\n2026-05-02, 2026-05-02", $invalid));
        $this->assertSame([], $invalid);
        RestDays::parse("вчера\n31.02.2026\n2026-05-02", $invalid);
        $this->assertSame(['вчера', '31.02.2026'], $invalid);
    }

    public function test_the_declared_rest_days_are_saved_in_settings_and_bad_lines_are_refused(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['extra_rest_days' => "вчера\n2026-05-02"]])->assertSessionHasErrors('assembly.extra_rest_days');

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['extra_rest_days' => "04.05.2026\n2026-05-02"]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/settings'))->assertInertia(fn (Assert $p) => $p->where('organization.assembly.extra_rest_days', "2026-05-02\n2026-05-04"));

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['extra_rest_days' => '']])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/settings'))->assertInertia(fn (Assert $p) => $p->where('organization.assembly.extra_rest_days', ''));
    }

    public function test_the_invitation_carries_the_hour_the_reason_and_the_record_of_the_posting(): void
    {
        $a = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $this->agenda($a, [$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-10T09:30', 'urgent_reason' => 'Авария във водопровода'])->assertSessionHasNoErrors();

        $html = $this->inTenant($this->tenant, fn () => view('assemblies.pdf.invitation', [
            'assembly' => $a->fresh()->load('building', 'calledBy', 'items'), 'tenant' => $this->tenant, 'rules' => $this->service()->rules(),
        ])->render());

        foreach (['10.06.2026 в 09:30 ч.', 'Неотложен случай: Авария във водопровода', 'ПРОТОКОЛ ЗА ПОСТАВЯНЕ НА ПОКАНАТА', 'чл. 13, ал. 1', 'Входа на сградата'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function test_invitations_are_emailed_once_per_owner_address_of_this_building_only(): void
    {
        Notification::fake();
        $other = $this->createTenant();
        $this->inTenant($other, fn () => Person::factory()->create(['email' => 'stranger@example.com']));
        // A co-owner address shared by two units must receive one mail.
        $this->inTenant($this->tenant, fn () => Ownership::create(['unit_id' => $this->u['B']->id, 'person_id' => Person::where('email', 'a@example.com')->value('id'), 'share_numerator' => 1, 'share_denominator' => 2]));

        $a = $this->make();
        $this->agenda($a, [$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/send-invitations"))->assertSessionHasErrors('assembly'); // not invited yet

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:00']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/send-invitations"))->assertSessionHas('success');

        Notification::assertSentOnDemandTimes(AssemblyInvitationNotification::class, 4);
        $this->assertNotNull($a->fresh()->invitation_sent_at);
    }

    public function test_details_and_agenda_lock_when_the_meeting_starts(): void
    {
        $a = $this->held();

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}/edit"))->assertForbidden();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}"), $this->payload(['location' => 'Друго']))->assertForbidden();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => []])->assertSessionHasErrors('assembly');
        $this->actingAs($this->admin)->delete($this->url("/assemblies/{$a->id}"))->assertForbidden();
    }

    // ---- attendance and quorum ---------------------------------------------------------------------------------

    public function test_attendance_counts_units_by_ideal_parts_and_reports_the_quorum(): void
    {
        $a = $this->held();

        $this->present($a, ['A'])->assertSessionHas('warning');                 // 40% - below 51%
        $this->present($a, ['A', 'C'])->assertSessionHas('success');            // 60% - quorum

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('quorum.present_pct', 60)->where('quorum.reached', true)->where('quorum.present_units', 2)->where('quorum.required_pct', 51));
    }

    public function test_attendance_validation_and_isolation(): void
    {
        $a = $this->held();
        $otherBuildingUnit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));
        $other = $this->createTenant();
        $foreignUnit = $this->inTenant($other, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id, 'unit_type_id' => UnitType::first()->id]));
        $put = fn (array $entries) => $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/attendance"), ['entries' => $entries]);

        $put([['unit_id' => $otherBuildingUnit->id]])->assertSessionHasErrors('attendance');
        $put([['unit_id' => $foreignUnit->id]])->assertSessionHasErrors('entries.0.unit_id');
        $put([['unit_id' => $this->u['A']->id], ['unit_id' => $this->u['A']->id]])->assertSessionHasErrors('entries.0.unit_id');       // one voice per unit
        $put([['unit_id' => $this->u['A']->id, 'proxy_name' => 'Пълномощник', 'proxy_kind' => 'owner', 'proxy_form' => 'written']])->assertSessionHasErrors('entries.0.proxy_document');   // a written proxy needs its document

        $put([['unit_id' => $this->u['A']->id, 'proxy_name' => 'Пълномощник', 'proxy_kind' => 'owner', 'proxy_form' => 'written', 'proxy_document' => 'пълн. 12/2026']])->assertSessionHasNoErrors();
        $this->assertSame('пълн. 12/2026', $this->inTenant($this->tenant, fn () => $a->attendances()->first()->proxy_document));
    }

    public function test_attendance_weight_is_frozen_and_removing_a_unit_removes_its_votes(): void
    {
        $a = $this->held();
        $item = $this->items($a)->first();
        $this->present($a, ['A', 'B']);
        $this->vote($a, $item, ['A' => 'for', 'B' => 'against'])->assertSessionHasNoErrors();

        $this->inTenant($this->tenant, fn () => $this->u['A']->update(['ideal_parts' => 99]));       // edited after the unit was marked present
        $this->present($a, ['A', 'B']);
        $this->assertSame('40.000000', $this->inTenant($this->tenant, fn () => $a->attendances()->where('unit_id', $this->u['A']->id)->value('ideal_parts_snapshot')));

        $this->present($a, ['A']);                                                                   // B leaves
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Vote::count()));
        $this->assertSame([$this->u['A']->id], $this->inTenant($this->tenant, fn () => Vote::pluck('unit_id')->all()));
    }

    // ---- voting -----------------------------------------------------------------------------------------------

    public function test_only_present_units_vote_and_the_live_tally_follows_the_rules(): void
    {
        $a = $this->held([$this->item('Решение', 'majority_of_all')]);
        $item = $this->items($a)->first();
        $this->present($a, ['A', 'B', 'C']);                                       // 90 of 100 present

        $this->vote($a, $item, ['D' => 'for'])->assertSessionHasErrors('votes');   // D is absent
        $this->vote($a, $item, ['A' => 'maybe'])->assertSessionHasErrors('votes.'.$this->u['A']->id);

        $show = fn () => $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"));

        $this->vote($a, $item, ['A' => 'for', 'B' => 'against']);
        $show()->assertInertia(fn (Assert $p) => $p->where('items.0.result', 'pending')->where('items.0.for_pct', 40)->where('items.0.against_pct', 30)->where('items.0.pending', true));

        $this->vote($a, $item, ['C' => 'for']);                                    // 60 for of 100 -> adopted although B is against
        $show()->assertInertia(fn (Assert $p) => $p->where('items.0.result', 'adopted')->where('items.0.pending', false)->where("votes.{$item->id}.{$this->u['A']->id}", 'for'));

        $this->vote($a, $item, ['A' => null]);                                     // clearing a vote
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Vote::count()));
    }

    public function test_informational_items_cannot_be_voted_on(): void
    {
        $a = $this->held([$this->item('Информация', 'informational')]);
        $this->present($a, ['A']);

        $this->vote($a, $this->items($a)->first(), ['A' => 'for'])->assertSessionHasErrors('votes');
    }

    // ---- closing ----------------------------------------------------------------------------------------------

    public function test_closing_freezes_results_per_decision_type(): void
    {
        $a = $this->held([
            $this->item('Мнозинство', 'majority_of_all'), $this->item('Две трети', 'two_thirds_of_all'), $this->item('Единодушие', 'unanimous'),
            $this->item('Без гласове', 'majority_of_all'), $this->item('Информация', 'informational'),
        ]);
        [$majority, $twoThirds, $unanimous, $none] = $this->items($a)->all();

        $this->present($a, ['A', 'B']);                                            // 70%: quorum
        $this->vote($a, $majority, ['A' => 'for', 'B' => 'against']);              // 40% of all -> rejected
        $this->vote($a, $twoThirds, ['A' => 'for', 'B' => 'for']);                 // 70% >= 66.7% -> adopted
        $this->vote($a, $unanimous, ['A' => 'for', 'B' => 'for']);                 // C and D never voted -> not unanimous

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHas('success');

        $a->refresh();
        $this->assertSame(AssemblyStatus::Closed, $a->status);
        $this->assertTrue($a->quorum_reached);
        $this->assertSame(70.0, $a->quorum_reached_pct);

        $results = $this->items($a)->mapWithKeys(fn ($i) => [$i->title => $i])->all();
        $this->assertSame('rejected', $results['Мнозинство']->result);
        $this->assertSame([40.0, 30.0, 0.0], [$results['Мнозинство']->for_pct, $results['Мнозинство']->against_pct, $results['Мнозинство']->abstain_pct]);
        $this->assertSame('adopted', $results['Две трети']->result);
        $this->assertSame('rejected', $results['Единодушие']->result);
        $this->assertSame('no_decision', $results['Без гласове']->result);         // nobody voted yet, but the 70 present parts could still carry it -> left undecided
        $this->assertNull($results['Информация']->result);                          // an information point decides nothing
        $this->assertNull($results['Информация']->for_pct);

        // Everything is frozen afterwards.
        $this->present($a, ['A', 'B', 'C'])->assertSessionHasErrors('assembly');
        $this->vote($a, $majority, ['A' => 'against'])->assertSessionHasErrors('assembly');
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasErrors('assembly');
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/cancel"), ['reason' => 'x'])->assertSessionHasErrors('assembly');
    }

    public function test_items_still_open_when_closing_become_no_decision(): void
    {
        $a = $this->held([$this->item('Ще се решава', 'majority_of_all')]);
        $this->present($a, ['A', 'B', 'C']);                                       // 90% present
        $this->vote($a, $this->items($a)->first(), ['A' => 'for']);                // 40 for; B, C could still reach 90 -> pending

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"));

        $this->assertSame('no_decision', $this->items($a)->first()->result);
    }

    public function test_without_quorum_nothing_is_decided_and_the_repeat_session_needs_26_percent(): void
    {
        // 49.5% of идеални части present -> no quorum (51% needed) -> repeat session an hour later, lawful with at least 26% present.
        $this->inTenant($this->tenant, fn () => tap($this->u['D'])->update(['ideal_parts' => 9.5]) && $this->u['C']->update(['ideal_parts' => 20.5]));   // A(40) + D(9.5) = 49.5 of 100
        $a = $this->held([$this->item('Решение', 'majority_of_present'), $this->item('Ремонт', 'three_quarters_of_all')]);
        $this->present($a, ['A', 'D'])->assertSessionHas('warning');
        $this->vote($a, $this->items($a)->first(), ['A' => 'for', 'D' => 'for']);                 // votes exist but cannot count

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"));
        $a->refresh();

        $this->assertFalse($a->quorum_reached);
        $this->assertSame(49.5, $a->quorum_reached_pct);
        $this->assertSame(['no_decision', 'no_decision'], $this->items($a)->pluck('result')->all());

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/repeat"))->assertSessionHas('success');
        $repeat = $this->inTenant($this->tenant, fn () => Assembly::where('parent_assembly_id', $a->id)->firstOrFail());

        $this->assertSame(AssemblyStatus::Invited, $repeat->status);
        $this->assertSame(2600, $repeat->quorum_required_bp);
        $this->assertSame('2026-06-15 19:00', $repeat->scheduled_at->format('Y-m-d H:i'));        // one hour later
        $this->assertSame(['majority_of_present', 'three_quarters_of_all'], $this->items($repeat)->pluck('decision_type')->map->value->all()); // the rules of чл. 17 do not change

        // 29.5% present: enough for the repeat session. A majority of the PRESENT parts decides the first item.
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$repeat->id}/start"));
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$repeat->id}/attendance"), ['entries' => [['unit_id' => $this->u['D']->id], ['unit_id' => $this->u['C']->id]]]);
        $item = $this->items($repeat)->first();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$repeat->id}/items/{$item->id}/votes"), ['votes' => [$this->u['C']->id => 'for', $this->u['D']->id => 'against']]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$repeat->id}/close"));

        $this->assertTrue($repeat->fresh()->quorum_reached);
        $this->assertSame('adopted', $this->items($repeat)->first()->result);                      // 20 of 29.5 present for
        $this->assertSame('rejected', $this->items($repeat)->last()->result);                       // 75% of ALL still applies

        // Only one repeat session per assembly, and none when there was a quorum.
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/repeat"))->assertSessionHasErrors('assembly');
        $withQuorum = $this->held();
        $this->present($withQuorum, ['A', 'B']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$withQuorum->id}/close"));
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$withQuorum->id}/repeat"))->assertSessionHasErrors('assembly');
    }

    public function test_repeat_session_follows_the_organizations_delay_and_quorum(): void
    {
        $this->tenant->update(['settings' => ['assembly' => ['repeat_quorum_pct' => 30, 'repeat_delay_minutes' => 30]]]);
        $a = $this->held([$this->item('Решение', 'majority_of_all')]);
        $this->present($a, ['D']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"));
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/repeat"));

        $repeat = $this->inTenant($this->tenant, fn () => Assembly::where('parent_assembly_id', $a->id)->firstOrFail());
        $this->assertSame('majority_of_all', $this->items($repeat)->first()->decision_type->value);
        $this->assertSame('2026-06-15 18:30', $repeat->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame(3000, $repeat->quorum_required_bp);
    }

    public function test_a_second_repeat_session_is_held_the_next_day_without_a_quorum_and_there_is_no_third(): void
    {
        $a = $this->held([$this->item('Решение', 'majority_of_present')]);
        $this->present($a, ['D']);                                                                  // 10%
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"));
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/repeat"));
        $first = $this->inTenant($this->tenant, fn () => Assembly::where('parent_assembly_id', $a->id)->firstOrFail());

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$first->id}/start"));
        $this->present($first, ['D']);                                                              // 10% again: below 26%
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$first->id}/close"));
        $this->assertFalse($first->fresh()->quorum_reached);

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$first->id}/repeat"))->assertSessionHas('success');
        $second = $this->inTenant($this->tenant, fn () => Assembly::where('parent_assembly_id', $first->id)->firstOrFail());
        $this->assertSame(0, $second->quorum_required_bp);
        $this->assertSame('2026-06-16 19:00', $second->scheduled_at->format('Y-m-d H:i'));        // the next day, at the hour of the previous one

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$second->id}/start"));
        $this->present($second, ['D']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$second->id}/close"));
        $this->assertTrue($second->fresh()->quorum_reached);                                        // lawful whatever the attendance
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$second->id}/repeat"))->assertSessionHasErrors('assembly');
    }

    public function test_an_agenda_item_can_also_need_a_majority_of_the_objects(): void
    {
        $a = $this->held([['title' => 'Правилник', 'decision_type' => 'majority_of_present', 'also_by_objects' => true], $this->item('Информация', 'informational') + ['also_by_objects' => true]]);
        [$item, $info] = $this->items($a)->all();
        $this->assertTrue($item->also_by_objects);
        $this->assertFalse($info->also_by_objects);                                                  // informational points never carry it

        // A=40 and B=30 vote for: 70% of the present parts, but 2 of 4 objects is not MORE than half of them.
        $this->present($a, ['A', 'B']);
        $this->vote($a, $item, ['A' => 'for', 'B' => 'for']);
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('items.0.for_units', 2)->where('items.0.total_units', 4)->where('items.0.result', 'rejected')); // everybody present has voted

        $this->present($a, ['A', 'B', 'C']);                                                        // C arrives: its vote could still make it 3 of 4
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('items.0.result', 'pending'));
        $this->vote($a, $item, ['C' => 'for']);                                                     // 3 of 4 objects
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('items.0.result', 'adopted'));
    }

    public function test_cancelling(): void
    {
        $a = $this->make();

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/cancel"), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/cancel"), ['reason' => 'Липса на зала'])->assertSessionHas('success');

        $this->assertSame(AssemblyStatus::Cancelled, $a->fresh()->status);
        $this->assertSame('Липса на зала', $a->fresh()->cancel_reason);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/start"))->assertSessionHasErrors('assembly');
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}/documents/invitation"))->assertNotFound();
    }

    public function test_start_requires_an_invited_assembly(): void
    {
        $a = $this->make();

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/start"))->assertSessionHasErrors('assembly');
        $this->present($a, ['A'])->assertSessionHasErrors('assembly');   // attendance only while the meeting is held
    }

    // ---- documents --------------------------------------------------------------------------------------------

    public function test_documents_are_available_at_the_right_stage_on_the_free_plan(): void
    {
        $this->assertSame('free', $this->tenant->fresh()->plan->code);
        $a = $this->make();
        $this->agenda($a, [$this->item('Точка 1'), $this->item('Точка 2')]);
        $doc = fn (string $kind) => $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}/documents/$kind"));

        $pdf = $doc('invitation')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $doc('attendance')->assertOk();         // a blank sheet to print before the meeting
        $doc('protocol')->assertNotFound();     // only after closing
        $doc('contract')->assertNotFound();

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:00']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/start"));
        $this->present($a, ['A', 'B'], ['A' => ['proxy_name' => 'Пълномощник', 'proxy_kind' => 'owner', 'proxy_form' => 'written', 'proxy_document' => '12/2026']]);
        $this->vote($a, $this->items($a)->first(), ['A' => 'for', 'B' => 'for']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"));

        $protocol = $doc('protocol')->assertOk();
        $this->assertStringStartsWith('%PDF', $protocol->getContent());
        $this->assertGreaterThan(3000, strlen($protocol->getContent()));
        $doc('attendance')->assertOk();
    }

    // ---- access -----------------------------------------------------------------------------------------------

    public function test_permissions(): void
    {
        $board = $this->addMember($this->tenant, SystemRole::Board);        // assemblies.view only
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);    // nothing about assemblies
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $a = $this->held();

        $this->actingAs($board)->get($this->url('/assemblies'))->assertOk();
        $this->actingAs($board)->get($this->url("/assemblies/{$a->id}"))->assertOk();
        $this->actingAs($board)->post($this->url('/assemblies'), $this->payload())->assertForbidden();
        $this->actingAs($board)->put($this->url("/assemblies/{$a->id}/attendance"), ['entries' => []])->assertForbidden();
        $this->actingAs($cashier)->get($this->url('/assemblies'))->assertForbidden();
        $this->actingAs($manager)->get($this->url('/assemblies/create'))->assertOk();

        // A custom role that may only record votes can take attendance and vote, but not start or close the meeting.
        $role = $this->inTenant($this->tenant, fn () => Role::create(['name' => 'Преброители']));
        $this->inTenant($this->tenant, fn () => $role->permissions()->createMany([['permission' => 'assemblies.view'], ['permission' => 'votes.record']]));
        $counter = User::factory()->create();
        $this->inTenant($this->tenant, fn () => TenantMembership::create(['user_id' => $counter->id, 'role_id' => $role->id, 'status' => 'active']));

        $this->actingAs($counter)->put($this->url("/assemblies/{$a->id}/attendance"), ['entries' => [['unit_id' => $this->u['A']->id]]])->assertSessionHasNoErrors();
        $this->actingAs($counter)->post($this->url("/assemblies/{$a->id}/close"))->assertForbidden();
    }

    public function test_the_assemblies_feature_can_be_switched_off_per_plan(): void
    {
        $this->actingAs($this->admin)->get($this->url('/assemblies'))->assertOk();

        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => 'feature.assemblies', 'value' => false]);

        $this->actingAs($this->admin)->get($this->url('/assemblies'))->assertRedirect($this->url())->assertSessionHas('error');
        $this->actingAs($this->admin)->post($this->url('/assemblies'), $this->payload())->assertRedirect($this->url());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Assembly::count()));

        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->actingAs($this->admin)->get($this->url('/assemblies'))->assertRedirect($this->url()); // the override still wins
    }

    public function test_other_tenants_assemblies_are_invisible(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        [$foreign, $foreignItem] = $this->inTenant($other, function () {
            $building = Building::factory()->create();
            $a = Assembly::create(['building_id' => $building->id, 'type' => 'regular', 'scheduled_at' => '2026-06-15 18:00', 'location' => 'x']);

            return [$a, $a->items()->create(['position' => 1, 'title' => 'T', 'decision_type' => 'majority_of_all'])];
        });
        $mine = $this->held();

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$foreign->id}"))->assertNotFound();
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$foreign->id}/start"))->assertNotFound();
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$foreign->id}/documents/invitation"))->assertNotFound();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$mine->id}/items/{$foreignItem->id}/votes"), ['votes' => []])->assertNotFound();

        // An item of ANOTHER assembly of the same tenant is not addressable through this one either.
        $second = $this->make();
        $this->agenda($second, [$this->item('Друга')]);
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$mine->id}/items/{$this->items($second)->first()->id}/votes"), ['votes' => []])->assertNotFound();
    }

    public function test_index_and_show_payloads(): void
    {
        $this->held();
        $this->make(['scheduled_at' => '2027-01-10T10:00']);

        $this->actingAs($this->admin)->get($this->url('/assemblies'))->assertInertia(fn (Assert $p) => $p->has('assemblies.data', 2)->where('assemblies.data.0.scheduled_at', '2027-01-10 10:00'));
        $this->actingAs($this->admin)->get($this->url('/assemblies?status=held'))->assertInertia(fn (Assert $p) => $p->has('assemblies.data', 1));

        $held = $this->inTenant($this->tenant, fn () => Assembly::where('status', 'held')->firstOrFail());
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$held->id}"))->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Assemblies/Show')->where('assembly.status', 'held')->has('units', 4)->where('units.0.present', false)->where('notice.ok', true)->has('items', 1));
    }

    public function test_settings_page_saves_the_assembly_rules(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), [
            'name' => 'Орг', 'assembly' => ['quorum_pct' => '66.67', 'majority_pct' => '50', 'notice_days' => '10', 'repeat_delay_minutes' => '45', 'repeat_quorum_pct' => '30'],
        ])->assertSessionHasNoErrors();

        $rules = AssemblyRules::for($this->tenant->fresh());
        $this->assertSame([6667, 5000, 10, 45, 3000], [$rules->quorumBp, $rules->majorityBp, $rules->noticeDays, $rules->repeatDelayMinutes, $rules->repeatQuorumBp]);

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['quorum_pct' => '0']])->assertSessionHasErrors('assembly.quorum_pct');
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['notice_days' => '999']])->assertSessionHasErrors('assembly.notice_days');
        $this->assertSame(CarbonImmutable::parse('2026-06-15 18:00')->format('H:i'), '18:00');
    }

    // ---- the protocol and the notice that it is ready (ЗУЕС чл. 16, ал. 5–9) ------------------------------------

    /** A closed assembly: A (40) and B (30) present, A (via a proxy) for, B against on point 1 and for on point 2. */
    private function closedAssembly(): Assembly
    {
        Carbon::setTestNow('2026-06-15 19:00');
        $a = $this->held([$this->item('Точка 1'), $this->item('Точка 2')]);
        $this->present($a, ['A', 'B'], ['A' => ['proxy_name' => 'Пълномощник Първи', 'proxy_kind' => 'owner', 'proxy_form' => 'written', 'proxy_document' => '12/2026']]);
        [$one, $two] = $this->items($a)->all();
        $this->vote($a, $one, ['A' => 'for', 'B' => 'against']);
        $this->vote($a, $two, ['A' => 'for', 'B' => 'for']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-06-30 12:00'); // later: the notice may be posted any day up to now

        return $a->fresh();
    }

    /** Another assembly of the same building in the given status (made directly: `make()` picks the newest by time, which ties within a second). */
    private function another(Assembly $a, string $status): Assembly
    {
        return $this->inTenant($this->tenant, function () use ($a, $status) {
            $copy = $a->replicate(['closed_at', 'held_at', 'protocol_notice_posted_at', 'protocol_notice_place', 'protocol_notice_witness']);
            $copy->status = $status;
            $copy->save();

            return $copy;
        });
    }

    private function protocolHtml(Assembly $a, bool $copy = false): string
    {
        return $this->inTenant($this->tenant, function () use ($a, $copy) {
            $a = $a->fresh()->load(['building', 'calledBy:id,name', 'items']);
            $units = Unit::where('building_id', $a->building_id)->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name'])->orderBy('number')->get();

            return view('assemblies.pdf.protocol', [
                'assembly' => $a, 'tenant' => $this->tenant, 'units' => $units, 'attendance' => $a->attendances()->with('attendee:id,name', 'verifier:id,name')->get()->keyBy('unit_id'), 'quorum' => $this->service()->quorum($a),
                'rules' => $this->service()->rules(), 'votes' => Vote::whereIn('agenda_item_id', $a->items->pluck('id'))->get()->groupBy('agenda_item_id'),
                'totalParts' => $a->totalIdealParts(), 'copy' => $copy,
            ])->render();
        });
    }

    public function test_the_protocol_names_who_voted_how_and_how(): void
    {
        $html = $this->protocolHtml($this->closedAssembly());

        $this->assertStringContainsString('Присъстващи и начин на гласуване', $html);
        $this->assertStringContainsString('Собственик A', $html);
        $this->assertStringContainsString('Собственик B', $html);
        $this->assertStringNotContainsString('Собственик C', $html, 'only the present are listed');
        $this->assertStringContainsString('пълномощник: Пълномощник Първи', $html);
        $this->assertStringContainsString('40,0000', $html);
        $this->assertStringContainsString('лично', $html);
        $this->assertStringContainsString('т. 1', $html);
        $this->assertStringContainsString('т. 2', $html);
        $this->assertStringContainsString('Пр.', $html, 'B voted against on point 1');
        $this->assertStringNotContainsString('Вярно с оригинала', $html);
    }

    public function test_an_online_vote_is_marked_as_such_and_a_copy_is_certified(): void
    {
        $a = $this->closedAssembly();
        $this->inTenant($this->tenant, fn () => $a->attendances()->where('unit_id', $this->u['B']->id)->update(['recorded_via' => 'online']));

        $html = $this->protocolHtml($a, copy: true);

        $this->assertStringContainsString('онлайн', $html);
        $this->assertStringContainsString('Вярно с оригинала', $html);
    }

    public function test_the_protocol_is_due_seven_days_after_the_meeting(): void
    {
        $a = $this->closedAssembly();

        $this->assertSame('2026-06-22', $this->inTenant($this->tenant, fn () => $a->protocolDueOn()->toDateString()));
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.protocol_due_on', '2026-06-22')->where('assembly.protocol_notice', null));

        $draft = $this->another($a, 'draft');
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$draft->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.protocol_due_on', null));
    }

    public function test_the_posting_of_the_notice_is_recorded_and_the_terms_follow_from_it(): void
    {
        $a = $this->closedAssembly();
        $url = $this->url("/assemblies/{$a->id}/protocol-notice");
        $body = ['posted_at' => '2026-06-18T14:30', 'place' => 'Входа на сградата', 'witness' => 'Собственик C'];

        $this->actingAs($this->admin)->put($url, $body)->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('assembly.protocol_notice.posted_at', '2026-06-18T14:30')->where('assembly.protocol_notice.place', 'Входа на сградата')->where('assembly.protocol_notice.witness', 'Собственик C')
            ->where('assembly.protocol_notice.contest_until', '2026-06-25')->where('assembly.protocol_notice.contest_until_absent', '2026-07-18')
            ->where('assembly.protocol_notice.court_until', '2026-07-18')->where('assembly.protocol_notice.late', false));

        // Posted on the 23rd: one day after the term of 7 days.
        $this->actingAs($this->admin)->put($url, ['posted_at' => '2026-06-23T09:00'] + $body)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('assembly.protocol_notice.late', true));
    }

    public function test_the_recorded_posting_is_validated_and_only_after_closing(): void
    {
        $a = $this->closedAssembly();
        $url = $this->url("/assemblies/{$a->id}/protocol-notice");
        $body = ['posted_at' => '2026-06-18T14:30', 'place' => 'Входа', 'witness' => 'Собственик C'];

        $this->actingAs($this->admin)->put($url, ['witness' => ''] + $body)->assertSessionHasErrors('witness');
        $this->actingAs($this->admin)->put($url, ['place' => ''] + $body)->assertSessionHasErrors('place');
        $this->actingAs($this->admin)->put($url, ['posted_at' => '2026-06-14T10:00'] + $body)->assertSessionHasErrors('posted_at');   // before the meeting
        $this->actingAs($this->admin)->put($url, ['posted_at' => '2026-06-16T10:00'] + $body)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put($url, ['posted_at' => '2027-01-01T10:00'] + $body)->assertSessionHasErrors('posted_at');   // not in the future

        $draft = $this->another($a, 'draft');
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$draft->id}/protocol-notice"), $body)->assertNotFound();

        $viewer = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($viewer)->put($url, $body)->assertForbidden();
    }

    public function test_the_notice_and_the_copy_are_downloadable_only_for_a_closed_assembly_of_this_organization(): void
    {
        $a = $this->closedAssembly();
        $open = $this->another($a, 'held');
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$open->id}/documents/notice"))->assertNotFound();

        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/protocol-notice"), ['posted_at' => '2026-06-18T14:30', 'place' => 'Входа', 'witness' => 'Собственик C']);

        $notice = $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}/documents/notice"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $notice->getContent());
        $copy = $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}/documents/protocol?copy=1"))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('-copy.pdf', $copy->headers->get('content-disposition'));

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/assemblies/{$a->id}/documents/notice")->assertNotFound();
        $this->actingAs($otherAdmin)->put("/app/t/{$other->slug}/assemblies/{$a->id}/protocol-notice", ['posted_at' => '2026-06-18T14:30', 'place' => 'x', 'witness' => 'y'])->assertNotFound();
    }

    public function test_the_notice_names_the_terms_of_the_law(): void
    {
        $a = $this->closedAssembly();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/protocol-notice"), ['posted_at' => '2026-06-18T14:30', 'place' => 'Входа на сградата', 'witness' => 'Собственик C']);

        $html = $this->inTenant($this->tenant, fn () => view('assemblies.pdf.notice', ['assembly' => $a->fresh()->load('building'), 'tenant' => $this->tenant])->render());

        foreach (['чл. 16, ал. 9', '7-дневен срок', 'един месец', 'чл. 38, ал. 1', '14-дневен', 'чл. 40, ал. 2', '30-дневен', '18.06.2026', '14:30', 'Входа на сградата', 'Собственик C'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    // ---- who may represent an owner (ЗУЕС чл. 14) ---------------------------------------------------------------

    private function attend(Assembly $a, array $entries)
    {
        return $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/attendance"), ['entries' => $entries]);
    }

    private function proxy(string $unit, array $o = []): array
    {
        return [...['unit_id' => $this->u[$unit]->id, 'proxy_name' => 'Георги Георгиев', 'proxy_kind' => 'owner', 'proxy_form' => 'oral'], ...$o];
    }

    public function test_an_oral_proxy_from_an_owner_or_the_household_needs_no_document(): void
    {
        $a = $this->held();

        $this->attend($a, [$this->proxy('A'), $this->proxy('B', ['proxy_kind' => 'household', 'proxy_name' => 'Петя Петрова'])])->assertSessionHasNoErrors();

        $row = $this->inTenant($this->tenant, fn () => $a->attendances()->where('unit_id', $this->u['A']->id)->first());
        $this->assertSame(['owner', 'oral', null, null], [$row->proxy_kind->value, $row->proxy_form->value, $row->proxy_certification, $row->proxy_document]);
    }

    public function test_a_written_or_electronic_proxy_needs_its_document_for_the_protocol(): void
    {
        $a = $this->held();

        foreach (['written', 'electronic'] as $form) {
            $this->attend($a, [$this->proxy('A', ['proxy_form' => $form])])->assertSessionHasErrors('entries.0.proxy_document');
            $this->attend($a, [$this->proxy('A', ['proxy_form' => $form, 'proxy_document' => 'имейл от 03.06.2026'])])->assertSessionHasNoErrors();
        }
    }

    public function test_someone_else_needs_a_written_authorization_that_is_certified(): void
    {
        $a = $this->held();
        $third = fn (array $o) => $this->proxy('A', [...['proxy_kind' => 'third_party', 'proxy_form' => 'written', 'proxy_document' => 'пълн. 5/2026'], ...$o]);

        $this->attend($a, [$third(['proxy_form' => 'oral'])])->assertSessionHasErrors('entries.0.proxy_form');
        $this->attend($a, [$third(['proxy_form' => 'electronic'])])->assertSessionHasErrors('entries.0.proxy_form');
        $this->attend($a, [$third([])])->assertSessionHasErrors('entries.0.proxy_certification');                     // no notary, no lawyer
        $this->attend($a, [$third(['proxy_certification' => 'notary'])])->assertSessionHasNoErrors();
        $this->attend($a, [$third(['proxy_certification' => 'lawyer'])])->assertSessionHasNoErrors();

        $this->assertSame('lawyer', $this->inTenant($this->tenant, fn () => $a->attendances()->first()->proxy_certification->value));
    }

    public function test_a_certification_is_only_kept_for_someone_else(): void
    {
        $a = $this->held();

        $this->attend($a, [$this->proxy('A', ['proxy_certification' => 'notary'])])->assertSessionHasNoErrors();

        $this->assertNull($this->inTenant($this->tenant, fn () => $a->attendances()->first()->proxy_certification));
    }

    public function test_a_proxy_needs_to_say_who_and_how(): void
    {
        $a = $this->held();

        $this->attend($a, [['unit_id' => $this->u['A']->id, 'proxy_name' => 'Георги Георгиев']])->assertSessionHasErrors(['entries.0.proxy_kind', 'entries.0.proxy_form']);
        $this->attend($a, [$this->proxy('A', ['proxy_kind' => 'neighbour'])])->assertSessionHasErrors('entries.0.proxy_kind');
    }

    public function test_one_person_represents_at_most_three_owners(): void
    {
        $a = $this->held();

        $this->attend($a, [$this->proxy('A'), $this->proxy('B'), $this->proxy('C')])->assertSessionHasNoErrors();   // three owners

        $four = $this->attend($a, [$this->proxy('A'), $this->proxy('B'), $this->proxy('C'), $this->proxy('D', ['proxy_name' => '  георги   георгиев '])]);
        $four->assertSessionHasErrors(['entries.0.proxy_name', 'entries.3.proxy_name']);   // the same person, whatever the case and the spacing
        $this->assertCount(3, $this->inTenant($this->tenant, fn () => $a->attendances()->get()), 'nothing of the refused save was kept');
    }

    public function test_two_units_of_one_owner_are_one_owner_and_other_proxies_are_counted_apart(): void
    {
        $this->inTenant($this->tenant, fn () => Ownership::create(['unit_id' => $this->u['B']->id, 'person_id' => Person::where('email', 'a@example.com')->value('id'), 'share_numerator' => 1, 'share_denominator' => 2]));
        $a = $this->held();

        // A and B share an owner (Собственик A): with C and D that is three owners (Собственик A, B's other owner, C … and D makes four).
        $this->attend($a, [$this->proxy('A'), $this->proxy('B'), $this->proxy('C')])->assertSessionHasNoErrors();
        $this->attend($a, [$this->proxy('A'), $this->proxy('B'), $this->proxy('C'), $this->proxy('D')])->assertSessionHasErrors('entries.3.proxy_name');

        // Another person for D: fine.
        $this->attend($a, [$this->proxy('A'), $this->proxy('B'), $this->proxy('C'), $this->proxy('D', ['proxy_name' => 'Иван Иванов'])])->assertSessionHasNoErrors();
    }

    public function test_the_protocol_says_who_represented_whom_and_how(): void
    {
        $a = $this->held([$this->item('Точка 1')]);
        $this->attend($a, [$this->proxy('A', ['proxy_kind' => 'third_party', 'proxy_form' => 'written', 'proxy_certification' => 'notary', 'proxy_document' => 'пълн. 5/2026']), $this->proxy('B', ['proxy_name' => 'Мария Колева'])])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();

        $html = $this->protocolHtml($a);

        foreach (['Георги Георгиев', 'Друго лице', 'Нотариална заверка на подписа', 'пълн. 5/2026', 'Мария Колева', 'Друг собственик', 'отразено в протокола'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    // ---- one owner with more than 51 % (чл. 15, ал. 4) and the removal of a person (чл. 17, ал. 2, т. 2) ------------

    private function owner(string $letter): Person
    {
        return $this->inTenant($this->tenant, fn () => Person::where('name', "Собственик $letter")->firstOrFail());
    }

    /** Собственик A owns unit $unit as well (A has 40 of 100). */
    private function aOwns(string $unit, int $num = 1, int $den = 1): void
    {
        $this->inTenant($this->tenant, fn () => Ownership::create(['unit_id' => $this->u[$unit]->id, 'person_id' => $this->owner('A')->id, 'share_numerator' => $num, 'share_denominator' => $den]));
    }

    private function dominant(): ?array
    {
        return $this->inTenant($this->tenant, fn () => DominantOwner::in($this->building->fresh()));
    }

    public function test_one_owner_is_dominant_only_above_51_percent_of_what_they_hold_now(): void
    {
        $this->assertNull($this->dominant(), 'the biggest owner has 40 %');

        $this->inTenant($this->tenant, function () {
            $this->u['C']->update(['ideal_parts' => 19]);
            $this->u['D']->update(['ideal_parts' => 11]);
        });
        $this->aOwns('D');
        $this->assertNull($this->dominant(), '40 + 11 = exactly 51 %: not more than 51');

        $this->inTenant($this->tenant, function () {
            $this->u['C']->update(['ideal_parts' => 18]);
            $this->u['D']->update(['ideal_parts' => 12]);
        });
        $found = $this->dominant();
        $this->assertSame('Собственик A', $found['person']->name);
        $this->assertSame(52.0, $found['pct']);
    }

    public function test_a_share_of_a_unit_counts_by_its_fraction_and_an_ended_ownership_not_at_all(): void
    {
        $this->aOwns('B', 1, 2);                       // half of 30 = 15 → 55
        $this->assertSame(55.0, $this->dominant()['pct']);

        $this->inTenant($this->tenant, fn () => Ownership::where('unit_id', $this->u['B']->id)->where('person_id', $this->owner('A')->id)->update(['valid_to' => '2020-01-01']));
        $this->assertNull($this->dominant(), 'it has ended');
    }

    public function test_a_dominant_owner_raises_the_quorum_to_75_and_it_goes_back_when_ownership_changes(): void
    {
        $a = $this->make();
        $this->assertSame([5100, null], $this->inTenant($this->tenant, fn () => [$a->fresh()->quorum_required_bp, $a->fresh()->dominant_owner_person_id]));

        // A buys unit B (30) after the assembly was made: 70 %.
        $this->aOwns('B');
        $this->agenda($a, [$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/invite"), ['posted_at' => '2026-06-01T10:00'])->assertSessionHasNoErrors();

        $fresh = $this->inTenant($this->tenant, fn () => $a->fresh());
        $this->assertSame([7500, 5100, 70.0], [$fresh->quorum_required_bp, $fresh->quorum_base_bp, $fresh->dominant_owner_pct]);
        $this->assertSame('Собственик A', $this->inTenant($this->tenant, fn () => $fresh->dominantOwner->name));
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('assembly.quorum_required_pct', 75)->where('assembly.dominant_owner.name', 'Собственик A')->where('assembly.dominant_owner.pct', 70));

        // ... and sells it again before the meeting: the ordinary quorum comes back when it starts.
        $this->inTenant($this->tenant, fn () => Ownership::where('unit_id', $this->u['B']->id)->where('person_id', $this->owner('A')->id)->delete());
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/start"))->assertSessionHasNoErrors();

        $started = $this->inTenant($this->tenant, fn () => $a->fresh());
        $this->assertSame([5100, null], [$started->quorum_required_bp, $started->dominant_owner_person_id]);
    }

    public function test_with_a_dominant_owner_51_percent_present_is_not_a_quorum_but_75_is(): void
    {
        $this->aOwns('B');
        $a = $this->held();
        $this->assertSame(7500, $this->inTenant($this->tenant, fn () => $a->fresh()->quorum_required_bp));

        $this->present($a, ['A', 'B', 'C']);   // 90 %
        $this->assertTrue($this->inTenant($this->tenant, fn () => $this->service()->quorum($a->fresh())->reached));

        $this->present($a, ['A', 'B']);        // 70 %: more than 51, less than 75
        $this->assertFalse($this->inTenant($this->tenant, fn () => $this->service()->quorum($a->fresh())->reached));

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->inTenant($this->tenant, fn () => $a->fresh()->quorum_reached));
    }

    public function test_the_repeat_session_keeps_its_own_thresholds_and_the_organization_can_set_the_dominant_quorum(): void
    {
        $this->aOwns('B');
        $a = $this->held();
        $this->present($a, ['A']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/repeat"))->assertSessionHasNoErrors();

        $repeat = $this->inTenant($this->tenant, fn () => Assembly::where('parent_assembly_id', $a->id)->firstOrFail());
        $this->assertSame([2600, null], [$repeat->quorum_required_bp, $repeat->dominant_owner_person_id]);

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'assembly' => ['dominant_quorum_pct' => '80']])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get($this->url('/settings'))->assertInertia(fn (Assert $p) => $p->where('organization.assembly.dominant_quorum_pct', 80));
        $this->tenant->refresh(); // this process holds the old settings
        $b = $this->direct('2027-01-12T18:00');
        $this->assertSame(8000, $this->inTenant($this->tenant, fn () => $b->fresh()->quorum_required_bp));
    }

    public function test_the_protocol_names_the_dominant_owner(): void
    {
        $this->aOwns('B');
        $a = $this->held();
        $this->present($a, ['A', 'B', 'C']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();

        $html = $this->protocolHtml($a->fresh());

        $this->assertStringContainsString('Собственик A — притежава 70,00 % от идеалните части', $html);
        $this->assertStringContainsString('най-малко 75 %', $html);
    }

    private function removal(?Assembly $a = null, string $affected = 'D'): array
    {
        $a ??= $this->make();
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => [
            ['title' => 'Изваждане на собственик', 'decision_type' => 'removal_from_building', 'affected_person_id' => $this->owner($affected)->id],
        ]])->assertSessionHasNoErrors();

        return [$a, $this->items($a)->first()];
    }

    public function test_a_removal_needs_to_name_the_person_it_is_about(): void
    {
        $a = $this->make();

        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => [['title' => 'Изваждане', 'decision_type' => 'removal_from_building']]])
            ->assertSessionHasErrors('items.0.affected_person_id');

        [$a, $item] = $this->removal($a);
        $this->assertSame($this->owner('D')->id, $item->affected_person_id);

        // another kind of point forgets the person
        $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => [['id' => $item->id, 'title' => 'Разни', 'decision_type' => 'majority_of_present', 'affected_person_id' => $this->owner('D')->id]]])->assertSessionHasNoErrors();
        $this->assertNull($this->items($a)->first()->affected_person_id);
    }

    public function test_a_removal_needs_75_percent_of_what_is_left_without_the_person_it_is_about(): void
    {
        $a = $this->held();
        // Re-do the agenda before the meeting would be needed; build the removal on a fresh assembly instead.
        $b = $this->make(['scheduled_at' => '2026-07-15T18:00']);
        [$b, $item] = $this->removal($b);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/invite"), ['posted_at' => '2026-07-01T10:00'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/start"))->assertSessionHasNoErrors();
        $this->assertNotNull($a);

        $this->present($b, ['A', 'B']);
        $this->vote($b, $item, ['A' => 'for', 'B' => 'for']);   // 70 of 90 left = 77.8 %: adopted; of all 100 it would be only 70 %

        $tally = $this->inTenant($this->tenant, fn () => $this->service()->tally($b->fresh(), $item->fresh()));
        $this->assertSame('adopted', $tally->status);
        $this->assertEqualsWithDelta(77.78, $tally->forPct(), 0.01);

        $this->vote($b, $item, ['A' => 'for', 'B' => 'against']);   // 40 of 90: cannot be reached any more
        $this->assertSame('rejected', $this->inTenant($this->tenant, fn () => $this->service()->tally($b->fresh(), $item->fresh()))->status);

        $this->vote($b, $item, ['A' => 'for', 'B' => null]);        // B has not voted yet: 40 + 30 can still make 70
        $this->assertSame('pending', $this->inTenant($this->tenant, fn () => $this->service()->tally($b->fresh(), $item->fresh()))->status);
    }

    public function test_the_person_the_removal_is_about_does_not_vote_and_does_not_count_as_missing(): void
    {
        $b = $this->make(['scheduled_at' => '2026-07-15T18:00']);
        [$b, $item] = $this->removal($b);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/invite"), ['posted_at' => '2026-07-01T10:00']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/start"));
        $this->present($b, ['A', 'B', 'D']);

        $this->vote($b, $item, ['D' => 'against'])->assertSessionHasErrors('votes');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Vote::where('agenda_item_id', $item->id)->count()));

        $this->vote($b, $item, ['A' => 'for', 'B' => 'for'])->assertSessionHasNoErrors();
        $tally = $this->inTenant($this->tenant, fn () => $this->service()->tally($b->fresh(), $item->fresh()));
        $this->assertSame('adopted', $tally->status, 'D is present but is not a missing vote');

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$b->id}"))->assertInertia(fn (Assert $p) => $p->where('items.0.excluded_unit_ids', [$this->u['D']->id]));

        // the owner's own way in (the portal) is closed too
        $user = User::factory()->create();
        $this->expectException(ValidationException::class);
        $this->inTenant($this->tenant, fn () => $this->service()->selfVote($b->fresh(), $item->fresh(), $user, [$this->u['D']->id => 'against']));
    }

    public function test_the_protocol_says_who_was_left_out_of_a_removal(): void
    {
        $b = $this->make(['scheduled_at' => '2026-07-15T18:00']);
        [$b, $item] = $this->removal($b);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/invite"), ['posted_at' => '2026-07-01T10:00']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/start"));
        $this->present($b, ['A', 'B']);
        $this->vote($b, $item, ['A' => 'for', 'B' => 'for']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$b->id}/close"))->assertSessionHasNoErrors();

        $html = $this->protocolHtml($b->fresh());

        $this->assertStringContainsString('без тези на Собственик D', $html);
        $this->assertStringContainsString('77,78', $html);
    }

    // ---- voting without attending (ЗУЕС чл. 17а) -----------------------------------------------------------------

    /** A held assembly with a 75 % point marked for non-attendance voting (and an ordinary one). The clock stands at the meeting. */
    private function naAssembly(bool $allow = true): Assembly
    {
        Carbon::setTestNow('2026-06-15 19:00');
        $a = $this->held([
            ['title' => 'Основен ремонт', 'decision_type' => 'three_quarters_of_all', 'proposal_text' => 'Събира се целева вноска.', 'non_attendance' => true],
            ['title' => 'Разни', 'decision_type' => 'majority_of_present'],
        ]);
        if ($allow) {
            $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/non-attendance"))->assertSessionHasNoErrors();
        }
        Carbon::setTestNow('2026-06-18 10:00'); // three days later: declarations are coming in

        return $a->fresh();
    }

    private function declare(Assembly $a, string $unit, array $o = [])
    {
        $item = $this->items($a)->first();

        return $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/declarations"), [...[
            'unit_id' => $this->u[$unit]->id, 'signer_name' => "Собственик $unit Петров Иванов", 'form' => 'paper', 'document_ref' => "дкл. $unit/2026", 'received_on' => '2026-06-17',
            'choices' => [$item->id => 'for'],
        ], ...$o]);
    }

    private function naTally(Assembly $a, int $position = 1)
    {
        return $this->inTenant($this->tenant, fn () => $this->service()->tally($a->fresh(), AgendaItem::where('assembly_id', $a->id)->where('position', $position)->firstOrFail()));
    }

    public function test_only_some_decisions_can_be_marked_for_non_attendance_voting_and_they_need_a_draft(): void
    {
        $a = $this->make();
        $put = fn (array $item) => $this->actingAs($this->admin)->put($this->url("/assemblies/{$a->id}/agenda"), ['items' => [$item]]);

        $put(['title' => 'Разни', 'decision_type' => 'majority_of_present', 'proposal_text' => 'х', 'non_attendance' => true])->assertSessionHasErrors('items.0.non_attendance');
        $put(['title' => 'Ремонт', 'decision_type' => 'three_quarters_of_all', 'non_attendance' => true])->assertSessionHasErrors('items.0.proposal_text');
        $put(['title' => 'Ремонт', 'decision_type' => 'three_quarters_of_all', 'proposal_text' => 'Проект', 'non_attendance' => true])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p->where('items.0.non_attendance', true));
    }

    public function test_the_invitation_carries_the_draft_decisions_and_the_term_for_declarations(): void
    {
        $a = $this->make(['scheduled_at' => '2026-06-15T18:00']);
        $this->agenda($a, [['title' => 'Основен ремонт', 'decision_type' => 'fifty_one_of_all', 'proposal_text' => 'Одобрява се ремонт на покрива.', 'non_attendance' => true], $this->item('Разни')]);
        $this->inTenant($this->tenant, fn () => $this->building->update(['board_email' => 'es@example.com']));

        $html = $this->inTenant($this->tenant, fn () => view('assemblies.pdf.invitation', [
            'assembly' => $a->fresh()->load('building', 'calledBy', 'items'), 'tenant' => $this->tenant, 'rules' => $this->service()->rules(),
        ])->render());

        foreach (['Проекторешения при неприсъствено гласуване', 'Одобрява се ремонт на покрива.', '22.06.2026', 'es@example.com', 'чл. 17а'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('Разни</b>', substr($html, strpos($html, 'Проекторешения')), 'only the marked points are listed');
    }

    public function test_the_assembly_decides_it_at_the_meeting_and_needs_a_marked_point(): void
    {
        Carbon::setTestNow('2026-06-15 19:00');
        $plain = $this->held([$this->item('Точка')]);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$plain->id}/non-attendance"))->assertSessionHasErrors('assembly');

        $a = $this->naAssembly();
        $fresh = $this->inTenant($this->tenant, fn () => $a->fresh());
        $this->assertTrue($fresh->non_attendance_voting);
        $this->assertSame('2026-06-22', $fresh->non_attendance_ends_on->toDateString());
        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('assembly.non_attendance_voting', true)->where('assembly.non_attendance_ends_on', '2026-06-22')->where('assembly.accepts_declarations', true));
    }

    public function test_a_declaration_records_the_vote_of_a_unit_that_did_not_attend(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);

        $this->declare($a, 'C')->assertSessionHasNoErrors();

        $declaration = $this->inTenant($this->tenant, fn () => $a->declarations()->firstOrFail());
        $this->assertSame(['Собственик C Петров Иванов', 'paper', 'дкл. C/2026', '2026-06-17'], [$declaration->signer_name, $declaration->form->value, $declaration->document_ref, $declaration->received_on->toDateString()]);
        $vote = $this->inTenant($this->tenant, fn () => Vote::where('declaration_id', $declaration->id)->firstOrFail());
        $this->assertSame(['for', 'written', 20.0], [$vote->choice->value, $vote->recorded_via, (float) $vote->ideal_parts_snapshot]);

        $this->declare($a, 'C', ['choices' => [$this->items($a)->first()->id => 'against']])->assertSessionHasNoErrors(); // recording again replaces
        $this->assertSame([1, 1], $this->inTenant($this->tenant, fn () => [$a->declarations()->count(), Vote::where('declaration_id', $declaration->id)->count()]));
        $this->assertSame('against', $this->inTenant($this->tenant, fn () => Vote::where('declaration_id', $declaration->id)->value('choice'))->value);
    }

    public function test_a_declaration_is_refused_for_a_present_unit_a_late_or_early_date_and_a_point_not_marked(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $second = $this->items($a)->last();

        $this->declare($a, 'A')->assertSessionHasErrors('unit_id');                                                  // A attended
        $this->declare($a, 'C', ['received_on' => '2026-06-14'])->assertSessionHasErrors('received_on');             // before the meeting
        $this->declare($a, 'C', ['received_on' => '2026-06-23'])->assertSessionHasErrors('received_on');             // after the 7 days
        $this->declare($a, 'C', ['choices' => [$second->id => 'for']])->assertSessionHasErrors('choices');          // not a marked point
        $this->declare($a, 'C', ['choices' => [$this->items($a)->first()->id => '']])->assertSessionHasErrors('choices');
        $this->declare($a, 'C', ['signer_name' => ''])->assertSessionHasErrors('signer_name');
        $this->declare($a, 'C', ['form' => 'fax'])->assertSessionHasErrors('form');
        $this->declare($a, 'C', ['document_ref' => ''])->assertSessionHasErrors('document_ref');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $a->declarations()->count()));
    }

    public function test_declarations_are_not_taken_before_the_decision_or_after_the_seven_days(): void
    {
        $a = $this->naAssembly(allow: false);
        $this->present($a, ['A', 'B']);
        $this->declare($a, 'C')->assertSessionHasErrors('declaration');

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/non-attendance"))->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-06-22 12:00');
        $this->declare($a, 'C', ['received_on' => '2026-06-22'])->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-06-23 09:00');
        $this->declare($a, 'D', ['received_on' => '2026-06-22'])->assertSessionHasErrors('declaration');
    }

    public function test_declared_votes_count_for_the_decision_and_it_stays_open_while_they_may_still_come(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $one = $this->items($a)->first();
        $this->vote($a, $one, ['A' => 'for', 'B' => 'for']);

        // 70 of 100 for, 75 needed; C and D (30) have not declared and still may: not decided.
        $this->assertSame('pending', $this->naTally($a)->status);

        $this->declare($a, 'C')->assertSessionHasNoErrors();   // + 20 = 90
        $tally = $this->naTally($a);
        $this->assertSame('adopted', $tally->status);
        $this->assertEqualsWithDelta(90.0, $tally->forPct(), 0.001);
    }

    public function test_a_point_is_rejected_as_soon_as_even_the_declarations_cannot_save_it(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $one = $this->items($a)->first();
        $this->vote($a, $one, ['A' => 'for']);
        $this->assertSame('pending', $this->naTally($a)->status, 'B has not voted: 40 + 30 + the 30 that are absent can still make 100');

        $this->vote($a, $one, ['A' => 'for', 'B' => 'against']);
        $this->assertSame('rejected', $this->naTally($a)->status, '40 + the 30 that are absent is 70, less than 75 — declarations cannot save it');
    }

    public function test_the_assembly_cannot_be_closed_before_the_declarations_are_in_and_the_result_includes_them(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $this->vote($a, $this->items($a)->first(), ['A' => 'for', 'B' => 'for']);
        $this->declare($a, 'C')->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-06-22 10:00');   // the last day
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasErrors('assembly');
        $this->assertSame(AssemblyStatus::Held, $this->inTenant($this->tenant, fn () => $a->fresh()->status));

        Carbon::setTestNow('2026-06-23 10:00');
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();

        $item = $this->items($a)->first();
        $this->assertSame('adopted', $item->result);
        $this->assertEqualsWithDelta(90.0, $item->for_pct, 0.001);
        $this->assertSame('2026-06-29', $this->inTenant($this->tenant, fn () => $a->fresh()->protocolDueOn()->toDateString()), 'the protocol: 7 days after the end of the voting');
    }

    public function test_ending_the_meeting_locks_attendance_and_votes_but_not_the_declarations(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $one = $this->items($a)->first();

        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/end-meeting"))->assertSessionHasNoErrors();

        $this->present($a, ['A', 'B', 'C'])->assertSessionHasErrors('assembly');
        $this->vote($a, $one, ['A' => 'for'])->assertSessionHasErrors('assembly');
        $this->declare($a, 'C')->assertSessionHasNoErrors();

        $plain = $this->another($a, 'held');
        $this->inTenant($this->tenant, fn () => $plain->update(['non_attendance_voting' => false, 'non_attendance_ends_on' => null, 'meeting_ended_at' => null]));
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$plain->id}/end-meeting"))->assertSessionHasErrors('assembly'); // it needs the decision
    }

    public function test_a_unit_that_declared_cannot_be_marked_present(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $this->declare($a, 'C')->assertSessionHasNoErrors();

        $this->present($a, ['A', 'B', 'C'])->assertSessionHasErrors('attendance');

        $declaration = $this->inTenant($this->tenant, fn () => $a->declarations()->firstOrFail());
        $this->actingAs($this->admin)->delete($this->url("/declarations/{$declaration->id}"))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Vote::where('declaration_id', $declaration->id)->count()), 'its votes went with it');
        $this->present($a, ['A', 'B', 'C'])->assertSessionHasNoErrors();
    }

    public function test_declarations_are_for_those_who_record_votes_and_stay_inside_the_organization(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);

        $owner = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($owner)->post($this->url("/assemblies/{$a->id}/declarations"), ['unit_id' => $this->u['C']->id])->assertForbidden();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/assemblies/{$a->id}/declarations", ['unit_id' => $this->u['C']->id])->assertNotFound();
        $this->declare($a, 'C')->assertSessionHasNoErrors();
        $declaration = $this->inTenant($this->tenant, fn () => $a->declarations()->firstOrFail());
        $this->actingAs($otherAdmin)->delete("/app/t/{$other->slug}/declarations/{$declaration->id}")->assertNotFound();
    }

    public function test_the_protocol_records_the_decision_the_declarations_and_who_voted_that_way(): void
    {
        $a = $this->naAssembly();
        $this->present($a, ['A', 'B']);
        $this->vote($a, $this->items($a)->first(), ['A' => 'for', 'B' => 'for']);
        $this->declare($a, 'C')->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-06-23 10:00');
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();

        $html = $this->protocolHtml($a->fresh());

        foreach (['Неприсъствено гласуване', 'до 22.06.2026', 'Собственик C Петров Иванов', 'дкл. C/2026', '17.06.2026', 'неприсъствено', 'декларация от Собственик C Петров Иванов', 'чл. 16, ал. 5'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    // ---- co-owned units: one voice, and the system says so (ЗУЕС чл. 17, ал. 1) ---------------------------------------

    private function coOwn(string $unit, string $letter, array $o = []): void
    {
        $this->inTenant($this->tenant, fn () => Ownership::create([...['unit_id' => $this->u[$unit]->id, 'person_id' => $this->owner($letter)->id, 'share_numerator' => 1, 'share_denominator' => 2], ...$o]));
    }

    public function test_a_unit_with_several_owners_is_co_owned_but_not_by_one_person_twice_or_an_ended_ownership(): void
    {
        $unit = fn (string $n) => $this->inTenant($this->tenant, fn () => Unit::with('ownerships')->find($this->u[$n]->id));

        $this->assertFalse($unit('A')->isCoOwned());

        $this->coOwn('A', 'A');                                       // the same person again
        $this->assertFalse($unit('A')->isCoOwned());

        $this->coOwn('B', 'C', ['valid_to' => '2020-01-01']);         // an ownership that ended
        $this->assertFalse($unit('B')->isCoOwned());

        $this->coOwn('B', 'C');                                       // a second owner now
        $this->assertTrue($unit('B')->isCoOwned());
    }

    public function test_the_attendance_marks_co_owned_units(): void
    {
        $this->coOwn('B', 'C');
        $a = $this->held();

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$a->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('units', fn ($units) => collect($units)->mapWithKeys(fn ($u) => [$u['label'] => $u['co_owned']])->filter()->keys()->count() === 1));
    }

    public function test_the_protocol_footnotes_a_co_owned_unit_that_took_part_and_only_then(): void
    {
        $a = $this->held([$this->item('Точка 1')]);
        $this->present($a, ['A', 'B']);
        $this->vote($a, $this->items($a)->first(), ['A' => 'for', 'B' => 'for']);
        $this->actingAs($this->admin)->post($this->url("/assemblies/{$a->id}/close"))->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Съсобствен обект: гласува се с един глас', $this->protocolHtml($a->fresh()));

        $this->coOwn('B', 'C');
        $html = $this->protocolHtml($a->fresh());
        $this->assertStringContainsString('Съсобствен обект: гласува се с един глас', $html);
        $this->assertStringContainsString('чл. 17, ал. 1', $html);
    }
}
