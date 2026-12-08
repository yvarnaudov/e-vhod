<?php

namespace App\Domain\Portal;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\BuildingAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a logged-in user may see in the portal of the CURRENT tenant: the units tied to the people (persons.user_id)
 * that are linked to their account. Everything portal-related is derived from here, so a user can never reach
 * a unit that is not theirs.
 */
class PortalAccess
{
    /** @var Collection<int, string>|null */
    private ?Collection $personIds = null;

    /** @var Collection<int, array{unit: Unit, kinds: list<string>, share: ?float}>|null */
    private ?Collection $units = null;

    public function __construct(private User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    /**
     * The user's own person records, whichever building they are in: a member of staff keeps the portal (and is told where their
     * home is) while another building is chosen. What they see of it is still narrowed: units() goes through the building scopes.
     *
     * @return Collection<int, string>
     */
    public function personIds(): Collection
    {
        return $this->personIds ??= app(BuildingAccess::class)->lifted(fn () => Person::where('user_id', $this->user->getKey())->pluck('id'));
    }

    public function hasPerson(): bool
    {
        return $this->personIds()->isNotEmpty();
    }

    /**
     * Units where the user is an active owner and/or resident, one entry per unit.
     *
     * @return Collection<int, array{unit: Unit, kinds: list<string>, share: ?float}>
     */
    public function units(): Collection
    {
        if ($this->units !== null) {
            return $this->units;
        }

        $ids = $this->personIds();
        $active = fn ($q) => $q->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()));

        $ownerships = Ownership::whereIn('person_id', $ids)->where($active)->get();
        $occupancies = Occupancy::whereIn('person_id', $ids)->where($active)->get();

        $byUnit = [];
        foreach ($ownerships as $o) {
            $byUnit[$o->unit_id]['owner'] = ($byUnit[$o->unit_id]['owner'] ?? 0) + $o->share();
        }
        foreach ($occupancies as $o) {
            $byUnit[$o->unit_id]['resident'] ??= null;
        }

        $units = Unit::with(['type:id,name,code', 'entrance:id,name', 'building:id,name'])->whereIn('id', array_keys($byUnit))->get()->keyBy('id');

        return $this->units = collect($byUnit)->map(fn (array $kinds, string $unitId) => $units->has($unitId) ? [
            'unit' => $units[$unitId],
            'kinds' => array_keys($kinds),
            'share' => $kinds['owner'] ?? null,
        ] : null)->filter()->sortBy(fn ($row) => $row['unit']->building->name.' '.str_pad($row['unit']->number, 6, '0', STR_PAD_LEFT))->values();
    }

    /** @return list<string> */
    public function unitIds(): array
    {
        return $this->units()->map(fn ($r) => $r['unit']->id)->all();
    }

    /** Units the user owns (balances and payments are shown for these only). @return list<string> */
    public function ownedUnitIds(): array
    {
        return $this->units()->filter(fn ($r) => in_array('owner', $r['kinds'], true))->map(fn ($r) => $r['unit']->id)->values()->all();
    }

    /** @return list<string> */
    public function buildingIds(): array
    {
        return $this->units()->map(fn ($r) => $r['unit']->building_id)->unique()->values()->all();
    }

    /** @return list<string> */
    public function entranceIds(): array
    {
        return $this->units()->map(fn ($r) => $r['unit']->entrance_id)->filter()->unique()->values()->all();
    }

    public function ownsUnit(string $unitId): bool
    {
        return in_array($unitId, $this->ownedUnitIds(), true);
    }

    public function hasUnit(string $unitId): bool
    {
        return in_array($unitId, $this->unitIds(), true);
    }

    /** Published announcements meant for this user: the whole organization, or their buildings and entrances. */
    public function announcements(): Builder
    {
        $buildings = $this->buildingIds();
        $entrances = $this->entranceIds();

        return Announcement::published()
            ->where(fn ($q) => $q->whereNull('building_id')->orWhereIn('building_id', $buildings))
            ->where(fn ($q) => $q->whereNull('entrance_id')->orWhereIn('entrance_id', $entrances));
    }

    public function unreadAnnouncements(): int
    {
        return $this->announcements()
            ->whereNotIn('id', AnnouncementRead::where('user_id', $this->user->getKey())->select('announcement_id'))
            ->count();
    }
}
