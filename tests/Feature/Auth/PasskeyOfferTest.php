<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Passkey;
use App\Models\User;
use App\Notifications\SignInSecurityNotification;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SoftwareAuthenticator;
use Tests\TestCase;

/** The passkey the password manager saves on its own right after a sign-in with the password (conditional create). */
class PasskeyOfferTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const ORIGIN = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config(['passkeys.rp_id' => 'localhost', 'passkeys.origins' => [self::ORIGIN]]);
        Notification::fake();
    }

    private function signInWithPassword(User $user): void
    {
        $this->post('/app/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
    }

    private function offered(): bool
    {
        $offered = null;
        $this->get(route('profile.edit'))->assertInertia(function (Assert $p) use (&$offered) {
            $offered = $p->toArray()['props']['passkeyOffer'];
        });

        return $offered;
    }

    /** What the browser does when the prop says so: options, then the password manager's silent answer (no presence, no verification). */
    private function saveAutomatically(SoftwareAuthenticator $device): array
    {
        $options = $this->postJson(route('passkeys.offer.options'))->assertOk()->json();

        return [$options, $this->postJson(route('passkeys.offer.store'), [
            'credential' => json_encode($device->create($options, self::ORIGIN, userVerified: false, userPresent: false)),
        ])];
    }

    public function test_the_password_manager_may_save_a_passkey_right_after_a_password_sign_in(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);
        $this->signInWithPassword($user);
        $this->assertTrue($this->offered());

        [$options, $saved] = $this->saveAutomatically(new SoftwareAuthenticator);
        $this->assertSame('localhost', $options['rp']['id']); // for signalUnknownCredential, if the answer is refused
        $this->assertSame('preferred', $options['authenticatorSelection']['userVerification']); // there is no dialog to ask in
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertArrayNotHasKey('mediation', $options); // a server-side setting only; the browser is told by the page
        $saved->assertCreated()->assertJson(['name' => 'Google Password Manager']);

        $this->assertSame(1, $user->passkeys()->count());
        $this->assertSame(1, $this->inTenant($tenant, fn () => AuditLog::where('action', 'passkey_added_automatically')->count()));
        // Not "you just did this": the mail says what to do if it was not them.
        Notification::assertSentTo($user, SignInSecurityNotification::class, fn ($n) => $n->event() === 'passkey_added_automatically'
            && str_contains(implode(' ', $n->toMail($user)->introLines), __('sign_in.mail.not_you')));

        // Asked once per sign-in: the offer is gone, and so is the notice after it is shown.
        $this->get(route('profile.edit'))->assertInertia(fn (Assert $p) => $p
            ->where('passkeyOffer', false)
            ->where('flash.success', __('passkeys.added_automatically', ['name' => 'Google Password Manager'])));
        $this->postJson(route('passkeys.offer.options'))->assertNoContent();
    }

    public function test_the_automatic_passkey_then_signs_in_with_verification_as_any_other(): void
    {
        $user = User::factory()->create();
        $device = new SoftwareAuthenticator;
        $this->signInWithPassword($user);
        $this->saveAutomatically($device)[1]->assertCreated();
        $this->post('/app/logout');

        $options = $this->postJson(route('passkeys.login-options'))->json();
        $this->post(route('passkeys.login'), ['credential' => json_encode($device->get($options, self::ORIGIN, $user->id, userVerified: false))])
            ->assertSessionHasErrors('passkey');
        $this->assertGuest();

        $options = $this->postJson(route('passkeys.login-options'))->json();
        $this->post(route('passkeys.login'), ['credential' => json_encode($device->get($options, self::ORIGIN, $user->id))]);
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($this->offered()); // signed in with a passkey: nothing to offer
    }

    public function test_with_two_factor_the_offer_comes_only_after_the_code(): void
    {
        $user = User::factory()->create();
        $twoFactor = app(TwoFactor::class);
        $twoFactor->start($user);
        $twoFactor->confirm($user, app(Google2FA::class)->getCurrentOtp($user->two_factor_secret));
        $user->forceFill(['two_factor_last_step' => null])->save(); // the code used to confirm may be used again here

        $this->signInWithPassword($user);
        $this->postJson(route('passkeys.offer.options'))->assertUnauthorized(); // not signed in yet

        $this->post(route('two-factor.login'), ['code' => app(Google2FA::class)->getCurrentOtp($user->fresh()->two_factor_secret)])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($this->offered());
    }

    public function test_there_is_no_offer_without_a_password_sign_in_or_after_it_runs_out(): void
    {
        $user = User::factory()->create();

        // Signed in some other way (here: as the tests do; for real a remembered session or a passkey).
        $this->actingAs($user);
        $this->assertFalse($this->offered());
        $this->postJson(route('passkeys.offer.options'))->assertNoContent();

        $this->post('/app/logout');
        $this->signInWithPassword($user);
        $this->travel(11)->minutes();
        $this->assertFalse($this->offered());
        $this->postJson(route('passkeys.offer.options'))->assertNoContent();
    }

    public function test_presence_is_waived_only_for_the_automatic_passkey(): void
    {
        $user = User::factory()->create();
        $device = new SoftwareAuthenticator;

        // The profile's button: the user must be there and verified, as before.
        $options = $this->actingAs($user)->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->post(route('passkeys.store'), ['credential' => json_encode($device->create($options, self::ORIGIN, userPresent: false))])
            ->assertSessionHasErrors(['passkey' => __('passkeys.errors.invalid')]);

        // Options from the profile cannot be used for the automatic route either (it checks against its own).
        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->postJson(route('passkeys.offer.store'), ['credential' => json_encode($device->create($options, self::ORIGIN, userVerified: false, userPresent: false))])
            ->assertStatus(422)->assertJson(['message' => __('passkeys.errors.expired')]);

        $this->assertSame(0, Passkey::count());
    }

    public function test_the_other_checks_still_apply_to_the_automatic_passkey(): void
    {
        $user = User::factory()->create();
        $this->signInWithPassword($user);

        $options = $this->postJson(route('passkeys.offer.options'))->json();
        $this->postJson(route('passkeys.offer.store'), ['credential' => json_encode((new SoftwareAuthenticator)->create($options, 'https://evil.example', userPresent: false))])
            ->assertStatus(422)->assertJson(['message' => __('passkeys.errors.invalid')]);
        $this->assertSame(0, Passkey::count());
    }

    public function test_the_automatic_passkey_is_bound_to_the_user_who_signed_in(): void
    {
        $user = User::factory()->create();
        $this->signInWithPassword($user);
        $options = $this->postJson(route('passkeys.offer.options'))->json();
        $answer = json_encode((new SoftwareAuthenticator)->create($options, self::ORIGIN, userPresent: false));

        $this->post('/app/logout');
        $other = User::factory()->create();
        $this->signInWithPassword($other);
        $this->postJson(route('passkeys.offer.store'), ['credential' => $answer])->assertStatus(422);
        $this->assertSame(0, Passkey::count());
    }

    public function test_an_admin_acting_as_someone_is_never_offered_one(): void
    {
        $user = User::factory()->create();
        $this->signInWithPassword($user);

        $this->withSession(['impersonator_id' => User::factory()->create()->id]);
        $this->assertFalse($this->offered());
        $this->postJson(route('passkeys.offer.options'))->assertForbidden();
    }

    /** One offer per sign-in is its own limit: signing in a dozen times in a minute (the browser tests do) still gets each its offer. */
    public function test_frequent_sign_ins_are_not_turned_away(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 12) as $i) {
            $this->signInWithPassword($user);
            $this->postJson(route('passkeys.offer.options'))->assertOk()->assertJsonStructure(['challenge']);
            $this->post('/app/logout');
        }
    }
}
