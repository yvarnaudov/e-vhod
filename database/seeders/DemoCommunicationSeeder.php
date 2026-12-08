<?php

namespace Database\Seeders;

use App\Domain\Signals\SignalService;
use App\Enums\SignalStatus;
use App\Models\Announcement;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Signal;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/** Announcements and signals for the demo tenant "vitosha". Idempotent; run after DemoSeeder. */
class DemoCommunicationSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoCommunicationSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            $admin = User::where('email', 'admin@example.com')->first();

            if (! Announcement::exists()) {
                $block = Building::where('name', 'Блок 12')->firstOrFail();
                $entrance = Entrance::where('building_id', $block->id)->where('name', 'Б')->first();
                $now = CarbonImmutable::now();

                $make = fn (array $a) => Announcement::create($a + ['created_by' => $admin->id]);

                $make(['building_id' => $block->id, 'title' => 'Нов график за почистване на входовете', 'pinned' => true, 'publish_at' => $now->subDays(5),
                    'body' => "От 1-во число почистването на стълбищата ще се извършва във вторник и петък сутрин.\n\nМоля, не оставяйте предмети по стълбите в тези дни."]);
                $make(['building_id' => $block->id, 'entrance_id' => $entrance?->id, 'title' => 'Спиране на водата във вход Б', 'publish_at' => $now->subDay(), 'expires_at' => $now->addDays(2),
                    'body' => "Поради авария по довеждащия водопровод водата ще бъде спряна утре от 9:00 до 13:00 ч.\n\nМоля, запасете вода."]);
                $make(['title' => 'Предстои общо събрание', 'publish_at' => $now->addDays(3),
                    'body' => 'Следете таблото на входа за точния дневен ред. Присъствието на повече собственици е важно за кворума.']);
                $make(['building_id' => $block->id, 'title' => 'Стара информация', 'publish_at' => $now->subMonths(2), 'expires_at' => $now->subMonth(), 'body' => 'Този срок е изтекъл.']);

                $this->command?->info('Demo announcements created.');
            }

            if (! Signal::exists()) {
                $signals = app(SignalService::class);
                $manager = User::where('email', 'manager@example.com')->first();
                $block = Building::where('name', 'Блок 12')->firstOrFail();
                $lift = Supplier::where('name', 'like', 'Асансьори%')->first();
                $unit = fn (string $n) => Unit::where('building_id', $block->id)->where('number', $n)->first();

                $report = fn (array $d) => $signals->create($d + ['building_id' => $block->id], $admin);

                $elevator = $report(['category' => 'elevator', 'priority' => 'urgent', 'title' => 'Асансьорът във вход А е спрял между етажите', 'location' => 'вход А', 'description' => 'Спрял е от сутринта, шумът от машинното е необичаен.', 'supplier_id' => $lift?->id]);
                $signals->assign($elevator, $manager->id);
                $signals->changeStatus($elevator, SignalStatus::InProgress, $manager);
                $signals->comment($elevator, 'Обадих се на сервиза, идват до 2 часа.', false, $manager);
                $signals->comment($elevator, 'Договорът включва аварийни извънредни посещения — без допълнителна такса.', true, $admin);

                $report(['category' => 'lighting', 'priority' => 'normal', 'title' => 'Изгоряла лампа на стълбището', 'location' => 'вход Б, 3-и етаж', 'unit_id' => $unit('5')?->id]);
                $leak = $report(['category' => 'leak', 'priority' => 'high', 'title' => 'Теч от тавана в мазето', 'location' => 'мазета, вход В']);
                $signals->changeStatus($leak, SignalStatus::Acknowledged, $admin);
                $done = $report(['category' => 'cleaning', 'priority' => 'low', 'title' => 'Отпадъци пред входа', 'location' => 'вход А']);
                $signals->changeStatus($done, SignalStatus::Resolved, $admin);

                $this->command?->info('Demo signals created.');
            }
        });
    }
}
