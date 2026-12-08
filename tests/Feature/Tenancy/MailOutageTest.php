<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Announcement;
use App\Models\Building;
use App\Models\Invitation;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Role;
use App\Models\Signal;
use App\Models\Unit;
use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** A mail server outage must never turn the action that triggered the mail into a 500. */
class MailOutageTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    protected bool $allowReportedExceptions = true;

    private $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());

        // Every notification attempt explodes, like an unreachable SMTP host.
        $broken = new class extends ChannelManager
        {
            public function __construct() {}

            public function send($notifiables, $notification): void
            {
                throw new RuntimeException('SMTP host unreachable');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                throw new RuntimeException('SMTP host unreachable');
            }
        };
        Notification::swap($broken);
        $this->app->instance(Dispatcher::class, $broken);
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    public function test_two_factor_is_switched_off_even_if_the_mail_cannot_be_sent(): void
    {
        $twoFactor = app(TwoFactor::class);
        $twoFactor->start($this->admin);
        $google2fa = app(Google2FA::class);
        $twoFactor->confirm($this->admin, $google2fa->getCurrentOtp($this->admin->two_factor_secret));
        $this->assertTrue($this->admin->fresh()->hasTwoFactor());

        $this->actingAs($this->admin)->delete('/app/profile/two-factor', ['password' => 'password'])
            ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('errors');

        $this->assertFalse($this->admin->fresh()->hasTwoFactor());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_invitations_are_saved_even_if_the_mail_cannot_be_sent(): void
    {
        $role = $this->inTenant($this->tenant, fn () => Role::where('key', 'cashier')->value('id'));

        $this->actingAs($this->admin)->post($this->url('/members/invite'), ['email' => 'new@example.com', 'role_id' => $role])
            ->assertRedirect()->assertSessionHas('warning')->assertSessionMissing('errors');

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Invitation::count()));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_assigning_and_status_changes_work_without_mail(): void
    {
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        [$signal, $reporter] = $this->inTenant($this->tenant, function () {
            $building = Building::factory()->create();
            $person = Person::factory()->create(['email' => 'reporter@example.com']);

            return [Signal::create(['building_id' => $building->id, 'category' => 'elevator', 'title' => 'Спрян', 'reporter_person_id' => $person->id]), $person];
        });

        $this->actingAs($this->admin)->post($this->url("/signals/{$signal->id}/assign"), ['assigned_to_user_id' => $manager->id])->assertSessionHas('success');
        $this->actingAs($this->admin)->post($this->url("/signals/{$signal->id}/status"), ['status' => 'resolved'])->assertSessionHas('success');

        $this->assertSame([$manager->id, 'resolved'], [$signal->fresh()->assigned_to_user_id, $signal->fresh()->status->value]);
    }

    public function test_an_announcement_is_not_marked_as_sent_when_nothing_could_be_delivered(): void
    {
        $announcement = $this->inTenant($this->tenant, function () {
            $building = Building::factory()->create();
            $unit = Unit::factory()->create(['building_id' => $building->id]);
            Ownership::create(['unit_id' => $unit->id, 'person_id' => Person::factory()->create(['email' => 'o@example.com'])->id, 'share_numerator' => 1, 'share_denominator' => 1]);

            return Announcement::create(['title' => 'Важно', 'body' => 'Текст', 'notify_by_email' => true]);
        });

        $this->actingAs($this->admin)->post($this->url("/announcements/{$announcement->id}/send"))->assertSessionHas('success');

        $this->assertNull($announcement->fresh()->emailed_at);   // the hourly command will try again
    }
}
