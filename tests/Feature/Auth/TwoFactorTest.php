<?php

namespace Tests\Feature\Auth;

use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SignInSecurityNotification;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    /** A user with the second factor already on; returns the recovery codes. */
    private function withTwoFactor(User $user): array
    {
        $service = app(TwoFactor::class);
        $service->start($user);
        $codes = $service->confirm($user, $this->code($user));
        $user->forceFill(['two_factor_last_step' => null])->save(); // the code used to confirm may be used again in the test

        return $codes;
    }

    private function code(User $user, int $stepOffset = 0): string
    {
        $google2fa = app(Google2FA::class);

        return $google2fa->oathTotp($user->fresh()->two_factor_secret, $google2fa->getTimestamp() + $stepOffset);
    }

    private function passwordStep(User $user, array $extra = []): TestResponse
    {
        return $this->post('/app/login', ['email' => $user->email, 'password' => 'password', ...$extra]);
    }

    private function journal(Tenant $tenant, string $action): int
    {
        return $this->inTenant($tenant, fn () => AuditLog::where('action', $action)->count());
    }

    // --- signing in --------------------------------------------------------------------------------------------------

    public function test_the_password_alone_does_not_sign_in_a_user_with_two_factor(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);

        $this->passwordStep($user)->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        $this->get(route('two-factor.login'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/TwoFactorChallenge'));

        $this->post(route('two-factor.login'), ['code' => $this->code($user)])->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_user_without_two_factor_signs_in_with_the_password(): void
    {
        $user = User::factory()->create();

        $this->passwordStep($user)->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_never_reaches_the_code_step(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);

        $this->post('/app/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->get(route('two-factor.login'))->assertRedirect(route('login'));
        $this->post(route('two-factor.login'), ['code' => $this->code($user)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_wrong_code_is_refused_and_attempts_are_limited(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);
        $this->passwordStep($user);

        $this->post(route('two-factor.login'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('two-factor.login'), ['code' => 'abc'])->assertSessionHasErrors('code');
        $this->assertGuest();

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('two-factor.login'), ['code' => '000000']);
        }

        // Five wrong codes: even the right one waits now.
        $this->post(route('two-factor.login'), ['code' => $this->code($user)])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_code_works_once(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);
        $code = $this->code($user);

        $this->passwordStep($user);
        $this->post(route('two-factor.login'), ['code' => $code]);
        $this->assertAuthenticatedAs($user);
        $this->post('/app/logout');

        $this->passwordStep($user);
        $this->post(route('two-factor.login'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();

        // The code of the previous step is older than the one used: refused too. The next one is accepted.
        $this->post(route('two-factor.login'), ['code' => $this->code($user, -1)])->assertSessionHasErrors('code');
        $this->post(route('two-factor.login'), ['code' => $this->code($user, 1)]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_recovery_code_signs_in_once_and_is_journalled(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);
        $codes = $this->withTwoFactor($user);

        $this->passwordStep($user);
        $this->post(route('two-factor.login'), ['recovery_code' => strtolower(str_replace('-', ' ', $codes[0]))])
            ->assertSessionHas('warning');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(TwoFactor::RECOVERY_CODES - 1, app(TwoFactor::class)->recoveryCodesLeft($user->fresh()));
        $this->assertSame(1, $this->journal($tenant, 'two_factor_recovery_used'));
        $this->post('/app/logout');

        $this->passwordStep($user);
        $this->post(route('two-factor.login'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
        $this->post(route('two-factor.login'), ['recovery_code' => $codes[1]]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_code_step_expires(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);
        $this->passwordStep($user);

        $this->travel(11)->minutes();

        $this->post(route('two-factor.login'), ['code' => $this->code($user)])
            ->assertRedirect(route('login'))->assertSessionHas('status', __('two_factor.expired'));
        $this->assertGuest();
    }

    public function test_remember_me_survives_the_code_step(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);

        $this->passwordStep($user, ['remember' => true]);
        $response = $this->post(route('two-factor.login'), ['code' => $this->code($user)]);

        $this->assertAuthenticatedAs($user);
        $this->assertNotEmpty(collect($response->headers->getCookies())->filter(fn ($c) => str_starts_with($c->getName(), 'remember_web_'))->all());
    }

    // --- profile -----------------------------------------------------------------------------------------------------

    public function test_switching_on_needs_the_password_and_a_code_from_the_app(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);
        $other = $this->createTenant();
        $this->addMember($other, SystemRole::Cashier, $user);
        $rememberToken = $user->remember_token;

        $this->actingAs($user)->post(route('two-factor.enable'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->two_factor_secret);

        $this->post(route('two-factor.enable'), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->hasTwoFactor()); // not before a code proves the app has it

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $p) => $p
            ->where('twoFactor.enabled', false)
            ->where('twoFactor.pending.qr', fn ($svg) => str_starts_with($svg, '<svg'))
            ->where('twoFactor.pending.secret', fn ($s) => str_replace(' ', '', $s) === $user->fresh()->two_factor_secret));

        $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $this->post(route('two-factor.confirm'), ['code' => $this->code($user)])->assertSessionHas('recovery_codes');
        $codes = session('recovery_codes');
        $fresh = $user->fresh();

        $this->assertTrue($fresh->hasTwoFactor());
        $this->assertCount(TwoFactor::RECOVERY_CODES, $codes);
        $this->assertNotContains($codes[0], $fresh->two_factor_recovery_codes); // only hashes are kept
        $this->assertNotSame($rememberToken, $fresh->remember_token); // remembered devices must sign in again
        $this->assertSame(1, $this->journal($tenant, 'two_factor_enabled'));
        $this->assertSame(1, $this->journal($other, 'two_factor_enabled'));

        // Shown once: on the page the confirmation leads back to, and never again.
        $this->get(route('profile.edit'))->assertInertia(fn (Assert $p) => $p->where('recoveryCodes', $codes));
        $this->get(route('profile.edit'))->assertInertia(fn (Assert $p) => $p->where('twoFactor.enabled', true)->where('twoFactor.codes_left', TwoFactor::RECOVERY_CODES)->where('recoveryCodes', null));
    }

    public function test_the_secret_is_never_serialized(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);

        $array = $user->fresh()->toArray();
        $this->assertArrayNotHasKey('two_factor_secret', $array);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $array);
        // Encrypted at rest.
        $this->assertNotSame($user->fresh()->two_factor_secret, DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
    }

    public function test_new_recovery_codes_replace_the_old_ones(): void
    {
        $user = User::factory()->create();
        $old = $this->withTwoFactor($user);

        $this->actingAs($user)->post(route('two-factor.recovery-codes'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post(route('two-factor.recovery-codes'), ['password' => 'password'])->assertSessionHas('recovery_codes');
        $new = session('recovery_codes');

        $service = app(TwoFactor::class);
        $this->assertFalse($service->acceptRecoveryCode($user->fresh(), $old[0]));
        $this->assertTrue($service->acceptRecoveryCode($user->fresh(), $new[0]));
    }

    public function test_switching_off_needs_the_password(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);
        $this->withTwoFactor($user);

        $this->actingAs($user)->delete(route('two-factor.disable'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertTrue($user->fresh()->hasTwoFactor());

        $this->delete(route('two-factor.disable'), ['password' => 'password'])->assertSessionHasNoErrors();
        $fresh = $user->fresh();
        $this->assertFalse($fresh->hasTwoFactor());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertSame(1, $this->journal($tenant, 'two_factor_disabled'));

        $this->post('/app/logout');
        $this->passwordStep($user)->assertRedirect(route('home', absolute: false));
    }

    public function test_a_setup_that_was_never_confirmed_is_dropped_without_the_password(): void
    {
        $user = User::factory()->create();
        app(TwoFactor::class)->start($user);

        $this->actingAs($user)->delete(route('two-factor.disable'))->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_an_admin_acting_as_someone_cannot_change_their_two_factor(): void
    {
        $user = User::factory()->create();
        $this->withTwoFactor($user);

        $this->actingAs($user)->withSession(['impersonator_id' => User::factory()->create()->id])
            ->delete(route('two-factor.disable'), ['password' => 'password'])->assertForbidden();
        $this->post(route('two-factor.enable'), ['password' => 'password'])->assertForbidden();
        $this->assertTrue($user->fresh()->hasTwoFactor());
    }

    // --- mail to the user ---------------------------------------------------------------------------------------------

    /** @return list<string> the subjects of the security mails the user got, in order */
    private function securityMails(User $user): array
    {
        return Notification::sent($user, SignInSecurityNotification::class)->map(fn ($n) => $n->toMail($user)->subject)->values()->all();
    }

    public function test_the_user_is_mailed_about_every_change_of_their_sign_in(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $codes = $this->withTwoFactor($user);

        $this->actingAs($user)->post(route('two-factor.recovery-codes'), ['password' => 'password']);
        $codes = session('recovery_codes');
        $this->post('/app/logout');

        $this->passwordStep($user);
        $this->post(route('two-factor.login'), ['recovery_code' => $codes[0]]);
        $this->delete(route('two-factor.disable'), ['password' => 'password']);

        $this->assertSame([
            __('sign_in.mail.two_factor_enabled.subject'),
            __('sign_in.mail.two_factor_recovery_regenerated.subject'),
            __('sign_in.mail.two_factor_recovery_used.subject'),
            __('sign_in.mail.two_factor_disabled.subject'),
        ], $this->securityMails($user));

        // The recovery-code mail says how many are left, when and from where, and what to do if it was not the user.
        $mail = Notification::sent($user, SignInSecurityNotification::class)[2]->toMail($user);
        $text = implode("\n", $mail->introLines);
        $this->assertStringContainsString((string) (TwoFactor::RECOVERY_CODES - 1), $text);
        $this->assertStringContainsString(now('Europe/Sofia')->format('d.m.Y'), $text); // the IP is left out when running in the console, as in the journal
        $this->assertStringContainsString(__('sign_in.mail.not_you'), $text);
        $this->assertSame(route('profile.edit'), $mail->actionUrl);
        $this->assertNotEmpty((string) $mail->render());
    }

    public function test_failed_attempts_and_unconfirmed_setups_send_nothing(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('two-factor.enable'), ['password' => 'password']);
        $this->post(route('two-factor.confirm'), ['code' => '000000']);
        $this->delete(route('two-factor.disable'));

        Notification::assertNothingSentTo($user);
    }

    // --- the organization's rule -------------------------------------------------------------------------------------

    private function requireTwoFactor(Tenant $tenant, string $policy): void
    {
        $tenant->forceFill(['settings' => [...($tenant->settings ?? []), 'two_factor' => $policy]])->save();
    }

    private function sentToProfile(TestResponse $response): bool
    {
        return $response->isRedirect(route('profile.edit'));
    }

    public function test_staff_must_set_it_up_where_the_organization_requires_it(): void
    {
        $tenant = $this->createTenant();
        $elsewhere = $this->createTenant();
        $cashier = $this->addMember($tenant, SystemRole::Cashier);
        $this->addMember($elsewhere, SystemRole::Cashier, $cashier);
        $owner = $this->addMember($tenant, SystemRole::Owner);
        $this->requireTwoFactor($tenant, 'staff');

        $response = $this->actingAs($cashier)->get("/app/t/{$tenant->slug}");
        $this->assertTrue($this->sentToProfile($response));
        $response->assertSessionHas('warning', __('two_factor.required', ['organization' => $tenant->name]));
        $this->getJson("/app/t/{$tenant->slug}/payments")->assertForbidden();

        // Another organization with no such rule is not affected.
        $this->assertFalse($this->sentToProfile($this->get("/app/t/{$elsewhere->slug}")));

        // The profile says which organization asks for it (and is not itself blocked).
        $this->get(route('profile.edit'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('twoFactor.required_by', [$tenant->name]));

        // Owners are not staff.
        $this->assertFalse($this->sentToProfile($this->actingAs($owner)->get("/app/t/{$tenant->slug}")));

        $this->withTwoFactor($cashier);
        $this->assertFalse($this->sentToProfile($this->actingAs($cashier->fresh())->get("/app/t/{$tenant->slug}")));
    }

    public function test_all_includes_owners(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->addMember($tenant, SystemRole::Owner);
        $this->requireTwoFactor($tenant, 'all');

        $this->assertTrue($this->sentToProfile($this->actingAs($owner)->get("/app/t/{$tenant->slug}")));
    }

    public function test_an_admin_acting_as_a_member_is_not_stopped(): void
    {
        $tenant = $this->createTenant();
        $cashier = $this->addMember($tenant, SystemRole::Cashier);
        $this->requireTwoFactor($tenant, 'staff');

        $response = $this->actingAs($cashier)->withSession(['impersonator_id' => User::factory()->create()->id])->get("/app/t/{$tenant->slug}");
        $this->assertFalse($this->sentToProfile($response));
    }

    public function test_the_rule_is_set_in_the_organization_settings_and_journalled(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $this->withTwoFactor($admin); // or the admin would be sent to the profile right after saving
        $cashier = $this->addMember($tenant, SystemRole::Cashier);

        $this->actingAs($admin)->get("/app/t/{$tenant->slug}/settings")->assertInertia(fn (Assert $p) => $p->where('organization.two_factor', 'off'));

        $this->put("/app/t/{$tenant->slug}/settings", ['name' => $tenant->name, 'two_factor' => 'everyone'])->assertSessionHasErrors('two_factor');
        $this->put("/app/t/{$tenant->slug}/settings", ['name' => $tenant->name, 'two_factor' => 'staff'])->assertSessionHasNoErrors();
        $this->assertSame('staff', $tenant->fresh()->settings['two_factor']);
        $this->assertSame(1, $this->journal($tenant, 'two_factor_policy'));

        // Saving the form without the field keeps the rule; saving it unchanged writes nothing to the journal.
        $this->put("/app/t/{$tenant->slug}/settings", ['name' => $tenant->name])->assertSessionHasNoErrors();
        $this->put("/app/t/{$tenant->slug}/settings", ['name' => $tenant->name, 'two_factor' => 'staff'])->assertSessionHasNoErrors();
        $this->assertSame('staff', $tenant->fresh()->settings['two_factor']);
        $this->assertSame(1, $this->journal($tenant, 'two_factor_policy'));

        $this->actingAs($cashier)->put("/app/t/{$tenant->slug}/settings", ['name' => $tenant->name, 'two_factor' => 'off']);
        $this->assertSame('staff', $tenant->fresh()->settings['two_factor']);
    }

    public function test_the_members_list_shows_who_has_it(): void
    {
        $tenant = $this->createTenant($admin = User::factory()->create());
        $cashier = $this->addMember($tenant, SystemRole::Cashier);
        $this->withTwoFactor($cashier);

        $this->actingAs($admin)->get("/app/t/{$tenant->slug}/members")->assertInertia(fn (Assert $p) => $p
            ->where('members', fn ($members) => collect($members)->firstWhere('email', $cashier->email)['two_factor'] === true
                && collect($members)->firstWhere('email', $admin->email)['two_factor'] === false));
    }
}
