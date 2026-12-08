<?php

namespace Tests\Feature;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\AssemblyStartedNotification;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\NotificationPreferences;
use App\Support\WebPush\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The app as an installable app (manifest) and push to phones (devices, preferences, the channel). The push services themselves are never called. */
class PushTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const ENDPOINT = 'https://push.example.com/send/abc123';

    /** A sender that records instead of sending. */
    private function fakeSender(bool $configured = true): object
    {
        $fake = new class extends WebPushSender
        {
            public bool $on = true;

            /** @var list<array{endpoint: string, payload: array<string, mixed>}> */
            public array $sent = [];

            public function configured(): bool
            {
                return $this->on;
            }

            public function send(PushSubscription $device, array $payload): bool
            {
                $this->sent[] = ['endpoint' => $device->endpoint, 'payload' => $payload];

                return true;
            }
        };
        $fake->on = $configured;
        $this->app->instance(WebPushSender::class, $fake);

        return $fake;
    }

    private function subscription(array $o = []): array
    {
        return ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'BKey', 'auth' => 'authKey'], ...$o];
    }

    public function test_the_manifest_makes_the_app_installable(): void
    {
        $response = $this->get('/manifest.webmanifest')->assertOk();

        $this->assertStringContainsString('application/manifest+json', $response->headers->get('Content-Type'));
        $manifest = $response->json();
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/app', $manifest['start_url']);
        $this->assertSame('bg', $manifest['lang']);
        $this->assertNotEmpty($manifest['name']);

        // an icon of 192 and of 512 px, and a maskable one: what Chrome asks for before it offers "install"; each file really exists
        $sizes = collect($manifest['icons'])->pluck('sizes')->all();
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        $this->assertContains('maskable', collect($manifest['icons'])->pluck('purpose')->all());
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path($icon['src']));
        }
        $this->assertFileExists(public_path('sw.js'));
        $this->assertFileExists(public_path('offline.html'));
    }

    public function test_every_page_links_the_manifest_and_the_home_screen_icon(): void
    {
        $this->get('/app/login')->assertSee('rel="manifest" href="/manifest.webmanifest"', false)->assertSee('apple-touch-icon', false);
    }

    public function test_a_device_is_registered_once_and_belongs_to_one_user(): void
    {
        $ana = User::factory()->create();
        $boyan = User::factory()->create();

        $this->actingAs($ana)->postJson('/app/push-subscriptions', $this->subscription())->assertCreated()->assertJson(['devices' => 1]);
        $this->actingAs($ana)->postJson('/app/push-subscriptions', $this->subscription(['keys' => ['p256dh' => 'BNew', 'auth' => 'authNew']]))->assertCreated()->assertJson(['devices' => 1]); // same device: refreshed
        $this->assertSame('BNew', PushSubscription::sole()->p256dh);

        // a shared phone: the next person to log in and subscribe takes the device over
        $this->actingAs($boyan)->postJson('/app/push-subscriptions', $this->subscription())->assertCreated();
        $this->assertSame($boyan->id, PushSubscription::sole()->user_id);
        $this->assertSame(0, $ana->pushSubscriptions()->count());
    }

    public function test_a_subscription_must_be_valid_and_the_user_logged_in(): void
    {
        $this->postJson('/app/push-subscriptions', $this->subscription())->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/app/push-subscriptions', $this->subscription(['endpoint' => 'http://insecure.example.com/x']))->assertUnprocessable();   // https only
        $this->actingAs($user)->postJson('/app/push-subscriptions', ['endpoint' => self::ENDPOINT])->assertUnprocessable();                                       // keys missing
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_a_user_removes_only_their_own_device(): void
    {
        $ana = User::factory()->create();
        $boyan = User::factory()->create();
        $this->actingAs($ana)->postJson('/app/push-subscriptions', $this->subscription());

        $this->actingAs($boyan)->deleteJson('/app/push-subscriptions', ['endpoint' => self::ENDPOINT])->assertOk();   // not his: nothing happens
        $this->assertSame(1, PushSubscription::count());

        $this->actingAs($ana)->deleteJson('/app/push-subscriptions', ['endpoint' => self::ENDPOINT])->assertOk()->assertJson(['devices' => 0]);
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_the_test_message_goes_to_the_users_own_devices_only(): void
    {
        $fake = $this->fakeSender();
        $ana = User::factory()->create();
        $boyan = User::factory()->create();
        $this->actingAs($ana)->postJson('/app/push-subscriptions', $this->subscription());
        $this->actingAs($boyan)->postJson('/app/push-subscriptions', $this->subscription(['endpoint' => 'https://push.example.com/send/other']));

        $this->actingAs($ana)->postJson('/app/push-subscriptions/test')->assertOk()->assertJson(['sent' => 1]);
        $this->assertSame([self::ENDPOINT], array_column($fake->sent, 'endpoint'));

        $this->fakeSender(configured: false);
        $this->actingAs($ana)->postJson('/app/push-subscriptions/test')->assertNotFound(); // no keys on the server: nothing to test
    }

    public function test_the_preferences_page_knows_whether_push_is_possible_and_saves_the_choice(): void
    {
        $tenant = $this->createTenant($owner = User::factory()->create());
        $url = "/app/t/{$tenant->slug}/notifications/preferences";

        $this->fakeSender(configured: false);
        $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $p) => $p->where('push', null)->where('matrix.signals.push', true));

        config(['webpush.vapid.public_key' => 'PUBLIC']);
        $this->fakeSender();
        $this->actingAs($owner)->postJson('/app/push-subscriptions', $this->subscription());
        $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $p) => $p->where('push.public_key', 'PUBLIC')->where('push.devices', 1));

        $this->actingAs($owner)->put($url, ['preferences' => ['signals' => ['in_app' => true, 'mail' => true, 'push' => false]]])->assertSessionHasNoErrors();
        $this->assertFalse(NotificationPreferences::allows($owner->fresh(), 'signals', 'push'));
        $this->assertTrue(NotificationPreferences::allows($owner->fresh(), 'assemblies', 'push')); // untouched categories stay on
    }

    public function test_a_notification_reaches_the_phone_when_everything_is_in_place(): void
    {
        $fake = $this->fakeSender();
        $tenant = $this->createTenant($admin = User::factory()->create());
        $owner = $this->addMember($tenant, SystemRole::Owner, User::factory()->create());
        $this->actingAs($owner)->postJson('/app/push-subscriptions', $this->subscription());
        $assembly = $this->makeAssembly($tenant);

        $this->inTenant($tenant, fn () => $owner->notify(new AssemblyStartedNotification($assembly)));
        $this->assertCount(1, $fake->sent);
        $this->assertSame(self::ENDPOINT, $fake->sent[0]['endpoint']);
        $this->assertStringContainsString('започна', $fake->sent[0]['payload']['title']);
        $this->assertSame('assemblies', $fake->sent[0]['payload']['tag']);
        $this->assertStringStartsWith("/app/t/{$tenant->slug}/portal", $fake->sent[0]['payload']['url']);   // a path inside the app, never an absolute address
    }

    public function test_no_push_when_it_is_switched_off_not_set_up_or_there_is_no_device(): void
    {
        $tenant = $this->createTenant(User::factory()->create());
        $assembly = $this->makeAssembly($tenant);
        $via = fn (User $u) => (new AssemblyStartedNotification($assembly))->via($u);
        $channel = WebPushChannel::class;

        $owner = $this->addMember($tenant, SystemRole::Owner, User::factory()->create());
        $this->fakeSender();
        $this->assertNotContains($channel, $this->inTenant($tenant, fn () => $via($owner)));         // no device yet

        PushSubscription::create(['user_id' => $owner->id, 'endpoint_hash' => PushSubscription::hash(self::ENDPOINT), 'endpoint' => self::ENDPOINT, 'p256dh' => 'k', 'auth' => 'a']);
        $this->assertContains($channel, $this->inTenant($tenant, fn () => $via($owner->fresh())));

        $owner->forceFill(['notification_preferences' => ['assemblies' => ['push' => false]]])->save();
        $this->assertNotContains($channel, $this->inTenant($tenant, fn () => $via($owner->fresh()))); // the user switched this kind off

        $owner->forceFill(['notification_preferences' => null])->save();
        $this->fakeSender(configured: false);
        $this->assertNotContains($channel, $this->inTenant($tenant, fn () => $via($owner->fresh()))); // the server has no keys
    }

    private function makeAssembly($tenant)
    {
        return $this->inTenant($tenant, function () {
            $building = Building::factory()->create();

            return app(AssemblyService::class)->create(['building_id' => $building->id, 'type' => 'regular', 'scheduled_at' => now()->addDay(), 'location' => 'Вход А'], null)->load('building');
        });
    }
}
