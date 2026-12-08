<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Passkey;
use App\Models\User;
use App\Notifications\SignInSecurityNotification;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SoftwareAuthenticator;
use Tests\TestCase;

class PasskeyTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const ORIGIN = 'http://localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config(['passkeys.rp_id' => 'localhost', 'passkeys.origins' => [self::ORIGIN]]);
        Notification::fake();
    }

    /** Registers a passkey for the user through the profile, as the browser would. */
    private function register(User $user, SoftwareAuthenticator $device, ?string $name = null): TestResponse
    {
        $options = $this->actingAs($user)->postJson(route('passkeys.options'), ['password' => 'password'])->assertOk()->json();

        return $this->post(route('passkeys.store'), ['credential' => json_encode($device->create($options, self::ORIGIN)), 'name' => $name]);
    }

    /** Signs in with the device, as the sign-in page would. */
    private function signIn(SoftwareAuthenticator $device, User $user, array $overrides = []): TestResponse
    {
        $options = $this->postJson(route('passkeys.login-options'))->assertOk()->json();
        $answer = $device->get($options, $overrides['origin'] ?? self::ORIGIN, $user->id, userVerified: $overrides['uv'] ?? true);

        return $this->post(route('passkeys.login'), ['credential' => json_encode($answer), 'remember' => $overrides['remember'] ?? false]);
    }

    private function withPasskey(User $user, ?SoftwareAuthenticator $device = null): SoftwareAuthenticator
    {
        $device ??= new SoftwareAuthenticator;
        $this->register($user, $device)->assertSessionHasNoErrors();
        $this->post('/app/logout');

        return $device;
    }

    // --- registration ------------------------------------------------------------------------------------------------

    public function test_adding_a_passkey_needs_the_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('passkeys.options'), ['password' => 'wrong'])->assertJsonValidationErrors('password');

        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->assertOk()->json();
        $this->assertSame('localhost', $options['rp']['id']);
        $this->assertSame(SoftwareAuthenticator::b64($user->id), $options['user']['id']); // the UUID, never the e-mail
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertSame('none', $options['attestation']);
        $this->assertNotEmpty($options['challenge']);
    }

    public function test_a_passkey_is_added_journalled_and_mailed(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);

        $this->register($user, new SoftwareAuthenticator)->assertSessionHasNoErrors()->assertSessionHas('success');

        $passkey = $user->passkeys()->sole();
        $this->assertSame('Google Password Manager', $passkey->name); // named after the password manager when no name is given
        $this->assertSame(SoftwareAuthenticator::GOOGLE_PASSWORD_MANAGER, $passkey->aaguid);
        $this->assertTrue($passkey->backed_up);
        $this->assertArrayNotHasKey('credential', $passkey->toArray());
        $this->assertSame(1, $this->inTenant($tenant, fn () => AuditLog::where('action', 'passkey_added')->count()));
        Notification::assertSentTo($user, SignInSecurityNotification::class, fn ($n) => $n->event() === 'passkey_added');

        $this->register($user, new SoftwareAuthenticator, 'Телефонът на Мария');
        $this->assertSame(['Google Password Manager', 'Телефонът на Мария'], $user->passkeys()->orderBy('created_at')->orderBy('name')->pluck('name')->all());

        // The same password manager is asked not to make a second one for this account.
        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->assertCount(2, $options['excludeCredentials']);
    }

    public function test_an_answer_counts_only_for_the_options_of_this_session_once(): void
    {
        $user = User::factory()->create();
        $device = new SoftwareAuthenticator;

        // No options asked for: nothing to check the answer against.
        $fake = ['challenge' => SoftwareAuthenticator::b64(random_bytes(32)), 'rp' => ['id' => 'localhost']];
        $this->actingAs($user)->post(route('passkeys.store'), ['credential' => json_encode($device->create($fake, self::ORIGIN))])
            ->assertSessionHasErrors(['passkey' => __('passkeys.errors.expired')]);

        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $answer = json_encode($device->create($options, self::ORIGIN));
        $this->post(route('passkeys.store'), ['credential' => $answer])->assertSessionHasNoErrors();
        $this->post(route('passkeys.store'), ['credential' => $answer])->assertSessionHasErrors('passkey');
        $this->assertSame(1, $user->passkeys()->count());
    }

    public function test_a_passkey_made_for_another_site_or_without_verification_is_refused(): void
    {
        $user = User::factory()->create();
        $device = new SoftwareAuthenticator;

        $options = $this->actingAs($user)->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->post(route('passkeys.store'), ['credential' => json_encode($device->create($options, 'https://evil.example'))])
            ->assertSessionHasErrors(['passkey' => __('passkeys.errors.invalid')]);

        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->post(route('passkeys.store'), ['credential' => json_encode($device->create($options, self::ORIGIN, rpId: 'evil.example'))])
            ->assertSessionHasErrors('passkey');

        $options = $this->postJson(route('passkeys.options'), ['password' => 'password'])->json();
        $this->post(route('passkeys.store'), ['credential' => json_encode($device->create($options, self::ORIGIN, userVerified: false))])
            ->assertSessionHasErrors('passkey');

        $this->post(route('passkeys.store'), ['credential' => '{"not":"a credential"}'])->assertSessionHasErrors('passkey');
        $this->assertSame(0, Passkey::count());
    }

    public function test_one_passkey_belongs_to_one_account(): void
    {
        $device = new SoftwareAuthenticator;
        $this->withPasskey(User::factory()->create(), $device);

        $this->register(User::factory()->create(), $device)->assertSessionHasErrors(['passkey' => __('passkeys.errors.duplicate')]);
        $this->assertSame(1, Passkey::count());
    }

    // --- signing in --------------------------------------------------------------------------------------------------

    public function test_a_passkey_signs_in_without_password_or_code(): void
    {
        $user = User::factory()->create();
        // Even with two-factor on: the passkey is the device plus the fingerprint or PIN.
        $twoFactor = app(TwoFactor::class);
        $twoFactor->start($user);
        $twoFactor->confirm($user, app(Google2FA::class)->getCurrentOtp($user->two_factor_secret));
        $device = $this->withPasskey($user);
        $this->assertGuest();

        $options = $this->postJson(route('passkeys.login-options'))->assertOk()->json();
        $this->assertSame('localhost', $options['rpId']);
        $this->assertSame('required', $options['userVerification']);
        $this->assertSame([], $options['allowCredentials'] ?? []); // any passkey of the site: no e-mail first

        $answer = $device->get($options, self::ORIGIN, $user->id);
        $this->post(route('passkeys.login'), ['credential' => json_encode($answer), 'remember' => true])
            ->assertRedirect(route('home', absolute: false));
        $this->assertAuthenticatedAs($user);

        $passkey = $user->passkeys()->sole();
        $this->assertNotNull($passkey->last_used_at);
        $this->assertSame(1, $passkey->credential['counter']);
    }

    public function test_an_answer_cannot_be_replayed(): void
    {
        $user = User::factory()->create();
        $device = $this->withPasskey($user);

        $options = $this->postJson(route('passkeys.login-options'))->json();
        $answer = json_encode($device->get($options, self::ORIGIN, $user->id));
        $this->post(route('passkeys.login'), ['credential' => $answer]);
        $this->assertAuthenticatedAs($user);
        $this->post('/app/logout');

        // Its challenge is used up; a fresh challenge is not what it signed.
        $this->post(route('passkeys.login'), ['credential' => $answer])->assertSessionHasErrors(['passkey' => __('passkeys.errors.expired')]);
        $this->postJson(route('passkeys.login-options'));
        $this->post(route('passkeys.login'), ['credential' => $answer])->assertSessionHasErrors(['passkey' => __('passkeys.errors.invalid')]);
        $this->assertGuest();
    }

    public function test_a_wrong_origin_or_no_user_verification_does_not_sign_in(): void
    {
        $user = User::factory()->create();
        $device = $this->withPasskey($user);

        $this->signIn($device, $user, ['origin' => 'https://evil.example'])->assertSessionHasErrors('passkey');
        $this->signIn($device, $user, ['uv' => false])->assertSessionHasErrors('passkey');
        $this->assertGuest();
    }

    public function test_an_unknown_passkey_is_reported_so_the_browser_can_forget_it(): void
    {
        $user = User::factory()->create();

        $this->signIn(new SoftwareAuthenticator, $user)->assertSessionHasErrors(['passkey' => __('passkeys.errors.unknown'), 'passkey_unknown']);
        $this->assertGuest();
    }

    public function test_the_passkey_of_a_deleted_account_opens_nothing(): void
    {
        $user = User::factory()->create();
        $device = $this->withPasskey($user);
        $user->delete(); // soft delete

        $this->signIn($device, $user)->assertSessionHasErrors('passkey_unknown');
        $this->assertGuest();
    }

    // --- managing ----------------------------------------------------------------------------------------------------

    public function test_the_profile_lists_the_passkeys_with_what_the_signal_api_needs(): void
    {
        $user = User::factory()->create();
        $device = new SoftwareAuthenticator;
        $this->register($user, $device);

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $p) => $p
            ->where('passkeys.rp_id', 'localhost')
            ->where('passkeys.user_handle', SoftwareAuthenticator::b64($user->id))
            ->has('passkeys.list', 1)
            ->where('passkeys.list.0.credential_id', $device->encodedId())
            ->where('passkeys.list.0.provider', 'Google Password Manager')
            ->where('passkeys.list.0.synced', true)
            ->missing('passkeys.list.0.credential'));
    }

    public function test_passkeys_are_renamed_and_removed_only_by_their_owner(): void
    {
        $user = User::factory()->create();
        $tenant = $this->createTenant($user);
        $device = new SoftwareAuthenticator;
        $this->register($user, $device);
        $passkey = $user->passkeys()->sole();
        $other = User::factory()->create();

        $this->actingAs($other)->put(route('passkeys.update', $passkey), ['name' => 'Мое'])->assertNotFound();
        $this->delete(route('passkeys.destroy', $passkey))->assertNotFound();

        $this->actingAs($user)->put(route('passkeys.update', $passkey), ['name' => 'Лаптоп'])->assertSessionHasNoErrors();
        $this->assertSame('Лаптоп', $passkey->fresh()->name);

        $this->delete(route('passkeys.destroy', $passkey))->assertSessionHas('success');
        $this->assertSame(0, Passkey::count());
        $this->assertSame(1, $this->inTenant($tenant, fn () => AuditLog::where('action', 'passkey_removed')->count()));
        Notification::assertSentTo($user, SignInSecurityNotification::class, fn ($n) => $n->event() === 'passkey_removed'
            && str_contains(implode(' ', $n->toMail($user)->introLines), 'Лаптоп'));

        $this->post('/app/logout');
        $this->signIn($device, $user)->assertSessionHasErrors('passkey_unknown');
    }

    public function test_an_admin_acting_as_someone_cannot_change_their_passkeys(): void
    {
        $user = User::factory()->create();
        $this->register($user, new SoftwareAuthenticator);
        $passkey = $user->passkeys()->sole();

        $session = ['impersonator_id' => User::factory()->create()->id];
        $this->actingAs($user)->withSession($session)->postJson(route('passkeys.options'), ['password' => 'password'])->assertForbidden();
        $this->delete(route('passkeys.destroy', $passkey))->assertForbidden();
        $this->assertSame(1, Passkey::count());
    }
}
